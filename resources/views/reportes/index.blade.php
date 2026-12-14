@extends('layout.app')

@section('title', 'Area Reportes')

@section('content')
    <div class="container-fluid py-3">
        <!-- Header -->
        <div class="row mb-3">
            <div class="col-12">
                <h4 class="text-secondary border-bottom pb-2">Area Reportes</h4>
            </div>
        </div>

        <!-- Filters -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-body bg-light">
                <form id="filterForm">
                    <div class="row g-3">
                        <!-- Row 1 -->
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Desde:</label>
                            <input type="date" class="form-control form-control-sm" name="desde"
                                value="{{ date('Y-m-01') }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Hasta:</label>
                            <input type="date" class="form-control form-control-sm" name="hasta"
                                value="{{ date('Y-m-d') }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Local:</label>
                            <select class="form-select form-select-sm" name="local_id" id="localSelector">
                                <option value="">Todas las sucursales</option>
                                @foreach ($locales as $local)
                                    <option value="{{ $local->id }}"
                                        {{ session('active_branch_id') == $local->id ? 'selected' : '' }}>
                                        {{ $local->nombre ?? $local->razon_social }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <!-- Row 2: Main Selector -->
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-primary">REPORTES:</label>
                            <select class="form-select" name="report_id" id="reportSelector">
                                @foreach ($reportTypes as $category => $reports)
                                    <optgroup label="{{ ucfirst($category) }}">
                                        @foreach ($reports as $id => $name)
                                            <option value="{{ $id }}">{{ $name }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end gap-2">
                            <button type="button" class="btn btn-dark" id="btnSearch">
                                <i class="bx bx-search"></i> Buscar
                            </button>
                            <button type="button" class="btn btn-danger" id="btnPrint">
                                <i class="fas fa-file-pdf"></i> Imprimir
                            </button>
                            <button type="button" class="btn btn-success" id="btnExport">
                                <i class="fas fa-file-csv"></i> Exportar
                            </button>
                        </div>

                        <!-- Row 3: Secondary Filters -->
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Familia:</label>
                            <select class="form-select form-select-sm" name="familia_id">
                                <option value="">Todos</option>
                                @foreach ($familias as $familia)
                                    <option value="{{ $familia->id }}">{{ $familia->nombre }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Tipo Comprobante:</label>
                            <select class="form-select form-select-sm" name="tipo_comprobante">
                                <option value="">Todos</option>
                                <option value="boleta">Boleta</option>
                                <option value="factura">Factura</option>
                                <option value="ticket">Ticket</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Vendedor:</label>
                            <select class="form-select form-select-sm" name="vendedor_id">
                                <option value="">Todos</option>
                                @foreach ($vendedores as $vendedor)
                                    <option value="{{ $vendedor->id }}">{{ $vendedor->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Codigo Barras:</label>
                            <input type="text" class="form-control form-control-sm" name="codigo_barras">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Cliente:</label>
                            <select class="form-select form-select-sm" name="cliente_id">
                                <option value="">Todos</option>
                                @foreach ($clientes as $cliente)
                                    <option value="{{ $cliente->id }}">{{ $cliente->nombre }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Tipo de movimiento:</label>
                            <select class="form-select form-select-sm" name="tipo_movimiento" id="tipoMovimientoSelect">
                                <option value="">Todos</option>
                                <option value="ingreso">Ingreso</option>
                                <option value="gasto">Gasto</option>
                                <option value="sustraccion">Sustracción</option>
                                <option value="aporte">Aporte</option>
                            </select>
                        </div>
                        <div class="col-md-3" id="div_dias_vencer">
                            <label class="form-label small fw-bold">Días a vencer:</label>
                            <input type="number" class="form-control form-control-sm" name="dias_vencer" placeholder="Ej: 90">
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Results -->
        <style>
            /* En celular la tabla del reporte se desliza de lado en lugar de quedarse cortada */
            #resultsContainer { overflow-x: auto; -webkit-overflow-scrolling: touch; }
            #resultsContainer table { min-width: 720px; }
        </style>
        <div id="resultsContainer" class="card shadow-sm border-0 min-vh-50">
            <div class="card-body text-center py-5">
                <h5 class="text-muted">Seleccione un reporte y haga clic en Buscar</h5>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
            // El filtro "Tipo de movimiento" depende del reporte: caja o banco
            function ajustarFiltroTipoMovimiento() {
                const sel = document.getElementById('reportSelector');
                const txt = (sel.options[sel.selectedIndex]?.text || '').toLowerCase();
                const campo = document.getElementById('tipoMovimientoSelect');
                const cont = campo.closest('.col-md-3');
                const esCaja = txt.includes('caja') && txt.includes('movimientos');
                const esBanco = txt.includes('banco') && txt.includes('movimientos');
                cont.style.display = (esCaja || esBanco) ? '' : 'none';
                const opciones = esBanco
                    ? [['', 'Todos'], ['ingreso', 'Ingreso'], ['egreso', 'Egreso'], ['gasto', 'Gasto'], ['sustraccion', 'Sustracción'], ['aporte', 'Aporte']]
                    : [['', 'Todos'], ['ingreso', 'Ingreso'], ['gasto', 'Gasto'], ['sustraccion', 'Sustracción'], ['aporte', 'Aporte']];
                const actual = campo.value;
                campo.innerHTML = opciones.map(o => `<option value="${o[0]}">${o[1]}</option>`).join('');
                campo.value = opciones.some(o => o[0] === actual) ? actual : '';
            }
            ajustarFiltroTipoMovimiento();

            document.getElementById('reportSelector').addEventListener('change', function () {
                ajustarFiltroTipoMovimiento();
                document.getElementById('btnSearch').click();
            });

            document.getElementById('btnSearch').addEventListener('click', function () {
                // Show loading
                document.getElementById('resultsContainer').innerHTML =
                    '<div class="text-center py-5"><i class="fas fa-spinner fa-spin fa-3x text-primary"></i><br>Cargando...</div>';

                const form = document.getElementById('filterForm');
                const formData = new FormData(form);
                const params = new URLSearchParams(formData);

                fetch("{{ route('reportes.busqueda') }}?" + params.toString())
                    .then(response => response.text())
                    .then(html => {
                        document.getElementById('resultsContainer').innerHTML = html;
                        // Guardar estado
                        saveReportState();
                    })
                    .catch(err => {
                        document.getElementById('resultsContainer').innerHTML =
                            '<div class="alert alert-danger">Error al cargar reporte</div>';
                    });
            });

            // Función para guardar el estado de los filtros
            function saveReportState() {
                const form = document.getElementById('filterForm');
                const formData = new FormData(form);
                const state = {};
                formData.forEach((value, key) => {
                    state[key] = value;
                });
                sessionStorage.setItem('reportes_last_state', JSON.stringify(state));
            }

            // Función para restaurar el estado de los filtros
            function restoreReportState() {
                const stateJson = sessionStorage.getItem('reportes_last_state');
                if (stateJson) {
                    const state = JSON.parse(stateJson);
                    const form = document.getElementById('filterForm');
                    
                    Object.keys(state).forEach(key => {
                        const field = form.querySelector(`[name="${key}"]`);
                        if (field) {
                            field.value = state[key];
                        }
                    });
                    
                    ajustarFiltroTipoMovimiento();

                    // Si se restauró el estado, ejecutar la búsqueda automáticamente
                    if (state.report_id) {
                        setTimeout(() => {
                            document.getElementById('btnSearch').click();
                        }, 100);
                    }
                }
            }

            // Ejecutar restauración al cargar la página
            document.addEventListener('DOMContentLoaded', function() {
                // Pequeño delay para asegurar que otros scripts (como select2 si los hay) estén listos
                setTimeout(restoreReportState, 200);
            });

            document.getElementById('btnPrint').addEventListener('click', function () {
                const form = document.getElementById('filterForm');
                const formData = new FormData(form);
                const params = new URLSearchParams(formData);
                window.open("{{ route('reportes.pdf') }}?" + params.toString(), '_blank');
            });

            document.getElementById('btnExport').addEventListener('click', function () {
                const form = document.getElementById('filterForm');
                const formData = new FormData(form);
                const params = new URLSearchParams(formData);
                window.location.href = "{{ route('reportes.export') }}?" + params.toString();
            });
        </script>
    @endpush
@endsection