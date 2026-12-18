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
                <h4 class="mb-1">Movimientos de Donativos</h4>
                <div class="text-end">
                    <ol class="breadcrumb m-0 py-0">
                        <li class="breadcrumb-item"><a href="index.php">Home</a></li>
                        <li class="breadcrumb-item"><a href="inventario-donativos.php">Donativos</a></li>
                        <li class="breadcrumb-item active">Movimientos</li>
                    </ol>
                </div>
            </div>
            <a href="javascript:void(0);" class="btn btn-icon btn-white" title="Actualizar" onclick="CargarOperaciones(1)"><i class="ti ti-refresh"></i></a>
        </div>
        <!-- End Page Header -->

        <div id="alert_placeholder" class="mb-3"></div>

        <div class="card mb-0">
            <div class="card-header d-flex align-items-center flex-wrap gap-2 justify-content-between">
                <h6 class="d-inline-flex align-items-center mb-0">Operaciones <span class="badge bg-danger ms-2" id="total_operaciones">0</span></h6>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <input type="text" class="form-control form-control-sm w-auto" id="filtro_folio" placeholder="Folio">
                    <select class="form-select form-select-sm w-auto" id="filtro_tipo">
                        <option value="">Todos los tipos</option>
                        <option value="ENTRADA_DONATIVO">Entradas</option>
                        <option value="SALIDA_DONATIVO">Salidas</option>
                        <option value="CANCELACION">Cancelaciones</option>
                    </select>
                    <select class="form-select form-select-sm w-auto" id="filtro_estatus">
                        <option value="">Todos los estatus</option>
                        <option value="APLICADA">Aplicada</option>
                        <option value="CANCELADA">Cancelada</option>
                    </select>
                    <input type="date" class="form-control form-control-sm w-auto" id="filtro_desde" title="Desde">
                    <input type="date" class="form-control form-control-sm w-auto" id="filtro_hasta" title="Hasta">
                </div>
            </div>
            <div class="card-body">
                <?php include_once '../partials/loading-section.php'; ?>
                <div class="table-responsive table-nowrap">
                    <table class="table border mb-0" id="tabla_operaciones">
                        <thead class="table-light">
                            <tr>
                                <th>Folio</th>
                                <th>Tipo</th>
                                <th>Fecha</th>
                                <th>Donante / Paciente</th>
                                <th>Responsable</th>
                                <th class="text-end">Piezas</th>
                                <th class="text-end">Valor ref.</th>
                                <th>Estatus</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <div class="mt-3" id="paginacion_operaciones"></div>
                <p class="fs-12 text-muted mt-3 mb-0"><i class="ti ti-shield-check me-1"></i>Ninguna operación se edita ni se borra. Para corregir un error se cancela con motivo y el sistema genera los movimientos inversos (folio CA-).</p>
            </div>
        </div>

    </div>
    <!-- End Content -->

</div>

<!-- Detalle -->
<div class="modal fade" id="modal_detalle" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="detalle_titulo"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="detalle_cuerpo"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-danger d-none" id="btn_abrir_cancelar"><i class="ti ti-arrow-back-up me-1"></i>Cancelar operación</button>
                <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<!-- Cancelar -->
<div class="modal fade" id="modal_cancelar" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-danger"><i class="ti ti-arrow-back-up me-1"></i>Cancelar <span id="cancelar_folio"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning fs-13 py-2"><i class="ti ti-info-circle me-1"></i>La operación no se borra: se genera una cancelación con los movimientos inversos y la original queda marcada como Cancelada. Si ya salieron piezas de una entrada, no se puede cancelar.</div>
                <label class="form-label" for="cancelar_motivo">Motivo <span class="text-danger">*</span></label>
                <textarea class="form-control" id="cancelar_motivo" rows="3" maxlength="1000"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Volver</button>
                <button type="button" class="btn btn-danger" id="btn_confirmar_cancelar" onclick="ConfirmarCancelacion()">Confirmar cancelación</button>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        IniciarMovimientos();
    });
</script>
<?php require_once '../partials/footer.php'; ?>

<!-- ========================
        End Page Content
    ========================= -->

<?php
$content = ob_get_clean();

require_once '../partials/main.php'; ?>
