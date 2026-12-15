<?php

namespace App\Services;


use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Models\CierreCaja;
use App\Models\Deuda;
use App\Models\AlmacenIngresoDetalle;
use App\Models\CompanyDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;
use Illuminate\Support\Facades\Auth;

class VentaService
{
    protected StockService $stockService;

    public function __construct(StockService $stockService)
    {
        $this->stockService = $stockService;
    }

    /**
     * Crea y persiste una venta a partir de los datos del ticket.
     *
     * @param mixed $ticketRaw Puede ser array (ya decodificado) o string JSON (posible con comillas escapadas)
     * @param mixed $clienteRaw Puede ser array o string JSON
     * @param array $meta Debe contener:
     *   - user (User) requerido
     *   - company (Company) requerido
     *   - serie (string) requerido
     *   - tipo_documento (string) requerido ('boleta','factura',...)
     *   - tipo_pago_id (int) requerido
     *   - entrega (float) requerido
     *   - observaciones (string|null) opcional
     *   - proforma (int|0) opcional
     *
     * @return Venta
     *
     * @throws Exception en caso de error
     */
    /**
     * Rechaza la venta si alguna cantidad supera el stock real de la sucursal del usuario.
     * Suma por producto (y línea si viene) todo lo que hay en el ticket, igual que el descuento FIFO.
     */
    private function validarStockDeCotizacion(array $ticket, $user): void
    {
        $pedido = [];
        foreach ($ticket as $item) {
            $prodId = $item['producto_id'] ?? ($item['id'] ?? null);
            if (!$prodId) {
                continue;
            }
            // Misma presentación que usa el descuento de stock (product_linea_id), y solo si pertenece al producto
            $lineaId = $this->lineaValida($prodId, $item['product_linea_id'] ?? null);
            $k = $prodId . '|' . ($lineaId ?: '');
            $pedido[$k]['producto_id'] = $prodId;
            $pedido[$k]['linea_id'] = $lineaId;
            $pedido[$k]['nombre'] = $pedido[$k]['nombre'] ?? ($item['nombre'] ?? "Producto {$prodId}");
            $pedido[$k]['cantidad'] = ($pedido[$k]['cantidad'] ?? 0) + (float) ($item['cantidad'] ?? 0);
        }

        $faltantes = [];
        foreach ($pedido as $p) {
            $q = AlmacenIngresoDetalle::where('producto_id', $p['producto_id'])
                ->whereHas('ingreso', function ($q) use ($user) {
                    if ($user->branch_id) {
                        $q->where('sucursal_id', $user->branch_id);
                    }
                })
                ->where('cantidad', '>', 0);
            if ($p['linea_id']) {
                $q->where('producto_linea_id', $p['linea_id']);
            }
            $stock = (float) $q->sum('cantidad');
            if ($p['cantidad'] > $stock + 0.0001) {
                $faltantes[] = "{$p['nombre']} (pide {$p['cantidad']}, stock {$stock})";
            }
        }

        if ($faltantes) {
            Log::warning('Venta rechazada por stock insuficiente', [
                'user_id' => $user->id,
                'sucursal' => $user->branch_id,
                'faltantes' => $faltantes,
                'ticket' => array_map(fn($i) => [
                    'producto_id' => $i['producto_id'] ?? null,
                    'id' => $i['id'] ?? null,
                    'product_linea_id' => $i['product_linea_id'] ?? null,
                    'producto_linea_id' => $i['producto_linea_id'] ?? null,
                    'almacen_detalle_id' => $i['almacen_detalle_id'] ?? null,
                    'cantidad' => $i['cantidad'] ?? null,
                ], $ticket),
            ]);
            throw new Exception('Stock insuficiente para vender: ' . implode('; ', $faltantes) . '. Ajusta las cantidades, o si el producto se obtiene por conversión/rotura de otro, haz primero la conversión.');
        }
    }

    /**
     * Devuelve la presentación (producto_lineas.id) solo si realmente pertenece al producto;
     * un dato desfasado del ticket (de otra presentación/producto) se ignora en vez de dar stock 0.
     */
    private function lineaValida($productoId, $lineaId)
    {
        if (!$lineaId) {
            return null;
        }
        $ok = \Illuminate\Support\Facades\DB::table('producto_lineas')->where('id', $lineaId)->where('producto_id', $productoId)->exists();
        return $ok ? $lineaId : null;
    }

    public function crearVentaDesdeTicket($ticketRaw, $clienteRaw, array $meta): Venta
    {
        // Validaciones mínimas de meta
        if (empty($meta['user']) || empty($meta['company']) || empty($meta['serie']) || empty($meta['tipo_documento']) || !isset($meta['tipo_pago_id']) || !isset($meta['entrega'])) {
            throw new Exception('Parámetros insuficientes para crear la venta (user, company, serie, tipo_documento, tipo_pago_id, entrega).');
        }

        $user = $meta['user'];
        $company = $meta['company'];
        $serie = $meta['serie'];
        $tipoDocumento = $meta['tipo_documento'];
        $tipoPagoId = $meta['tipo_pago_id'];
        $entrega = (float) $meta['entrega'];
        $observaciones = $meta['observaciones'] ?? '';
        $proforma = $meta['proforma'] ?? 0;
        $exonerarIgv = (bool) ($meta['exonerar_igv'] ?? false);
        $tasaIgv = (float) ($meta['tasa_igv'] ?? 18);
        if (!in_array($tasaIgv, array_map('floatval', config('ventas.tasas_igv', [18])), true)) {
            $tasaIgv = 18.0; // solo se aceptan las tasas permitidas
        }

        // Decodificar ticket y cliente si vienen como strings (mantenemos la lógica de manejo de comillas extra)
        $ticket = $this->decodePossibleEscapedJson($ticketRaw);
        $clienteData = $this->decodePossibleEscapedJson($clienteRaw);

        if (!is_array($ticket)) {
            Log::error('Error decodificando ticket en VentaService', ['ticket_raw' => $ticketRaw, 'ticket_decoded' => $ticket]);
            throw new Exception('Error al procesar los datos del ticket');
        }
        if (empty($ticket)) {
            throw new Exception('El ticket no puede estar vacío');
        }

        $ticket = $this->aplicarTransferenciaGratuita($ticket);

        // La venta siempre controla el stock (la cotización no); las proformas no descuentan stock.
        if (empty($proforma)) {
            $this->validarStockDeCotizacion($ticket, $user);
        }

        DB::beginTransaction();
        Log::info('VentaService: Iniciando creación de venta', [
            'meta' => $meta,
            'ticket_count' => count($ticket)
        ]);

        try {
            // Requerir caja específicamente seleccionada
            $openCaja = requireSelectedCaja('realizar la venta');

            // Calcular totales considerando el tipo de impuesto de los productos
            $total = 0;
            $igv_total = 0;
            $total_descuento = 0;
            // Variables para desglosar (aunque por ahora solo usamos total e igv para guardar)
            $op_gravadas = 0;
            $op_exoneradas = 0;
            $op_inafectas = 0;

            foreach ($ticket as $item) {
                if (isset($item['precio']) && isset($item['cantidad'])) {
                    $precio_original = floatval($item['precio']);
                    $cantidad = floatval($item['cantidad']); // Cambio intval -> floatval just in case
                    $importe_pagado = floatval($item['importe'] ?? ($precio_original * $cantidad));

                    $importe_original = $precio_original * $cantidad;
                    $total_descuento += ($importe_original - $importe_pagado);

                    $total += $importe_pagado;
                    
                    $itemName = $item['nombre'] ?? 'S/N';
                    Log::debug("Item sumado al total: {$itemName} | P: {$precio_original} | C: {$cantidad} | Imp: {$importe_pagado} | Total acumulado: {$total}");

                    // Determinar tipo de impuesto del producto
                    $tipoImpuesto = 10; // Por defecto Gravado - Operación Onerosa
                    $prodId = $item['producto_id'] ?? ($item['id'] ?? null);

                    if ($prodId) {
                        $producto = \App\Models\Producto::find($prodId);
                        if ($producto) {
                            $tipoImpuesto = $producto->tipo_impuesto;
                        }
                    }

                    // Calcular según tipo
                    if ($exonerarIgv) {
                        $op_exoneradas += $importe_pagado;
                    } elseif (in_array(strtolower((string) $tipoImpuesto), ['20', 'exonerado'], true)) { // Exonerado - Operación Onerosa
                        $op_exoneradas += $importe_pagado;
                    } elseif (in_array(strtolower((string) $tipoImpuesto), ['30', 'inafecto'], true)) { // Inafecto - Operación Onerosa
                        $op_inafectas += $importe_pagado;
                    } else { // Gravado (10 u otros por defecto)
                        // El precio de venta incluye IGV; cambiar la tasa no altera el importe pagado.
                        $base = $importe_pagado / (1 + ($tasaIgv / 100));
                        $igv_item = $importe_pagado - $base;
                        $op_gravadas += $base;
                        $igv_total += $igv_item;
                    }
                } else {
                    Log::warning("Item SKIPPED en total calculation (falta precio o cantidad):", ['item' => $item]);
                }
            }

            $igv = round($igv_total, 2);
            $subtotal_gravado = round($total - $igv, 2); // Base total (gravada + exonerada + inafecta)

            // Obtener siguiente número
            $siguienteNumero = $this->obtenerSiguienteNumeroSerie($serie, $tipoDocumento, true);
            $documento = DB::table('documentos_sunat')
                ->where('nombre', 'like', '%' . $tipoDocumento . '%')
                ->first();

            if (!$documento) {
                throw new \Exception("Tipo de documento '{$tipoDocumento}' no reconocido en el sistema.");
            }

            //aumentar en uno numero companies_document
            $companyDocument = CompanyDocument::where('company_id', $company->id)
                ->where('sunat_document_id', $documento->id_tido)
                ->where('branch_id', Auth::user()->branch_id)
                ->first();

            // Si se reutilizó un número libre (hueco de una anulación interna), el contador no retrocede
            $companyDocument->number = max((int) $companyDocument->number, (int) $siguienteNumero);
            $companyDocument->save();

            // Crear la venta
            $venta = new Venta();
            $venta->id_empresa = $company->id;
            $venta->id_tido = $documento->id_tido;
            // El cliente puede llegar sin ID (venta a "Cliente Varios"): tratamos
            // null, string vacío o valores no numéricos como el cliente genérico 999999.
            // Usar solo "?? 999999" no alcanza porque "" no es null y rompería el INSERT.
            $clienteId = $clienteData['id'] ?? null;
            $venta->id_cliente = (is_numeric($clienteId) && (int) $clienteId > 0) ? (int) $clienteId : 999999;
            $venta->id_tipo_pago = $tipoPagoId;
            $venta->fecha_emision = now();
            
            $plazo_dias = (int) ($meta['plazo_dias'] ?? 0);
            $venta->fecha_vencimiento = now()->addDays($plazo_dias);
            $venta->condiciones_pago = $plazo_dias > 0 ? "Crédito {$plazo_dias} días" : "Contado";

            $venta->serie = $serie;
            $venta->numero = $siguienteNumero;
            $venta->total = $total;
            $venta->monto_recibido = $entrega;
            $venta->vuelto = ($meta['cambio'] ?? 0);
            $venta->igv = $igv;
            $venta->exonerar_igv = $exonerarIgv;
            $venta->tasa_igv = $tasaIgv;
            $venta->observacion = $observaciones;
            $venta->estado = 1;
            $venta->enviado_sunat = false;
            $venta->pagado = $entrega >= $total ? 1 : 0;
            $venta->moneda = 1; // PEN por defecto
            $venta->apli_igv = true;
            $venta->sucursal = $user->branch_id; // Sincronizado con la sesión activa
            $venta->direccion = $clienteData['direccion'] ?? '-';
            $venta->cierre_caja_id = $openCaja->id;
            $venta->id_usuario = $meta['vendedor_id'] ?? $user->id;
            $venta->id_coti = $meta['id_coti'] ?? null;
            $venta->descuento_monto = $total_descuento > 0 ? $total_descuento : 0;
            $venta->descuento_porcentaje = ($total_descuento > 0 && ($total + $total_descuento) > 0) ? round(($total_descuento / ($total + $total_descuento)) * 100, 2) : 0;
            $venta->save();

            // PERSISTENCIA DE PAGOS (Módulo de Bancos / Pagos Mixtos)
            $cuentaBancaria = \App\Models\CuentaBancaria::preferidaParaUsuario();

            if (isset($meta['pago_mixto']) && !empty($meta['pago_mixto'])) {
                $pagoMixto = $meta['pago_mixto'];

                // Pago en Efectivo
                if (floatval($pagoMixto['efectivo']) > 0) {
                    \App\Models\VentaPago::create([
                        'venta_id' => $venta->id_venta,
                        'tipo_pago_id' => 1,
                        'monto' => $pagoMixto['efectivo'],
                    ]);
                }

                // Pago Digital → registrar en banco
                $montoDigital = floatval($pagoMixto['digital']);
                if ($montoDigital > 0) {
                    \App\Models\VentaPago::create([
                        'venta_id' => $venta->id_venta,
                        'tipo_pago_id' => $pagoMixto['tipo_pago_digital_id'],
                        'monto' => $montoDigital,
                        'cuenta_bancaria_id' => $cuentaBancaria?->id,
                    ]);

                    if ($cuentaBancaria) {
                        \App\Models\BancoMovimiento::create([
                            'cuenta_bancaria_id' => $cuentaBancaria->id,
                            'user_id' => $user->id,
                            'tipo' => 'ingreso',
                            'monto' => $montoDigital,
                            'concepto' => 'Venta POS (pago mixto digital)',
                            'referencia' => $venta->serie . '-' . str_pad($venta->numero, 8, '0', STR_PAD_LEFT),
                            'fecha' => now()->toDateString(),
                            'cierre_caja_id' => $openCaja->id,
                            'id_venta' => $venta->id_venta,
                            'sucursal_id' => $user->branch_id,
                        ]);
                        $cuentaBancaria->increment('saldo_actual', $montoDigital);
                    }
                }
            } else {
                // Pago simple
                $tipoPago = \App\Models\TipoPago::find($tipoPagoId);
                $esDigital = $tipoPago && $tipoPago->es_digital;
                $montoVenta = min($entrega, $total); // solo lo que cubre la venta

                \App\Models\VentaPago::create([
                    'venta_id' => $venta->id_venta,
                    'tipo_pago_id' => $tipoPagoId,
                    'monto' => $montoVenta,
                    'cuenta_bancaria_id' => ($esDigital && $cuentaBancaria) ? $cuentaBancaria->id : null,
                ]);

                // Si es digital, registrar movimiento bancario
                if ($esDigital && $cuentaBancaria && $montoVenta > 0) {
                    \App\Models\BancoMovimiento::create([
                        'cuenta_bancaria_id' => $cuentaBancaria->id,
                        'user_id' => $user->id,
                        'tipo' => 'ingreso',
                        'monto' => $montoVenta,
                        'concepto' => 'Venta POS - ' . ($tipoPago->nombre ?? 'Pago digital'),
                        'referencia' => $venta->serie . '-' . str_pad($venta->numero, 8, '0', STR_PAD_LEFT),
                        'fecha' => now()->toDateString(),
                        'cierre_caja_id' => $openCaja->id,
                        'id_venta' => $venta->id_venta,
                        'sucursal_id' => $user->branch_id,
                    ]);
                    $cuentaBancaria->increment('saldo_actual', $montoVenta);
                }
            }

            // Si hay un saldo pendiente (crédito o pago parcial), REQUERIR UN CLIENTE REAL
            if ($entrega < $total) {
                // El ID 999999 suele ser el "Cliente Contado/Contable" genérico
                if (!isset($clienteData['id']) || empty($clienteData['id']) || $clienteData['id'] == 999999) {
                    throw new Exception('Las ventas al crédito o con pagos parciales requieren la identificación de un cliente específico en el sistema.');
                }

                $montoDeuda = $total - $entrega;

                $deuda = new Deuda();
                $deuda->cliente_id = $clienteData['id'];
                $deuda->venta_id = $venta->id_venta;
                $deuda->numero_comprobante = $venta->serie . '-' . str_pad($venta->numero, 8, '0', STR_PAD_LEFT);
                $deuda->tipo_documento = $tipoDocumento;
                $deuda->monto_total = $total;
                $deuda->monto_pagado = $entrega;
                $deuda->monto_deuda = $montoDeuda;
                $deuda->fecha_venta = now();
                $plazo = (int) ($meta['plazo_dias'] ?? 30);
                $deuda->fecha_vencimiento = now()->addDays($plazo); // Días especificados o 30 por defecto
                $deuda->estado = Deuda::ESTADO_PENDIENTE;
                $deuda->observaciones = $observaciones;
                $deuda->user_id = $user->id;
                $deuda->sucursal_id = $user->branch_id; // Sincronizado con la sesión activa
                $deuda->save();

                // NOTA: Las cuentas por cobrar se gestionan desde la tabla 'deudas'.
                // No se duplican en activos corrientes para evitar inconsistencias.

                Log::info("Deuda creada para cliente {$clienteData['id']} por monto S/ {$montoDeuda}", [
                    'venta_id' => $venta->id_venta,
                    'deuda_id' => $deuda->id,
                    'cliente' => $clienteData['nombre'] ?? 'Sin nombre'
                ]);
            }
            // Crear detalles y actualizar stock
            foreach ($ticket as $index => $item) {
                $cantidad = floatval($item['cantidad'] ?? 1);
                $precio_original = floatval($item['precio'] ?? 0);
                $importe_pagado = floatval($item['importe'] ?? ($precio_original * $cantidad));

                $detalle = new VentaDetalle();
                $detalle->id_venta = $venta->id_venta;
                $prodId = $item['producto_id'] ?? ($item['id'] ?? null);
                $detalle->servicio_id = $prodId;

                $nombreServicio = $item['nombre'] ?? 'Producto sin nombre';
                $marca = $item['marca'] ?? null;

                // Si no viene marca del frontend, intentar buscarla en DB
                if (empty($marca) && $prodId) {
                    $productoModel = \App\Models\Producto::with('marca')->find($prodId);
                    if ($productoModel && $productoModel->marca) {
                        $marca = $productoModel->marca->nombre;
                    }
                }

                // La marca se agrega una sola vez: cuando el ticket viene de una venta anulada que se retoma,
                // el nombre ya trae " / marca" al final y volver a sumarla la duplicaba en cada ciclo.
                $nombreServicio = $this->quitarMarcasRepetidas($nombreServicio);
                if (!empty($marca) && $marca !== '-' && !str_contains($marca, 'Sin marca')
                    && !str_ends_with(rtrim($nombreServicio), " / {$marca}")) {
                    $nombreServicio .= " / {$marca}";
                }

                $detalle->nombre_servicio = $nombreServicio;
                $detalle->cantidad = $cantidad;
                $detalle->precio_unitario = $precio_original;
                $precioReferencial = (float) ($item['precio_referencial'] ?? $item['pvp'] ?? $precio_original);
                if ($precio_original <= 0 && $importe_pagado <= 0 && $precioReferencial <= 0 && $prodId) {
                    $precioReferencial = (float) (\App\Models\Producto::whereKey($prodId)->value('pvp') ?? 0);
                }
                if ($precio_original <= 0 && $importe_pagado <= 0 && $precioReferencial <= 0) {
                    throw new Exception("El producto '{$nombreServicio}' tiene precio cero y necesita un precio referencial mayor a cero para declararlo como transferencia gratuita a SUNAT.");
                }
                $detalle->precio_referencial = $precioReferencial;
                $detalle->importe = $importe_pagado;
                $detalle->orden = $index + 1;
                $detalle->save();

                // Resolver el lote para descontar stock
                $almacenDetalleId = $item['almacen_detalle_id'] ?? null;

                // Resolver lotes a descontar — siempre termina en FIFO para cubrir cantidad completa
                $lineaId   = $this->lineaValida($item['producto_id'] ?? ($item['id'] ?? null), $item['product_linea_id'] ?? null);
                $lotesUsados = []; // [{id, cantidad_descontada, costo}]
                $restante  = $cantidad;

                // Si viene lote explícito del POS, consumirlo primero
                if ($almacenDetalleId) {
                    $loteExplicito = AlmacenIngresoDetalle::find((int) $almacenDetalleId);
                    if ($loteExplicito && $loteExplicito->cantidad > 0) {
                        $aDescontar = min($restante, (float) $loteExplicito->cantidad);
                        $this->stockService->decrementarStock($loteExplicito->id, $aDescontar);
                        $lotesUsados[] = ['id' => $loteExplicito->id, 'cantidad' => $aDescontar, 'costo' => (float) $loteExplicito->costo];
                        $restante -= $aDescontar;
                    }
                }

                // FIFO automático para cubrir lo que falte (o todo, si no hubo lote explícito)
                while ($restante > 0) {
                    $loteQuery = AlmacenIngresoDetalle::where('producto_id', $item['producto_id'])
                        ->whereHas('ingreso', function ($q) use ($user) {
                            if ($user->branch_id) {
                                $q->where('sucursal_id', $user->branch_id);
                            }
                        })
                        ->where('cantidad', '>', 0)
                        ->orderBy('id', 'asc');

                    if ($lineaId) {
                        $loteQuery->where('producto_linea_id', $lineaId);
                    }

                    // Excluir lotes ya procesados para no repetir
                    if (!empty($lotesUsados)) {
                        $loteQuery->whereNotIn('id', array_column($lotesUsados, 'id'));
                    }

                    $lote = $loteQuery->first();
                    if (!$lote) break;

                    $aDescontar = min($restante, (float) $lote->cantidad);
                    $this->stockService->decrementarStock($lote->id, $aDescontar);
                    $lotesUsados[] = ['id' => $lote->id, 'cantidad' => $aDescontar, 'costo' => (float) $lote->costo];
                    $restante -= $aDescontar;
                }

                if (!empty($lotesUsados)) {
                    // Costo unitario ponderado sobre las unidades realmente descontadas de stock
                    $cantidadDescontada = array_sum(array_column($lotesUsados, 'cantidad'));
                    $costoTotal = array_sum(array_map(fn($l) => $l['costo'] * $l['cantidad'], $lotesUsados));
                    $detalle->almacen_ingreso_detalle_id = $lotesUsados[0]['id'];
                    $detalle->costo_unitario = $cantidadDescontada > 0 ? $costoTotal / $cantidadDescontada : 0;
                    $detalle->save();
                } else {
                    Log::warning("No se encontró stock/lote para el producto ID {$item['producto_id']} en la venta {$venta->id_venta}");
                    if ($almacenDetalleId) {
                        $loteExplicito = $loteExplicito ?? AlmacenIngresoDetalle::find((int) $almacenDetalleId);
                        $detalle->almacen_ingreso_detalle_id = $almacenDetalleId;
                        $detalle->costo_unitario = $loteExplicito ? (float) $loteExplicito->costo : 0;
                        $detalle->save();
                    }
                }
            }

            // Actualizar totales de la caja abierta (registrar SOLO el monto efectivo real que queda en caja)
            try {
                // Solo sumamos a "ingresos" si el pago es en EFECTIVO
                $tipoPago = \App\Models\TipoPago::find($tipoPagoId);

                if ($entrega > 0 && $tipoPago && $tipoPago->es_efectivo) {
                    // Si paga con más (ej. 150) y el total es 135, a caja solo entran 135 (el resto es vuelto)
                    // Si paga con menos (ej. 100) y el total es 135, a caja entran 100 (pago parcial)
                    $monto_a_caja = ($entrega > $total) ? $total : $entrega;

                    $openCaja->ingresos = floatval($openCaja->ingresos ?? 0) + $monto_a_caja;
                    $openCaja->save();
                }
            } catch (\Throwable $e) {
                Log::error('Error actualizando totales de caja en VentaService: ' . $e->getMessage());
            }

            DB::commit();

            return $venta;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error creando venta en VentaService: ' . $e->getMessage(), ['exception' => $e]);
            throw $e instanceof Exception ? $e : new Exception('Error creando la venta: ' . $e->getMessage());
        }
    }

    /**
     * Decodifica un JSON posiblemente escapado o devuelve el valor si ya es array/null.
     *
     * @param mixed $raw
     * @return mixed
     */
    private function decodePossibleEscapedJson($raw)
    {
        if ($raw === null)
            return null;

        // Si ya es array, devolver tal cual
        if (is_array($raw))
            return $raw;

        if (is_string($raw)) {
            $str = $raw;
            if (strlen($str) >= 2 && $str[0] === '"' && $str[strlen($str) - 1] === '"') {
                $str = substr($str, 1, -1);
                $str = stripslashes($str);
            }
            $decoded = json_decode($str, true);
            return $decoded !== null ? $decoded : $str;
        }

        return $raw;
    }

    /**
     * Obtener el siguiente número para una serie (igual que el método previo del controller).
     */
    private function obtenerSiguienteNumero($empresaId, $serie)
    {
        $ultimaVenta = Venta::where('id_empresa', $empresaId)
            ->where('serie', $serie)
            // Convertimos el valor de la columna a unsigned (entero) para ordenar numéricamente
            ->orderByRaw('CAST(numero AS UNSIGNED) DESC')
            ->first();

        return $ultimaVenta ? (intval($ultimaVenta->numero) + 1) : 1;
    }

    /**
     * Quita los segmentos finales repetidos del nombre ("... / Balantech / Balantech" -> "... / Balantech").
     */
    /**
     * Productos marcados como transferencia gratuita (regalo): se venden a S/ 0.00 y conservan su valor
     * referencial (el PVP) para declararlos a SUNAT. Lo decide el servidor, no la pantalla.
     */
    private function aplicarTransferenciaGratuita(array $ticket): array
    {
        $ids = collect($ticket)->map(fn($i) => $i['producto_id'] ?? ($i['id'] ?? null))->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return $ticket;
        }

        $gratuitos = \App\Models\Producto::whereIn('id', $ids)->where('transferencia_gratuita', true)->pluck('pvp', 'id');
        if ($gratuitos->isEmpty()) {
            return $ticket;
        }

        foreach ($ticket as $k => $item) {
            $id = $item['producto_id'] ?? ($item['id'] ?? null);
            if ($id && $gratuitos->has($id)) {
                $referencial = (float) ($item['precio_referencial'] ?? 0);
                if ($referencial <= 0) {
                    $referencial = (float) ($item['pvp'] ?? 0);
                }
                if ($referencial <= 0) {
                    $referencial = (float) $gratuitos[$id];
                }
                $ticket[$k]['precio_referencial'] = $referencial;
                $ticket[$k]['precio'] = 0;
                $ticket[$k]['importe'] = 0;
            }
        }

        return $ticket;
    }

    private function quitarMarcasRepetidas(string $nombre): string
    {
        $partes = array_map('trim', explode(' / ', $nombre));
        while (count($partes) > 1 && $partes[count($partes) - 1] === $partes[count($partes) - 2]) {
            array_pop($partes);
        }
        return implode(' / ', $partes);
    }

    /**
     * Número libre más bajo de la serie: el de un comprobante anulado internamente (nunca enviado a SUNAT)
     * que dejó un hueco por debajo del último emitido, que no fue ocupado por otro comprobante vigente y que no tiene
     * por delante ningún comprobante ya enviado a SUNAT.
     * Así la numeración no queda con saltos cuando se anula uno que no era el último.
     */
    private function primerNumeroLibre($companyDoc, $user): ?int
    {
        $ultimo = (int) $companyDoc->number;

        $hueco = DB::table('ventas as a')
            ->where('a.id_empresa', $companyDoc->company_id)
            ->where('a.sucursal', $companyDoc->branch_id)
            ->where('a.id_tido', $companyDoc->sunat_document_id)
            ->where('a.serie', $companyDoc->series)
            ->where('a.estado', 0)
            ->where('a.enviado_sunat', 0)
            ->where('a.observacion', 'like', '%ANULACION INTERNA%')
            ->whereRaw('CAST(a.numero AS UNSIGNED) < ?', [$ultimo])
            ->whereNotExists(function ($q) use ($companyDoc) {
                $q->select(DB::raw(1))
                    ->from('ventas as b')
                    ->whereColumn('b.serie', 'a.serie')
                    ->whereColumn('b.numero', 'a.numero')
                    ->where('b.sucursal', $companyDoc->branch_id)
                    ->where('b.estado', '!=', 0);
            })
            // Solo se reutiliza si ningún comprobante con número MAYOR ya fue enviado a SUNAT: enviar el hueco
            // después de uno posterior dejaría a SUNAT con los correlativos fuera de orden.
            ->whereNotExists(function ($q) use ($companyDoc) {
                $q->select(DB::raw(1))
                    ->from('ventas as c')
                    ->whereColumn('c.serie', 'a.serie')
                    ->where('c.sucursal', $companyDoc->branch_id)
                    ->where('c.enviado_sunat', 1)
                    ->whereRaw('CAST(c.numero AS UNSIGNED) > CAST(a.numero AS UNSIGNED)');
            })
            ->orderByRaw('CAST(a.numero AS UNSIGNED) ASC')
            ->value('a.numero');

        return $hueco !== null ? (int) $hueco : null;
    }

    public function obtenerSiguienteNumeroSerie($serie, $tipoDocumento, $es_venta = false)
    {
        $user = Auth::user();
        $documento = DB::table('documentos_sunat')
            ->where('nombre', 'like', '%' . $tipoDocumento . '%')
            ->first();

        if (!$documento) {
            return $es_venta ? 1 : response()->json(['numero' => '00000001', 'error' => 'Documento no configurado']);
        }

        $companyDoc = CompanyDocument::where('company_id', $user->company_id)
            ->where('branch_id', $user->branch_id)
            ->where('sunat_document_id', $documento->id_tido)
            ->first();

        if ($companyDoc) {
            $siguienteNumero = $this->primerNumeroLibre($companyDoc, $user) ?? ($companyDoc->number + 1);
        } else {
            $siguienteNumero = $this->obtenerSiguienteNumero($user->company_id, $serie);
        }
        if ($es_venta) {
            return $siguienteNumero;
        }
        return response()->json([
            'numero' => str_pad($siguienteNumero, 8, '0', STR_PAD_LEFT),
            'serie' => $companyDoc ? $companyDoc->series : $serie
        ]);
    }
}
