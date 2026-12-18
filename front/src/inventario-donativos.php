<?php
ob_start();
$user = include(__DIR__ . '/../src/user_session.php');
$puedeRegistrar = !empty(array_intersect(['Main Admin', 'Admon', 'Caja'], $user['roles'] ?? []));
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
                <h4 class="mb-1">Existencias de Donativos</h4>
                <div class="text-end">
                    <ol class="breadcrumb m-0 py-0">
                        <li class="breadcrumb-item"><a href="index.php">Home</a></li>
                        <li class="breadcrumb-item"><a href="javascript:void(0);">Donativos</a></li>
                        <li class="breadcrumb-item active">Existencias</li>
                    </ol>
                </div>
            </div>
            <div class="gap-2 d-flex align-items-center flex-wrap">
                <a href="javascript:void(0);" class="btn btn-icon btn-white" title="Actualizar" onclick="CargarExistencias(1)"><i class="ti ti-refresh"></i></a>
                <?php if ($puedeRegistrar): ?>
                    <a href="salida-donativo.php" class="btn btn-outline-primary"><i class="ti ti-package-export me-1"></i>Nueva salida</a>
                    <a href="entrada-donativo.php" class="btn btn-primary"><i class="ti ti-package-import me-1"></i>Nueva entrada</a>
                <?php endif; ?>
            </div>
        </div>
        <!-- End Page Header -->

        <div id="alert_placeholder" class="mb-3"></div>

        <div class="row" id="tarjetas_existencias"></div>

        <div class="alert alert-danger d-flex align-items-center gap-2 py-2 d-none" id="aviso_caducados" role="alert">
            <i class="ti ti-ban fs-18"></i>
            <div class="fs-13"><strong id="num_lotes_caducados">0 lotes caducados</strong> no se pueden entregar y no cuentan como existencia disponible.</div>
        </div>

        <div class="card mb-0">
            <div class="card-header d-flex align-items-center flex-wrap gap-2 justify-content-between">
                <h6 class="d-inline-flex align-items-center mb-0">Medicamento donado en inventario <span class="badge bg-danger ms-2" id="total_existencias">0</span></h6>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge badge-soft-primary"><i class="ti ti-gift me-1"></i>Origen: DONADO</span>
                    <input type="text" class="form-control form-control-sm w-auto" placeholder="Buscar medicamento" id="buscar_existencia">
                    <select class="form-select form-select-sm w-auto" id="filtro_estado">
                        <option value="">Todas las caducidades</option>
                        <option value="por-caducar">Por caducar</option>
                        <option value="caducado">Con lotes caducados</option>
                    </select>
                </div>
            </div>
            <div class="card-body">
                <?php include_once '../partials/loading-section.php'; ?>
                <div class="table-responsive table-nowrap">
                    <table class="table border mb-0" id="tabla_existencias">
                        <thead class="table-light">
                            <tr>
                                <th style="width:32px"></th>
                                <th>Medicamento</th>
                                <th class="text-end">Disponible</th>
                                <th class="text-center">Lotes</th>
                                <th>Próxima caducidad</th>
                                <th class="text-end">Valor de referencia</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <div class="mt-3" id="paginacion_existencias"></div>
                <p class="fs-12 text-muted mt-3 mb-0"><i class="ti ti-info-circle me-1"></i>La existencia se lleva en piezas por lote. El valor de referencia es una estimación con el costo del catálogo; no es ingreso ni utilidad.</p>
            </div>
        </div>

    </div>
    <!-- End Content -->

</div>

<!-- Kardex por medicamento -->
<div class="modal fade" id="modal_kardex" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="ti ti-list-details me-1"></i>Kardex · <span id="kardex_titulo"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-sm border mb-0 fs-13">
                        <thead class="table-light">
                            <tr><th>Fecha</th><th>Folio</th><th>Movimiento</th><th>Lote</th><th class="text-end">Piezas</th><th class="text-end">Existencia</th><th>Responsable</th></tr>
                        </thead>
                        <tbody id="kardex_cuerpo"></tbody>
                    </table>
                </div>
                <p class="fs-12 text-muted mt-2 mb-0">Los movimientos no se editan ni se borran; una corrección aparece como cancelación.</p>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        IniciarExistencias();
    });
</script>
<?php require_once '../partials/footer.php'; ?>

<!-- ========================
        End Page Content
    ========================= -->

<?php
$content = ob_get_clean();

require_once '../partials/main.php'; ?>
