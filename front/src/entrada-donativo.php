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
                <h4 class="mb-1">Entrada de Donativo</h4>
                <div class="text-end">
                    <ol class="breadcrumb m-0 py-0">
                        <li class="breadcrumb-item"><a href="index.php">Home</a></li>
                        <li class="breadcrumb-item"><a href="inventario-donativos.php">Donativos</a></li>
                        <li class="breadcrumb-item active">Entrada</li>
                    </ol>
                </div>
            </div>
            <span class="badge badge-soft-primary"><i class="ti ti-gift me-1"></i>Origen: DONADO</span>
        </div>
        <!-- End Page Header -->

        <div id="alert_placeholder" class="mb-3"></div>

        <!-- 1. Datos del donativo -->
        <div class="card">
            <div class="card-header"><h6 class="mb-0">1 · Datos del donativo</h6></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-lg-5">
                        <label class="form-label" for="donante">Donante <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <select class="form-select" id="donante"><option value="">Seleccione…</option></select>
                            <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#modal_donante"><i class="ti ti-plus me-1"></i>Nuevo</button>
                        </div>
                        <div class="fs-12 text-muted mt-1" id="donante_info"></div>
                    </div>
                    <div class="col-lg-3">
                        <label class="form-label" for="documento_referencia">Documento / folio de recepción</label>
                        <input type="text" class="form-control" id="documento_referencia" maxlength="100" placeholder="Opcional">
                    </div>
                    <div class="col-lg-2">
                        <label class="form-label" for="fecha_recepcion">Fecha de recepción</label>
                        <input type="date" class="form-control" id="fecha_recepcion">
                    </div>
                    <div class="col-lg-2">
                        <label class="form-label">Recibido por</label>
                        <input type="text" class="form-control bg-light" id="responsable" readonly>
                        <div class="fs-12 text-muted mt-1"><i class="ti ti-lock me-1"></i>Usuario de la sesión</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="observaciones">Observaciones</label>
                        <input type="text" class="form-control" id="observaciones" maxlength="1000" placeholder="Opcional">
                    </div>
                </div>
            </div>
        </div>

        <!-- 2. Medicamentos recibidos -->
        <div class="card">
            <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                <h6 class="mb-0">2 · Medicamentos recibidos</h6>
                <div class="input-group" style="max-width:380px">
                    <span class="input-group-text"><i class="ti ti-barcode"></i></span>
                    <input type="text" class="form-control" id="escanear_entrada" placeholder="Escanee el código de barras" autocomplete="off">
                </div>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table border align-middle mb-2" id="tabla_renglones">
                        <thead class="table-light">
                            <tr>
                                <th style="min-width:220px">Medicamento <span class="text-danger">*</span></th>
                                <th class="text-center">¿Viene abierto?</th>
                                <th style="min-width:150px">Cantidad <span class="text-danger">*</span></th>
                                <th style="min-width:120px">Lote <span class="text-danger">*</span></th>
                                <th style="min-width:140px">Caducidad <span class="text-danger">*</span></th>
                                <th class="text-end">Piezas</th>
                                <th class="text-end">Valor estimado</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <datalist id="catalogo_medicamentos"></datalist>
                <button type="button" class="btn btn-outline-primary btn-sm" onclick="AgregarRenglonEntrada()"><i class="ti ti-plus me-1"></i>Agregar otro medicamento</button>

                <div class="row mt-4 g-3">
                    <div class="col-lg-7">
                        <p class="fs-12 text-muted mb-1"><i class="ti ti-info-circle me-1"></i><strong>¿Viene abierto?</strong> No: se captura en presentaciones completas y se convierte a piezas. Sí: se captura en piezas.</p>
                        <p class="fs-12 text-muted mb-0"><i class="ti ti-calculator me-1"></i>El valor estimado usa el costo de referencia del catálogo; no se captura y no es ingreso. Un lote caducado no se puede ingresar.</p>
                    </div>
                    <div class="col-lg-5">
                        <div class="border rounded p-3">
                            <div class="d-flex justify-content-between mb-2"><span>Total de piezas</span><strong id="total_piezas">0</strong></div>
                            <div class="d-flex justify-content-between"><span>Valor de referencia estimado</span><strong id="total_valor">$0.00</strong></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card-footer d-flex justify-content-end gap-2">
                <a href="inventario-donativos.php" class="btn btn-outline-light">Cancelar</a>
                <button type="button" class="btn btn-primary" id="btn_registrar_entrada" onclick="RegistrarEntrada()"><i class="ti ti-device-floppy me-1"></i>Registrar entrada</button>
            </div>
        </div>

    </div>
    <!-- End Content -->

</div>

<!-- Nuevo donante -->
<div class="modal fade" id="modal_donante" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="ti ti-heart-handshake me-1"></i>Nuevo donante</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label">Tipo de donante <span class="text-danger">*</span></label>
                <select class="form-select mb-3" id="nuevo_donante_tipo">
                    <option value="PERSONA">Persona</option>
                    <option value="EMPRESA">Empresa</option>
                    <option value="INSTITUCION">Institución</option>
                </select>
                <div class="mb-3"><label class="form-label" for="nuevo_donante_nombre">Nombre o razón social <span class="text-danger">*</span></label><input type="text" class="form-control" id="nuevo_donante_nombre" maxlength="255"></div>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="nuevo_donante_rfc">RFC / identificación</label><input type="text" class="form-control" id="nuevo_donante_rfc" maxlength="20"></div>
                    <div class="col-md-6"><label class="form-label" for="nuevo_donante_telefono">Teléfono</label><input type="text" class="form-control" id="nuevo_donante_telefono" maxlength="30"></div>
                    <div class="col-12"><label class="form-label" for="nuevo_donante_contacto">Contacto / correo</label><input type="text" class="form-control" id="nuevo_donante_contacto" maxlength="255"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary" onclick="GuardarNuevoDonante()">Guardar donante</button>
            </div>
        </div>
    </div>
</div>

<!-- Confirmación -->
<div class="modal fade" id="modal_entrada_ok" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-body text-center p-4">
                <span class="avatar avatar-lg rounded-circle bg-success mb-3"><i class="ti ti-check fs-24"></i></span>
                <h5 class="mb-1">Entrada <span id="entrada_ok_folio"></span> registrada</h5>
                <p class="text-muted mb-3 fs-13" id="entrada_ok_resumen"></p>
                <div class="d-flex justify-content-center gap-2">
                    <a href="entrada-donativo.php" class="btn btn-outline-light btn-sm">Registrar otra</a>
                    <a href="inventario-donativos.php" class="btn btn-primary btn-sm">Ver existencias</a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        IniciarEntrada();
    });
</script>
<?php require_once '../partials/footer.php'; ?>

<!-- ========================
        End Page Content
    ========================= -->

<?php
$content = ob_get_clean();

require_once '../partials/main.php'; ?>
