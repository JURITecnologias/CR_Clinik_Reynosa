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
                <h4 class="mb-1">Reporte Mensual de Donativos</h4>
                <div class="text-end">
                    <ol class="breadcrumb m-0 py-0">
                        <li class="breadcrumb-item"><a href="index.php">Home</a></li>
                        <li class="breadcrumb-item"><a href="inventario-donativos.php">Donativos</a></li>
                        <li class="breadcrumb-item active">Reporte</li>
                    </ol>
                </div>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <select class="form-select w-auto" id="reporte_mes"></select>
                <select class="form-select w-auto" id="reporte_anio"></select>
                <a href="javascript:void(0);" class="btn btn-outline-primary" onclick="ExportarReporteCsv()"><i class="ti ti-file-spreadsheet me-1"></i>Exportar CSV</a>
            </div>
        </div>
        <!-- End Page Header -->

        <div id="alert_placeholder" class="mb-3"></div>
        <?php include_once '../partials/loading-section.php'; ?>

        <div class="row" id="tarjetas_reporte"></div>

        <div class="alert alert-info d-flex align-items-center gap-2 py-2">
            <i class="ti ti-info-circle fs-18"></i>
            <div class="fs-13">Valores de referencia <strong>estimados</strong> con el costo del catálogo. Lo donado se entrega sin cobro: <strong>no forma parte de ingresos, ventas ni utilidad</strong>. Las operaciones canceladas no cuentan.</div>
        </div>

        <div class="row">
            <div class="col-xl-5 d-flex">
                <div class="card flex-fill">
                    <div class="card-header"><h6 class="mb-0">Por donante</h6></div>
                    <div class="card-body">
                        <table class="table border mb-0 fs-13" id="tabla_reporte_donantes">
                            <thead class="table-light"><tr><th>Donante</th><th class="text-center">Entradas</th><th class="text-end">Piezas</th><th class="text-end">Valor ref.</th></tr></thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-xl-7 d-flex">
                <div class="card flex-fill">
                    <div class="card-header"><h6 class="mb-0">Por medicamento</h6></div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table border mb-0 fs-13" id="tabla_reporte_medicamentos">
                                <thead class="table-light"><tr><th>Medicamento</th><th class="text-end">Recibido</th><th class="text-end">Entregado</th><th class="text-end">Valor ref. recibido</th><th class="text-end">Valor ref. entregado</th></tr></thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>
    <!-- End Content -->

</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        IniciarReporteDonativos();
    });
</script>
<?php require_once '../partials/footer.php'; ?>

<!-- ========================
        End Page Content
    ========================= -->

<?php
$content = ob_get_clean();

require_once '../partials/main.php'; ?>
