<?php

namespace App\Http\Controllers;

use App\Models\Pasivo;
use App\Models\TipoPasivo;
use App\Models\PasivoPago;
use App\Models\Company;
use App\Models\CierreCaja;
use App\Models\OperacionCaja;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Barryvdh\DomPDF\Facade\Pdf;

class PasivoController extends Controller
{
    public function index(Request $request)
    {
        // Asegurar que la empresa tenga los tipos por defecto
        \App\Helpers\AccountingHelper::ensureDefaults(auth()->user()->company_id);

        $tipos = TipoPasivo::orderBy('nombre')
            ->get();

        $query = Pasivo::with(['tipo', 'pagos'])->orderBy('fecha_registro', 'desc');

        if ($request->filled('tipo_id')) {
            $query->where('tipo_pasivo_id', $request->tipo_id);
        }
        if ($request->filled('nombre')) {
            $query->where('nombre', 'like', '%' . $request->nombre . '%');
        }
        if ($request->filled('fecha_inicio')) {
            $query->whereDate('fecha_registro', '>=', $request->fecha_inicio);
        }
        if ($request->filled('fecha_fin')) {
            $query->whereDate('fecha_registro', '<=', $request->fecha_fin);
        }

        // Exportar a Excel
        if ($request->has('export')) {
            return $this->exportExcel($query->get());
        }

        $pasivos = $query->paginate(20);

        return view('pasivos.index', compact('tipos', 'pasivos'));
    }

    private function exportExcel($pasivos)
    {
        $filename = 'pasivos_' . date('Y-m-d') . '.csv';
        
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($pasivos) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM UTF-8
            fputcsv($file, ['Fecha Registro', 'Tipo', 'Nombre', 'Documento', 'Monto', 'Pagado', 'Saldo', 'Estado', 'Último Pago']);

            foreach ($pasivos as $pasivo) {
                $ultimoPago = $pasivo->pagos->sortByDesc('fecha_pago')->first();
                fputcsv($file, [
                    $pasivo->fecha_registro->format('d/m/Y'),
                    $pasivo->tipo->nombre ?? '-',
                    $pasivo->nombre,
                    $pasivo->documento ?? '-',
                    number_format($pasivo->monto, 2),
                    number_format($pasivo->monto_pagado, 2),
                    number_format($pasivo->saldo, 2),
                    $pasivo->estado ?? 'pendiente',
                    $ultimoPago ? $ultimoPago->fecha_pago->format('d/m/Y') : '-',
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function store(Request $request)
    {
        $request->validate([
            'tipo_pasivo_id' => 'required|exists:tipo_pasivos,id',
            'nombre' => 'required|string|max:255',
            'monto' => 'required|numeric|min:0',
            'fecha_registro' => 'required|date',
            'documento' => 'nullable|string|max:255',
            'observaciones' => 'nullable|string'
        ]);

        try {
            DB::beginTransaction();

            $data = $request->all();
            $data['user_id'] = Auth::id();
            
            // Si el registro se hace sin sucursal_id, asignamos la del usuario actual
            if (!isset($data['sucursal_id']) || empty($data['sucursal_id'])) {
                $data['sucursal_id'] = Auth::user()->branch_id;
            }

            $pasivo = Pasivo::create($data);

            // El registro NO afecta caja. Solo se refleja en el balance.
            // El impacto en caja/banco se da al momento de PAGAR (botón Pagar).

            DB::commit();
            return redirect()->route('pasivos.index')->with('success', 'Registro creado correctamente (solo balance, sin afectar caja).');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Error al guardar: ' . $e->getMessage());
        }
    }

    public function storeTipo(Request $request)
    {
        $request->validate([
            'nombre' => 'required|string|unique:tipo_pasivos,nombre|max:255',
            'descripcion' => 'nullable|string'
        ]);

        $tipo = TipoPasivo::create([
            'nombre' => $request->nombre,
            'descripcion' => $request->descripcion
        ]);

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Tipo de pasivo creado exitosamente',
                'tipo' => $tipo
            ]);
        }

        return redirect()->route('pasivos.index')->with('success', 'Tipo de pasivo creado');
    }

    public function destroy($id)
    {
        $pasivo = Pasivo::findOrFail($id);
        $pasivo->delete();

        return redirect()->route('pasivos.index')->with('success', 'Pasivo eliminado correctamente');
    }

    public function convertirAporte($id)
    {
        try {
            $pasivo = Pasivo::findOrFail($id);

            // Buscar el ID del tipo "Aporte"
            $tipoAporte = TipoPasivo::where('nombre', 'Aporte')->first();

            if (!$tipoAporte) {
                return redirect()->route('pasivos.index')->with('error', 'No se encontró el tipo de pasivo "Aporte".');
            }

            $pasivo->update([
                'tipo_pasivo_id' => $tipoAporte->id
            ]);

            return redirect()->route('pasivos.index')->with('success', 'El registro se ha cambiado a tipo APORTE correctamente.');
        } catch (\Exception $e) {
            return redirect()->route('pasivos.index')->with('error', 'Error al cambiar tipo: ' . $e->getMessage());
        }
    }

    public function registrarPago(Request $request, $id)
    {
        // Verificar que el usuario tiene al menos uno de los permisos requeridos
        $user = auth()->user();
        if (!$user->hasPermissionTo('contabilidad.gestionar_pasivos') && !$user->hasPermissionTo('finanzas.crear')) {
            abort(403, 'No tienes permiso para registrar pagos.');
        }

        $request->validate([
            'monto' => 'required|numeric|min:0.01',
            'metodo_pago' => 'required|string',
            'fecha_pago' => 'required|date',
            'documento_pago' => 'nullable|string',
            'observaciones' => 'nullable|string'
        ]);

        try {
            DB::beginTransaction();

            // Se bloquea la fila del pasivo mientras se paga (evita registrar dos veces el mismo pago por solicitudes simultáneas)
            $pasivo = Pasivo::lockForUpdate()->findOrFail($id);
            $monto = $request->monto;

            if ($monto > $pasivo->saldo) {
                DB::rollBack();
                return back()->with('error', 'El monto a pagar excede el saldo pendiente (S/ ' . number_format($pasivo->saldo, 2) . ')');
            }

            // Crear el pago
            $pago = PasivoPago::create([
                'pasivo_id' => $pasivo->id,
                'user_id' => Auth::id(),
                'monto' => $monto,
                'fecha_pago' => $request->fecha_pago,
                'metodo_pago' => $request->metodo_pago,
                'documento_pago' => $request->documento_pago,
                'observaciones' => $request->observaciones
            ]);

            // Actualizar el pasivo
            $pasivo->monto_pagado += $monto;

            if ($pasivo->monto_pagado >= $pasivo->monto) {
                $pasivo->estado = 'pagado';
            } else {
                $pasivo->estado = 'parcial';
            }
            $pasivo->save();

            // Registrar en OperacionCaja
            if (true) {
                $cajaAbierta = requireSelectedCaja('registrar el pago');

                $metodoPago = $request->metodo_pago ?? 'Efectivo';
                $esEfectivo = (strtolower($metodoPago) === 'efectivo' || $metodoPago === '1' || $metodoPago === 1) ? 1 : 0;

                if ($pasivo->tipo->nombre === 'Adelantos personal') {
                    if ($esEfectivo) $cajaAbierta->ingresos = ($cajaAbierta->ingresos ?? 0) + $monto;
                    $tipoOp = 'ingreso';
                    $partida = 'Liquidación Adelanto';
                } elseif (in_array(strtolower($pasivo->tipo->nombre), ['adelanto clientes', 'adelanto de clientes'])) {
                    if ($esEfectivo) $cajaAbierta->sustracciones = ($cajaAbierta->sustracciones ?? 0) + $monto;
                    $tipoOp = 'sustraccion';
                    $partida = 'Entrega Producto (Adelanto)';
                } elseif (in_array(strtolower($pasivo->tipo->nombre), ['compras a crédito', 'compras a credito'])) {
                    if ($esEfectivo) $cajaAbierta->sustracciones = ($cajaAbierta->sustracciones ?? 0) + $monto;
                    $tipoOp = 'sustraccion';
                    $partida = 'Pago Compra Crédito';
                } elseif (in_array(strtolower($pasivo->tipo->nombre), ['aporte', 'aportes'])) {
                    if ($esEfectivo) $cajaAbierta->sustracciones = ($cajaAbierta->sustracciones ?? 0) + $monto;
                    $tipoOp = 'sustraccion';
                    $partida = 'Devolución Aporte';
                } else {
                    if ($esEfectivo) $cajaAbierta->egresos = ($cajaAbierta->egresos ?? 0) + $monto;
                    $tipoOp = 'gasto';
                    $partida = 'Pago Pasivo';
                }
                
                if ($esEfectivo) {
                    $cajaAbierta->save();
                }

                OperacionCaja::create([
                    'cierre_caja_id' => $cajaAbierta->id,
                    'user_id' => Auth::id(),
                    'tipo' => $tipoOp,
                    'partida' => $partida,
                    'concepto' => ($tipoOp === 'ingreso' ? 'Recepción de pago/saldado: ' : 'Pago de ') . $pasivo->tipo->nombre . ': ' . ($pasivo->empresa_persona ?? $pasivo->nombre) . ($pasivo->documento ? ' | ' . $pasivo->documento : ''),

                    'importe' => $monto,
                    'metodo_pago' => $metodoPago,
                    'es_efectivo' => $esEfectivo,
                ]);

                // Transferencia y Yape/Plin son dinero digital: se registran en la cuenta bancaria
                if (in_array(strtolower($metodoPago), ['transferencia', 'yape/plin', 'yape', 'plin'], true)) {
                    $banco = \App\Models\CuentaBancaria::preferidaParaUsuario();
                    if ($banco) {
                        $tipoMovBanco = in_array($tipoOp, ['ingreso', 'aporte']) ? 'ingreso' : 'egreso';
                        \App\Models\BancoMovimiento::create([
                            'cuenta_bancaria_id' => $banco->id,
                            'user_id' => Auth::id(),
                            'tipo' => $tipoMovBanco,
                            'clasificacion' => in_array($tipoOp, ['gasto', 'sustraccion']) ? $tipoOp : null,
                            'monto' => $monto,
                            'concepto' => $partida . ': ' . ($pasivo->empresa_persona ?? $pasivo->nombre),
                            'referencia' => $request->documento_pago ?? $pasivo->documento,
                            'fecha' => $request->fecha_pago,
                            'sucursal_id' => Auth::user()->branch_id,
                        ]);
                        if ($tipoMovBanco === 'egreso') {
                            $banco->decrement('saldo_actual', $monto);
                        } else {
                            $banco->increment('saldo_actual', $monto);
                        }
                    }
                }
            }

            DB::commit();

            return back()->with('success', 'Pago registrado correctamente.')->with('pago_id', $pago->id);
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Error al registrar el pago: ' . $e->getMessage());
        }
    }

    public function ticketPago($id)
    {
        $pago = PasivoPago::with(['pasivo.tipo', 'pasivo.company', 'pasivo.sucursal', 'user'])->findOrFail($id);
        $company = $pago->pasivo->company ?? Company::first();

        $pdf = Pdf::loadView('pasivos.ticket', compact('pago', 'company'))
            ->setPaper([0, 0, 226, 600], 'portrait'); // Tamaño térmico aprox

        return $pdf->stream('ticket_pago_pasivo_' . $pago->id . '.pdf');
    }

    public function ticketRegistro($id)
    {
        $pasivo = Pasivo::with(['tipo', 'sucursal', 'company', 'user'])->findOrFail($id);
        $company = $pasivo->company ?? Company::first();

        $pdf = Pdf::loadView('pasivos.ticket_registro', compact('pasivo', 'company'))
            ->setPaper([0, 0, 226, 600], 'portrait');

        return $pdf->stream('ticket_registro_pasivo_' . $pasivo->id . '.pdf');
    }

    public function edit($id)
    {
        $pasivo = Pasivo::with('tipo')->findOrFail($id);
        return response()->json($pasivo);
    }

    /**
     * Historial de pagos de un pasivo (para el modal "Historial de Pagos",
     * análogo a ActivoCorrienteController::historial()).
     */
    public function historial($id)
    {
        $pasivo = Pasivo::with(['pagos.user'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'pasivo' => [
                'nombre'        => $pasivo->nombre,
                'monto'         => $pasivo->monto,
                'monto_pagado'  => $pasivo->monto_pagado ?? 0,
                'saldo'         => $pasivo->saldo,
            ],
            'pagos' => $pasivo->pagos->sortBy('created_at')->values()->map(fn($p) => [
                'id'          => $p->id,
                'monto'       => $p->monto,
                'fecha_pago'  => optional($p->created_at)->format('d/m/Y H:i') ?? $p->fecha_pago->format('d/m/Y'),
                'metodo_pago' => $p->metodo_pago,
                'referencia'  => $p->documento_pago,
                'recibo'      => 'PAG-' . str_pad($p->id, 6, '0', STR_PAD_LEFT),
                'observaciones' => $p->observaciones,
                'user'        => $p->user->name ?? 'Sistema',
            ]),
        ]);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'tipo_pasivo_id' => 'required|exists:tipo_pasivos,id',
            'nombre' => 'required|string|max:255',
            'monto' => 'required|numeric|min:0',
            'fecha_registro' => 'required|date',
            'documento' => 'nullable|string|max:255',
            'observaciones' => 'nullable|string'
        ]);

        $pasivo = Pasivo::findOrFail($id);
        $pasivo->update($request->all());

        return redirect()->route('pasivos.index')->with('success', 'Pasivo actualizado correctamente');
    }
}
