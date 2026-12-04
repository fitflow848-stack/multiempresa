<?php

namespace App\Http\Controllers;

use App\Models\Cotizacion;
use App\Models\CotizacionDetalle;
use App\Models\Cliente;
use App\Models\Company;
use App\Models\Producto;
use App\Models\TipoPago;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CotizacionController extends Controller
{
    /**
     * Mostrar listado de cotizaciones
     */
    public function index()
    {
        $user = Auth::user();
        $company = Company::find($user->company_id);

        $cotizaciones = Cotizacion::with(['cliente', 'usuario', 'ventas'])
            ->where('company_id', $user->company_id)
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return view('cotizaciones.index', compact('user', 'company', 'cotizaciones'));
    }

    /**
     * Mostrar formulario para crear cotización (similar al POS)
     */
    public function create()
    {
        $user = Auth::user();
        $company = Company::find($user->company_id);

        $sucursales = DB::table('sucursales')
            ->where('company_id', $company->id)
            ->get();

        return view('cotizaciones.create', compact('user', 'company', 'sucursales'));
    }

    public function emitir(Request $request)
    {
        $user = Auth::user();
        $company = $user->company;

        // Obtener datos del ticket si vienen por POST
        $ticketData = null;
        $total = 0;
        $tipoDocumento = 'boleta'; // Por defecto

        if ($request->isMethod('post')) {
            $ticketData = $request->input('ticket');
            $total = $request->input('total', 0);
            $clienteData = $request->input('cliente');
            $tipoDocumento = $request->input('tipo_documento', 'boleta');
        } else {
            // Si viene por GET, intentar obtener de session o query params
            $total = $request->query('total', 0);
            $clienteData = null;
        }

        // Determinar la serie según el tipo de documento
        $serieDocumento = obtenerSerieDocumento($company, $tipoDocumento);
        $metodos = TipoPago::where('activo', true)->orderBy('orden')->get();
        return view('cotizaciones.emitir', compact('user', 'company', 'ticketData', 'total', 'clienteData', 'tipoDocumento', 'serieDocumento', 'metodos'));
    }

    /**
     * Calcula subtotal/IGV/total respetando el tipo de impuesto de cada
     * producto (gravado/exonerado/inafecto) — igual que VentaService lo hace
     * para las ventas del POS. Sin esto, los productos exonerados terminaban
     * pagando IGV en las cotizaciones porque el cálculo era un 18% plano
     * sobre el total, sin mirar el producto de cada línea.
     *
     * @param array<int, array{producto_id?: int|null, cantidad?: mixed, precio?: mixed, precio_unitario?: mixed, importe?: mixed}> $lineas
     * @return array{subtotal: float, igv: float, total: float, detalle_igv: array<int, float>}
     */
    private function calcularTotalesPorLinea(array $lineas): array
    {
        $productoIds = collect($lineas)->pluck('producto_id')->filter()->unique()->values();
        $tiposImpuesto = $productoIds->isNotEmpty()
            ? Producto::whereIn('id', $productoIds)->pluck('tipo_impuesto', 'id')
            : collect();

        $subtotal = 0.0;
        $igv = 0.0;
        $total = 0.0;
        $detalleIgv = [];

        foreach ($lineas as $index => $item) {
            $cantidad = (float) ($item['cantidad'] ?? 1);
            $precioUnitario = (float) ($item['precio'] ?? $item['precio_unitario'] ?? 0);
            $importe = isset($item['importe']) ? (float) $item['importe'] : $precioUnitario * $cantidad;

            $tipoImpuesto = !empty($item['producto_id']) ? $tiposImpuesto->get($item['producto_id']) : null;
            $esExoneradoOInafecto = in_array($tipoImpuesto, ['exonerado', 'inafecto', 20, 30, '20', '30'], true);

            if ($esExoneradoOInafecto) {
                $subtotal += $importe;
                $detalleIgv[$index] = 0.0;
            } else {
                $base = round($importe / 1.18, 2);
                $igvLinea = round($importe - $base, 2);
                $subtotal += $base;
                $igv += $igvLinea;
                $detalleIgv[$index] = $igvLinea;
            }

            $total += $importe;
        }

        return [
            'subtotal' => round($subtotal, 2),
            'igv' => round($igv, 2),
            'total' => round($total, 2),
            'detalle_igv' => $detalleIgv,
        ];
    }

    public function saveCotizacion(Request $request)
    {
        // Log de entrada para debugging
        Log::info('Iniciando saveVenta', [
            'ticket_raw' => $request->ticket,
            'cliente_raw' => $request->cliente,
            'tipo_documento' => $request->tipo_documento,
            'total' => $request->total
        ]);

        try {
            DB::beginTransaction();

            $user = Auth::user();
            $company = $user->company;

            // Validar datos de entrada
            $request->validate([
                'ticket' => 'required|string',
                'cliente' => 'nullable|string',
                'total' => 'required|numeric|min:0',
            ]);

            // Decodificar datos - manejar string JSON doblemente escapado
            $ticketString = $request->ticket;
            // Si el string viene con comillas extras, quitarlas
            if (is_string($ticketString) && substr($ticketString, 0, 1) === '"' && substr($ticketString, -1) === '"') {
                $ticketString = substr($ticketString, 1, -1);
                $ticketString = stripslashes($ticketString);
            }
            $ticket = json_decode($ticketString, true);

            $clienteString = $request->cliente;
            $clienteData = null;
            if ($clienteString) {
                // Si el string viene con comillas extras, quitarlas
                if (is_string($clienteString) && substr($clienteString, 0, 1) === '"' && substr($clienteString, -1) === '"') {
                    $clienteString = substr($clienteString, 1, -1);
                    $clienteString = stripslashes($clienteString);
                }
                $clienteData = json_decode($clienteString, true);
            }

            // Validar que la decodificación fue exitosa
            if (!is_array($ticket)) {
                Log::error('Error decodificando ticket', [
                    'ticket_original' => $request->ticket,
                    'ticket_procesado' => $ticketString ?? 'no_procesado',
                    'ticket_decodificado' => $ticket
                ]);
                throw new \Exception('Error al procesar los datos del ticket');
            }

            if (empty($ticket)) {
                throw new \Exception('El ticket no puede estar vacío');
            }

            // Procesar cliente
            $clienteId = null;
            if ($clienteData && isset($clienteData['id'])) {
                $clienteId = $clienteData['id'];
            }
            // "Cliente varios" (999999) no existe como fila en clientes: la cotización se guarda sin cliente
            if (!$clienteId || (int) $clienteId === 999999 || !Cliente::withoutGlobalScopes()->whereKey($clienteId)->exists()) {
                $clienteId = null;
            }

            // Calcular totales por línea, respetando productos exonerados/inafectos
            // (los precios de los productos gravados ya incluyen IGV).
            $totales = $this->calcularTotalesPorLinea(is_array($ticket) ? $ticket : []);
            $subtotal = $totales['subtotal'];
            $igv = $totales['igv'];
            $total = $totales['total'];

            // Obtener siguiente número de serie
            $siguienteNumero = 1;
            // Crear la venta
            $venta = new Cotizacion();
            $venta->company_id = $company->id;
            $venta->cliente_id = $clienteId;
            $venta->usuario_id = $user->id;
            $venta->numero = $this->generarNumero();
            $venta->fecha = now();
            $venta->vigencia = now()->addDays($request->vigencia_dias ?? 30);
            $venta->subtotal = (float) $subtotal;
            $venta->descuento_total = (float) ($request->descuento_total ?? 0);
            $venta->igv = (float) $igv;
            $venta->total = (float) $total;
            $venta->observaciones = $request->observaciones ?? '';
            $venta->estado = 'pendiente';
            $venta->save();

            // Crear detalles de la venta
            $descuentoAcumulado = 0.0;
            if (is_array($ticket)) {
                foreach ($ticket as $index => $item) {
                    $precio_unitario = floatval($item['precio'] ?? 0);
                    $cantidad = intval($item['cantidad'] ?? 1);
                    $precio_total = $precio_unitario * $cantidad;
                    // Importe neto de la línea (ya con descuento, sea % o monto fijo). Antes se guardaba el
                    // importe bruto y el descuento se perdía al imprimir la cotización.
                    $importeNeto = isset($item['importe']) ? (float) $item['importe'] : $precio_total;
                    // El modelo CotizacionDetalle recalcula subtotal = cantidad × precio − descuento al guardar,
                    // y trata `descuento` como MONTO. Se guarda el monto real descontado en la línea.
                    $descuentoLinea = max(0, round($precio_total - $importeNeto, 2));
                    $descuentoAcumulado += $descuentoLinea;

                    $detalle = new CotizacionDetalle();
                    $detalle->cotizacion_id = $venta->id;
                    $detalle->producto_id = $item['producto_id'] ?? null;
                    $detalle->descripcion = $item['nombre'] ?? 'Producto sin nombre';
                    $detalle->cantidad = $cantidad;
                    $detalle->precio_unitario = (float) $precio_unitario;
                    $detalle->descuento = (float) $descuentoLinea;
                    $detalle->subtotal = (float) $importeNeto;
                    $detalle->lote = $item['lote'] ?? null;
                    $detalle->fecha_vencimiento = $item['fecha_vencimiento'] ?? null;
                    $detalle->save();
                }
            }
            if ((float) $venta->descuento_total <= 0 && $descuentoAcumulado > 0) {
                $venta->descuento_total = round($descuentoAcumulado, 2);
                $venta->save();
            }
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Venta guardada exitosamente',
                'data' => [
                    'venta_id' => $venta->id,
                    'numero_completo' => $venta->numero,
                    'total' => $venta->total
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            Log::error('Error al guardar venta: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error al guardar la venta: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Guardar cotización
     */
    public function store(Request $request)
    {
        $request->validate([
            'cliente_id' => 'required|exists:clientes,id',
            'productos' => 'required|array|min:1',
            'total' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string|max:1000',
            'vigencia_dias' => 'nullable|integer|min:1|max:365'
        ]);

        DB::beginTransaction();
        try {
            // Recalcular subtotal/IGV en servidor (no confiar en lo que mande
            // el cliente), respetando productos exonerados/inafectos.
            $totales = $this->calcularTotalesPorLinea($request->productos);

            // Crear cotización
            $cotizacion = Cotizacion::create([
                'company_id' => Auth::user()->company_id,
                'cliente_id' => $request->cliente_id,
                'usuario_id' => Auth::id(),
                'numero' => $this->generarNumero(),
                'fecha' => now(),
                'vigencia' => now()->addDays($request->vigencia_dias ?? 30),
                'subtotal' => $totales['subtotal'],
                'descuento_total' => $request->descuento_total ?? 0,
                'igv' => $totales['igv'],
                // El total final (ya con cualquier descuento aplicado) se
                // sigue tomando del request; solo subtotal/IGV se recalculan
                // en servidor para respetar productos exonerados/inafectos.
                'total' => $request->total,
                'observaciones' => $request->observaciones,
                'estado' => 'pendiente'
            ]);

            // Crear detalles de cotización
            foreach ($request->productos as $producto) {
                CotizacionDetalle::create([
                    'cotizacion_id' => $cotizacion->id,
                    'producto_id' => $producto['producto_id'] ?? null,
                    'descripcion' => $producto['descripcion'],
                    'cantidad' => $producto['cantidad'],
                    'precio_unitario' => $producto['precio_unitario'],
                    'descuento' => $producto['descuento'] ?? 0,
                    'subtotal' => $producto['subtotal'],
                    'lote' => $producto['lote'] ?? null,
                    'fecha_vencimiento' => $producto['fecha_vencimiento'] ?? null
                ]);
            }

            DB::commit();

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Cotización creada exitosamente',
                    'cotizacion_id' => $cotizacion->id,
                    'redirect' => route('cotizaciones.show', $cotizacion->id)
                ]);
            }

            return redirect()->route('cotizaciones.show', $cotizacion->id)
                ->with('success', 'Cotización creada exitosamente');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al crear cotización: ' . $e->getMessage());

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error al crear la cotización: ' . $e->getMessage()
                ], 500);
            }

            return back()->withInput()->withErrors(['error' => 'Error al crear la cotización']);
        }
    }

    /**
     * Mostrar cotización específica
     */
    public function show(Cotizacion $cotizacion)
    {
        // Verificar que pertenezca a la empresa del usuario
        if ($cotizacion->company_id !== Auth::user()->company_id) {
            abort(403);
        }

        $cotizacion->load(['cliente', 'detalles', 'usuario']);
        $user = Auth::user();
        $company = Company::find($user->company_id);

        return view('cotizaciones.show', compact('cotizacion', 'user', 'company'));
    }

    /**
     * Editar cotización
     */
    public function edit(Cotizacion $cotizacion)
    {
        // Verificar que pertenezca a la empresa del usuario
        if ($cotizacion->company_id !== Auth::user()->company_id) {
            abort(403);
        }

        // Solo permitir editar cotizaciones pendientes
        if ($cotizacion->estado !== 'pendiente') {
            return redirect()->route('cotizaciones.show', $cotizacion->id)
                ->with('error', 'Solo se pueden editar cotizaciones pendientes');
        }

        $cotizacion->load(['cliente', 'detalles']);
        $user = Auth::user();
        $company = Company::find($user->company_id);

        return view('cotizaciones.edit', compact('cotizacion', 'user', 'company'));
    }

    /**
     * Actualizar cotización
     */
    public function update(Request $request, Cotizacion $cotizacion)
    {
        // Verificar que pertenezca a la empresa del usuario
        if ($cotizacion->company_id !== Auth::user()->company_id) {
            abort(403);
        }

        // Solo permitir editar cotizaciones pendientes
        if ($cotizacion->estado !== 'pendiente') {
            return response()->json([
                'success' => false,
                'message' => 'Solo se pueden editar cotizaciones pendientes'
            ], 400);
        }

        $request->validate([
            'cliente_id' => 'required|exists:clientes,id',
            'productos' => 'required|array|min:1',
            'total' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string|max:1000',
            'vigencia_dias' => 'nullable|integer|min:1|max:365'
        ]);

        DB::beginTransaction();
        try {
            // Recalcular subtotal/IGV en servidor (no confiar en lo que mande
            // el cliente), respetando productos exonerados/inafectos.
            $totales = $this->calcularTotalesPorLinea($request->productos);

            // Actualizar cotización
            $cotizacion->update([
                'cliente_id' => $request->cliente_id,
                'vigencia' => now()->addDays($request->vigencia_dias ?? 30),
                'subtotal' => $totales['subtotal'],
                'descuento_total' => $request->descuento_total ?? 0,
                'igv' => $totales['igv'],
                'total' => $request->total,
                'observaciones' => $request->observaciones
            ]);

            // Eliminar detalles anteriores
            $cotizacion->detalles()->delete();

            // Crear nuevos detalles
            foreach ($request->productos as $producto) {
                CotizacionDetalle::create([
                    'cotizacion_id' => $cotizacion->id,
                    'producto_id' => $producto['producto_id'] ?? null,
                    'descripcion' => $producto['descripcion'],
                    'cantidad' => $producto['cantidad'],
                    'precio_unitario' => $producto['precio_unitario'],
                    'descuento' => $producto['descuento'] ?? 0,
                    'subtotal' => $producto['subtotal'],
                    'lote' => $producto['lote'] ?? null,
                    'fecha_vencimiento' => $producto['fecha_vencimiento'] ?? null
                ]);
            }

            DB::commit();

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Cotización actualizada exitosamente',
                    'redirect' => route('cotizaciones.show', $cotizacion->id)
                ]);
            }

            return redirect()->route('cotizaciones.show', $cotizacion->id)
                ->with('success', 'Cotización actualizada exitosamente');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al actualizar cotización: ' . $e->getMessage());

            if ($request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error al actualizar la cotización: ' . $e->getMessage()
                ], 500);
            }

            return back()->withInput()->withErrors(['error' => 'Error al actualizar la cotización']);
        }
    }

    /**
     * Cambiar estado de cotización
     */
    public function cambiarEstado(Request $request, Cotizacion $cotizacion)
    {
        // Verificar que pertenezca a la empresa del usuario
        if ($cotizacion->company_id !== Auth::user()->company_id) {
            abort(403);
        }

        $request->validate([
            'estado' => 'required|in:pendiente,aprobada,rechazada,vencida'
        ]);

        $cotizacion->update([
            'estado' => $request->estado
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Estado actualizado correctamente'
        ]);
    }

    /**
     * Eliminar cotización
     */
    public function destroy(Cotizacion $cotizacion)
    {
        // Verificar que pertenezca a la empresa del usuario
        if ($cotizacion->company_id !== Auth::user()->company_id) {
            abort(403);
        }

        // Se puede eliminar en cualquier estado, salvo que ya tenga una venta asociada (queda como historial)
        if ($cotizacion->ventas()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede eliminar: esta cotización ya tiene una venta asociada'
            ], 400);
        }

        DB::beginTransaction();
        try {
            $cotizacion->detalles()->delete();
            $cotizacion->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Cotización eliminada correctamente'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al eliminar cotización: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar la cotización'
            ], 500);
        }
    }

    /**
     * Elimina de una vez las cotizaciones aprobadas y vencidas que NO tienen venta asociada.
     * Las que ya se vendieron se conservan como historial.
     */
    public function limpiar(Request $request)
    {
        $companyId = Auth::user()->company_id;
        $query = Cotizacion::where('company_id', $companyId)
            ->whereDoesntHave('ventas')
            ->where(function ($q) {
                $q->whereIn('estado', ['aprobada', 'vencida'])
                  ->orWhere(fn($p) => $p->where('estado', 'pendiente')->where('vigencia', '<', now()));
            });

        if ($request->boolean('solo_contar')) {
            return response()->json(['success' => true, 'cantidad' => (clone $query)->count()]);
        }

        DB::beginTransaction();
        try {
            $ids = (clone $query)->pluck('id');
            CotizacionDetalle::whereIn('cotizacion_id', $ids)->delete();
            Cotizacion::whereIn('id', $ids)->delete();
            DB::commit();
            return response()->json(['success' => true, 'cantidad' => $ids->count(), 'message' => $ids->count() . ' cotización(es) eliminada(s)']);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al limpiar cotizaciones: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al limpiar las cotizaciones'], 500);
        }
    }

    /**
     * Convertir cotización a venta
     */
    public function convertirAVenta(Cotizacion $cotizacion)
    {
        // Verificar que pertenezca a la empresa del usuario
        if ($cotizacion->company_id !== Auth::user()->company_id) {
            abort(403);
        }

        // Si está pendiente, la aprobamos automáticamente al convertir
        if ($cotizacion->estado === 'pendiente') {
            $cotizacion->update(['estado' => 'aprobada']);
        }

        // Solo permitir convertir cotizaciones aprobadas
        if ($cotizacion->estado !== 'aprobada') {
            return response()->json([
                'success' => false,
                'message' => 'Solo se pueden convertir cotizaciones aprobadas (o pendientes)'
            ], 400);
        }

        // Redireccionar al POS con los datos de la cotización
        $url = route('pos.index') . '?cotizacion_id=' . $cotizacion->id;

        return response()->json([
            'success' => true,
            'message' => 'Redirigiendo al POS...',
            'redirect' => $url
        ]);
    }

    /**
     * Generar número de cotización correlativo
     */
    private function generarNumero()
    {
        $year = now()->year;

        // withoutGlobalScopes() es obligatorio: los traits BelongsToCompany y
        // BelongsToSucursal filtran por empresa/sucursal del usuario actual,
        // pero el índice unique 'cotizaciones_numero_unique' es GLOBAL en la BD.
        // Sin esto, dos empresas distintas generarían el mismo número.
        // lockForUpdate() evita la condición de carrera entre requests concurrentes.
        $ultimo = Cotizacion::withoutGlobalScopes()
            ->whereYear('fecha', $year)
            ->orderBy('id', 'desc')
            ->lockForUpdate()
            ->first();

        if ($ultimo) {
            // Extraer solo la parte numérica final
            $partes = explode('-', $ultimo->numero);
            $ultimoSecuencial = (int) end($partes);
            $numero = $ultimoSecuencial + 1;
        } else {
            $numero = 1;
        }

        $finalNumero = 'COT-' . $year . '-' . str_pad($numero, 6, '0', STR_PAD_LEFT);

        // Verificación de seguridad por saltos o ingresos manuales
        while (Cotizacion::withoutGlobalScopes()->where('numero', $finalNumero)->exists()) {
            $numero++;
            $finalNumero = 'COT-' . $year . '-' . str_pad($numero, 6, '0', STR_PAD_LEFT);
        }

        return $finalNumero;
    }

    /**
     * Obtener datos de cotización para el POS
     */
    public function getDatos(Cotizacion $cotizacion)
    {
        // Verificar que pertenezca a la empresa del usuario
        if ($cotizacion->company_id !== Auth::user()->company_id) {
            abort(403);
        }

        $cotizacion->load(['cliente', 'detalles']);

        return response()->json([
            'success' => true,
            'data' => [
                'cotizacion' => $cotizacion,
                'cliente' => $cotizacion->cliente,
                'productos' => $cotizacion->detalles->map(function ($detalle) {
                    return [
                        'producto_id' => $detalle->producto_id,
                        'descripcion' => $detalle->descripcion,
                        'cantidad' => $detalle->cantidad,
                        'precio' => $detalle->precio_unitario,
                        'descuento' => $detalle->descuento,
                        'importe' => $detalle->subtotal,
                        'lote' => $detalle->lote,
                        'fecha_vencimiento' => $detalle->fecha_vencimiento
                    ];
                })
            ]
        ]);
    }

    public function pdfCotizacion(Request $request, $id, $saveOnly = false, $format = 'default')
    {
        // Soporte para formato vía query param o argumento
        $format = $request->query('format', $format);
        $venta = Cotizacion::where('id', $id)->first();

        // Usar detalles de venta en lugar de servicios originales
        $servicios = CotizacionDetalle::where('cotizacion_id', $id)->get();
        if (!$venta->cliente_id || $venta->cliente_id == 999999) {
            $cliente = (object) [
                'tipo_documento' => 'DNI',
                'numero_documento' => '99999999',
                'nombre' => 'CLIENTE VARIOS',
                'direccion' => 'SIN DIRECCION',
                'telefono' => '',
                'email' => ''
            ];
        } else {
            $cliente = Cliente::where('id', $venta->cliente_id)->first();
        }

        $empresa = Company::where('id', $venta->company_id)->first();
        $sucursal = $venta->sucursal_ref;

        // Obtener logo en base64 (sucursal, empresa o default)
        $logoPath = null;

        // 1. Prioridad: Logo de la sucursal
        if ($sucursal && $sucursal->logo) {
            $logoFilePath = $sucursal->logo_path ?? null;
            if ($logoFilePath && file_exists($logoFilePath)) {
                $logoPath = base64_encode(file_get_contents($logoFilePath));
            }
        }

        // 2. Si no hay logo de sucursal, usar logo de la empresa
        if (!$logoPath && $empresa && $empresa->logo) {
            $logoFilePath = $empresa->logo_path ?? null;
            if ($logoFilePath && file_exists($logoFilePath)) {
                $logoPath = base64_encode(file_get_contents($logoFilePath));
            }
        }

        // 3. Logo por defecto
        if (!$logoPath) {
            $defaultLogoPath = public_path('images/scorpion.png');
            if (file_exists($defaultLogoPath)) {
                $logoPath = base64_encode(file_get_contents($defaultLogoPath));
            }
        }

        $tipoDocumento = 'PROFORMA';

        $data = [
            'title' => 'PROFORMA',
            'date' => date('m/d/Y'),
            'logo' => $logoPath ? 'data:image/png;base64,' . $logoPath : null,
            'cliente' => $cliente,
            'servicios' => $servicios,
            'venta' => $venta,
            'tipoDocumento' => $tipoDocumento,
            'empresa' => $empresa,
            'qr_image' => null, // Opcional para proformas
        ];

        if ($format === '8cm' || $format === '5.8cm') {
            $cantidadItems = count($servicios);
            $altoCalculado = 550 + ($cantidadItems * 30);
            $width = ($format === '5.8cm') ? 164.4 : 226.77;
            $customPaper = [0, 0, $width, $altoCalculado];
            
            $pdf = Pdf::loadView('pos.pdf_8cm', $data)
                ->setPaper($customPaper, 'portrait');
            
            return $pdf->stream("proforma-ticket-{$id}.pdf");
        }

        $pdf = Pdf::loadView('template.documentoventa', $data);

        if ($format === 'media-a4') {
            $pdf->setPaper([0, 0, 595.28, 420.94], 'portrait');
        } else {
            $pdf->setPaper('a4', 'portrait');
        }

        if ($saveOnly) {
            if (!file_exists(public_path('ventas/pdf'))) {
                mkdir(public_path('ventas/pdf'), 0777, true);
            }
            $pdfPath = public_path("ventas/pdf/proforma_{$id}.pdf");
            $pdf->save($pdfPath);
            return $pdfPath;
        }

        return $pdf->stream("proforma-{$id}.pdf");
    }

    public function pdfCotizacion8cm(Request $request, $id)
    {
        return $this->pdfCotizacion($request, $id, false, '8cm');
    }

    public function pdfCotizacionPublic(Request $request, $id, $format = 'default')
    {
        // Esta ruta es pública para que los clientes vean su proforma vía WhatsApp
        return $this->pdfCotizacion($request, $id, false, $format);
    }
}
