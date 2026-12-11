<?php
ob_start();
$user = include(__DIR__ . '/../src/user_session.php');
?>

<!-- ========================
        Start Page Content
    ========================= -->

<div class="page-wrapper">

    <!-- Start Content -->
    <div class="content">

        <!-- Page Header -->
        <div class="d-flex align-items-center justify-content-between gap-2 mb-4 flex-wrap">
            <div class="breadcrumb-arrow">
                <h4 class="mb-1">Salida de Donativo</h4>
                <div class="text-end">
                    <ol class="breadcrumb m-0 py-0">
                        <li class="breadcrumb-item"><a href="index.php">Home</a></li>
                        <li class="breadcrumb-item"><a href="inventario-donativos.php">Donativos</a></li>
                        <li class="breadcrumb-item active">Salida</li>
                    </ol>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="badge badge-soft-primary"><i class="ti ti-gift me-1"></i>Origen: DONADO</span>
                <span class="badge badge-soft-info">Salida en piezas</span>
                <span class="badge badge-soft-success">Sin cobro</span>
            </div>
        </div>
        <!-- End Page Header -->

        <div id="alert_placeholder" class="mb-3"></div>

        <!-- 1. Destinatario -->
        <div class="card">
            <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                <h6 class="mb-0">1 · ¿A quién se entrega?</h6>
                <div class="btn-group" role="group">
                    <input type="radio" class="btn-check" name="tipo_salida" id="con_receta" value="con" checked>
                    <label class="btn btn-outline-primary btn-sm" for="con_receta"><i class="ti ti-prescription me-1"></i>Con receta</label>
                    <input type="radio" class="btn-check" name="tipo_salida" id="sin_receta" value="sin">
                    <label class="btn btn-outline-primary btn-sm" for="sin_receta"><i class="ti ti-user-heart me-1"></i>Sin receta</label>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-lg-5 position-relative">
                        <label class="form-label" for="buscar_paciente">Paciente / beneficiario <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <input type="text" class="form-control" id="buscar_paciente" placeholder="Nombre y apellido" autocomplete="off">
                            <button class="btn btn-outline-primary" type="button" onclick="BuscarPacienteSalida()"><i class="ti ti-search"></i></button>
                        </div>
                        <div class="list-group position-absolute w-100 shadow-sm d-none" id="resultados_paciente" style="z-index:10"></div>
                        <div class="fs-12 mt-1" id="paciente_seleccionado"><span class="text-muted">¿No aparece? Debe registrarse primero en <a href="patients.php">Pacientes</a>.</span></div>
                    </div>
                    <div class="col-lg-7" id="panel_receta">
                        <label class="form-label" for="receta">Receta <span class="text-danger">*</span></label>
                        <select class="form-select" id="receta" disabled><option value="">Primero seleccione al paciente</option></select>
                        <div class="fs-12 text-muted mt-1">La consulta y el paciente se toman de la receta.</div>
                    </div>
                    <div class="col-lg-7 d-none" id="panel_sin_receta">
                        <div class="alert alert-warning d-flex gap-2 mb-0 py-2 fs-13 align-items-center">
                            <i class="ti ti-shield-lock fs-18"></i>
                            <div>Los medicamentos <strong>controlados</strong> solo se entregan <strong>con receta</strong>.</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 2. Medicamentos -->
        <div class="card">
            <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div>
                    <h6 class="mb-0">2 · Medicamentos a entregar</h6>
                    <span class="fs-12 text-muted"><i class="ti ti-sort-ascending-numbers me-1"></i>Lote automático: primero el que caduca antes; se puede elegir otro</span>
                </div>
                <div class="input-group" style="max-width:380px">
                    <span class="input-group-text"><i class="ti ti-barcode"></i></span>
                    <input type="text" class="form-control" id="escanear_salida" placeholder="Escanee el código de barras" autocomplete="off">
                </div>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table border align-middle mb-2" id="tabla_salida">
                        <thead class="table-light"></thead>
                        <tbody><tr><td class="text-muted text-center py-4">Seleccione al paciente y la receta.</td></tr></tbody>
                    </table>
                </div>
                <datalist id="stock_medicamentos"></datalist>
                <button type="button" class="btn btn-outline-primary btn-sm d-none" id="btn_agregar_salida" onclick="AgregarRenglonSinReceta()"><i class="ti ti-plus me-1"></i>Agregar medicamento</button>

                <div class="row mt-4 g-3">
                    <div class="col-lg-7">
                        <label class="form-label" for="observaciones">Observaciones</label>
                        <input type="text" class="form-control" id="observaciones" maxlength="1000" placeholder="Opcional">
                        <div class="fs-12 text-muted mt-2"><i class="ti ti-lock me-1"></i>Entregado por: <strong id="responsable"></strong> · usuario de la sesión</div>
                    </div>
                    <div class="col-lg-5">
                        <div class="border rounded p-3">
                            <div class="d-flex justify-content-between mb-2"><span>Total de piezas</span><strong id="total_piezas">0</strong></div>
                            <div class="d-flex justify-content-between mb-2"><span>Valor de referencia (estimado)</span><strong id="total_valor">$0.00</strong></div>
                            <div class="d-flex justify-content-between"><span>Cobro al paciente</span><strong class="text-success">$0.00</strong></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card-footer d-flex justify-content-between align-items-center gap-2 flex-wrap">
                <span class="text-danger fs-13" id="bloqueos_salida"></span>
                <div class="d-flex gap-2 ms-auto">
                    <a href="inventario-donativos.php" class="btn btn-outline-light">Cancelar</a>
                    <button type="button" class="btn btn-primary" id="btn_registrar_salida" onclick="RegistrarSalida()"><i class="ti ti-device-floppy me-1"></i>Registrar salida</button>
                </div>
            </div>
        </div>

    </div>
    <!-- End Content -->

</div>

<!-- Confirmación -->
<div class="modal fade" id="modal_salida_ok" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-body text-center p-4">
                <span class="avatar avatar-lg rounded-circle bg-success mb-3"><i class="ti ti-check fs-24"></i></span>
                <h5 class="mb-1">Salida <span id="salida_ok_folio"></span> registrada</h5>
                <p class="text-muted mb-3 fs-13" id="salida_ok_resumen"></p>
                <div class="d-flex justify-content-center gap-2">
                    <a href="salida-donativo.php" class="btn btn-outline-light btn-sm">Registrar otra</a>
                    <a href="movimientos-donativos.php" class="btn btn-primary btn-sm">Ver movimientos</a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        IniciarSalida();
    });
</script>
<?php require_once '../partials/footer.php'; ?>

<!-- ========================
        End Page Content
    ========================= -->

<?php
$content = ob_get_clean();

require_once '../partials/main.php'; ?>
