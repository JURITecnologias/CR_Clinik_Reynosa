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
                <h4 class="mb-1">Donantes</h4>
                <div class="text-end">
                    <ol class="breadcrumb m-0 py-0">
                        <li class="breadcrumb-item"><a href="index.php">Home</a></li>
                        <li class="breadcrumb-item"><a href="inventario-donativos.php">Donativos</a></li>
                        <li class="breadcrumb-item active">Donantes</li>
                    </ol>
                </div>
            </div>
            <?php if ($puedeRegistrar): ?>
                <a href="javascript:void(0);" class="btn btn-primary" onclick="AbrirDonante()"><i class="ti ti-square-rounded-plus me-1"></i>Nuevo donante</a>
            <?php endif; ?>
        </div>
        <!-- End Page Header -->

        <div id="alert_placeholder" class="mb-3"></div>

        <div class="card mb-0">
            <div class="card-header d-flex align-items-center flex-wrap gap-2 justify-content-between">
                <h6 class="d-inline-flex align-items-center mb-0">Donantes registrados <span class="badge bg-danger ms-2" id="total_donantes">0</span></h6>
                <div class="d-flex gap-2">
                    <input type="text" class="form-control form-control-sm" id="buscar_donante" placeholder="Buscar por nombre o RFC">
                    <select class="form-select form-select-sm w-auto" id="filtro_tipo_donante">
                        <option value="">Todos los tipos</option>
                        <option value="PERSONA">Persona</option>
                        <option value="EMPRESA">Empresa</option>
                        <option value="INSTITUCION">Institución</option>
                    </select>
                </div>
            </div>
            <div class="card-body">
                <?php include_once '../partials/loading-section.php'; ?>
                <div class="table-responsive table-nowrap">
                    <table class="table border mb-0" id="tabla_donantes">
                        <thead class="table-light">
                            <tr><th>Donante</th><th>Tipo</th><th>Contacto</th><th class="text-center">Entradas</th><th>Última entrada</th><th class="text-end">Valor de referencia donado</th><th></th></tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <div class="mt-3" id="paginacion_donantes"></div>
            </div>
        </div>

    </div>
    <!-- End Content -->

</div>

<!-- Alta / edición -->
<div class="modal fade" id="modal_donante" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="ti ti-heart-handshake me-1"></i><span id="donante_titulo">Nuevo donante</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="donante_id">
                <label class="form-label" for="donante_tipo">Tipo de donante <span class="text-danger">*</span></label>
                <select class="form-select mb-3" id="donante_tipo">
                    <option value="PERSONA">Persona</option>
                    <option value="EMPRESA">Empresa</option>
                    <option value="INSTITUCION">Institución</option>
                </select>
                <div class="mb-3"><label class="form-label" for="donante_nombre">Nombre o razón social <span class="text-danger">*</span></label><input type="text" class="form-control" id="donante_nombre" maxlength="255"></div>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="donante_rfc">RFC / identificación</label><input type="text" class="form-control" id="donante_rfc" maxlength="20"></div>
                    <div class="col-md-6"><label class="form-label" for="donante_telefono">Teléfono</label><input type="text" class="form-control" id="donante_telefono" maxlength="30"></div>
                    <div class="col-12"><label class="form-label" for="donante_contacto">Contacto / correo</label><input type="text" class="form-control" id="donante_contacto" maxlength="255"></div>
                    <div class="col-12"><label class="form-label" for="donante_notas">Notas</label><textarea class="form-control" id="donante_notas" rows="2" maxlength="2000"></textarea></div>
                    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="donante_activo" checked><label class="form-check-label" for="donante_activo">Activo (aparece al registrar entradas)</label></div></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary" onclick="GuardarDonante()">Guardar</button>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        IniciarDonantes();
    });
</script>
<?php require_once '../partials/footer.php'; ?>

<!-- ========================
        End Page Content
    ========================= -->

<?php
$content = ob_get_clean();

require_once '../partials/main.php'; ?>
