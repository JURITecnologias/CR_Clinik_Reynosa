// Utilidades compartidas por las pantallas de inventario de donativos

const INV_ROLES_REGISTRAR = ['Main Admin', 'Admon', 'Caja'];
const INV_ROLES_CANCELAR = ['Main Admin', 'Admon'];
// Pueden cambiar datos del catálogo ya capturados (Caja solo completa los vacíos)
const INV_ROLES_CATALOGO = ['Main Admin', 'Admon'];
const INV_MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

// Llama a la API y devuelve { ok, status, data } sin lanzar excepción por códigos HTTP
async function invFetch(path, options = {}) {
    try {
        const response = await fetch(apiHost + apiPath + path, { headers: headersRequest, ...options });
        let data = null;
        try {
            data = await response.json();
        } catch (e) {
            data = null;
        }
        return { ok: response.ok, status: response.status, data };
    } catch (error) {
        console.error('Error de red en ' + path, error);
        return { ok: false, status: 0, data: null };
    }
}

function invPost(path, body, method = 'POST') {
    return invFetch(path, { method, body: JSON.stringify(body) });
}

// Mensaje legible para el usuario a partir de una respuesta de error de la API
function invMensajeError(res) {
    if (!res.data) {
        return res.status === 0 ? 'No hay conexión con el servidor.' : 'Error del servidor (' + res.status + ').';
    }
    if (res.status === 409) {
        return res.data.mensaje || res.data.error;
    }
    if (res.data.errors) {
        return Object.values(res.data.errors).flat().map(invEscape).join('<br>');
    }
    if (res.status === 403) {
        return 'No tiene permiso para esta operación.';
    }
    return invEscape(res.data.error || res.data.message || ('Error ' + res.status));
}

function invUsuario() {
    try {
        return JSON.parse(sessionStorage.user || 'null');
    } catch (e) {
        return null;
    }
}

function invTieneRol(roles) {
    const usuario = invUsuario();
    return !!(usuario && Array.isArray(usuario.roles) && usuario.roles.some(r => roles.includes(r)));
}

// "María López (CAJA)": el responsable que registrará el servidor es siempre el usuario de la sesión
function invResponsable() {
    const usuario = invUsuario();
    if (!usuario || !usuario.user) return '—';
    const rol = Array.isArray(usuario.roles) && usuario.roles.length ? ' (' + usuario.roles[0].toUpperCase() + ')' : '';
    return usuario.user.name + rol;
}

function invEscape(valor) {
    return String(valor ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function invPesos(n) {
    if (n === null || n === undefined || n === '') return '—';
    return '$' + Number(n).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function invNumero(n) {
    return Number(n || 0).toLocaleString('es-MX');
}

// '2027-03-31' -> '31 mar 2027'
function invFecha(iso) {
    if (!iso) return '—';
    const [y, m, d] = String(iso).substring(0, 10).split('-');
    return `${d} ${INV_MESES[Number(m) - 1]} ${y}`;
}

// Timestamp del servidor (UTC) en hora local del navegador
function invFechaHora(iso) {
    if (!iso) return '—';
    const fecha = new Date(iso);
    if (isNaN(fecha)) return invEscape(iso);
    return fecha.toLocaleString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

// Fecha de hoy en hora de la clínica, 'YYYY-MM-DD'
function invHoy() {
    return new Date().toLocaleDateString('en-CA', { timeZone: 'America/Mexico_City' });
}

function invDiasHasta(iso) {
    const hoy = new Date(invHoy() + 'T00:00:00');
    const fecha = new Date(String(iso).substring(0, 10) + 'T00:00:00');
    return Math.round((fecha - hoy) / 864e5);
}

function invBadgeLote(estado, dias) {
    if (estado === 'caducado') return '<span class="badge badge-soft-danger"><i class="ti ti-ban me-1"></i>Caducado</span>';
    if (estado === 'por-caducar') return `<span class="badge badge-soft-warning"><i class="ti ti-clock-exclamation me-1"></i>Caduca en ${dias} días</span>`;
    return '<span class="badge badge-soft-success">Vigente</span>';
}

// 34 piezas con 10 por caja -> "3 cajas + 4 pzas"
function invDesglose(piezas, piezasPorUnidad) {
    piezas = Number(piezas || 0);
    if (!piezasPorUnidad || piezasPorUnidad <= 1) return invNumero(piezas) + ' pzas';
    const cajas = Math.floor(piezas / piezasPorUnidad);
    const sueltas = piezas % piezasPorUnidad;
    return cajas + (cajas === 1 ? ' caja' : ' cajas') + (sueltas ? ' + ' + sueltas + ' pzas' : '');
}

// Marca un renglón con error con un fondo rojo suave (table-danger del tema es rojo sólido y oculta el mensaje)
function invMarcarFila(tr, conError) {
    if (conError) tr.style.setProperty('--bs-table-bg', 'rgba(220, 38, 38, .07)');
    else tr.style.removeProperty('--bs-table-bg');
}

function invAlerta(mensaje, tipo = 'danger') {
    if (typeof renderAlertMessage === 'function' && document.getElementById('alert_placeholder')) {
        renderAlertMessage(mensaje, tipo);
    } else {
        alert(String(mensaje).replace(/<br>/g, '\n'));
    }
}

// Ejecuta fn() con un pequeño retraso tras la última llamada (búsquedas mientras se escribe)
function invDebounce(fn, ms = 300) {
    let t;
    return (...args) => {
        clearTimeout(t);
        t = setTimeout(() => fn(...args), ms);
    };
}

// Paginación simple con botones Anterior / Siguiente sobre una respuesta paginada de Laravel
function invPaginacion(contenedorId, respuesta, alCambiar) {
    const contenedor = document.getElementById(contenedorId);
    if (!contenedor) return;
    if (!respuesta || respuesta.last_page <= 1) {
        contenedor.innerHTML = '';
        return;
    }
    contenedor.innerHTML = `
        <div class="d-flex align-items-center justify-content-end gap-2">
            <span class="fs-13 text-muted">Página ${respuesta.current_page} de ${respuesta.last_page} · ${invNumero(respuesta.total)} registros</span>
            <button type="button" class="btn btn-sm btn-outline-light" ${respuesta.current_page <= 1 ? 'disabled' : ''} data-pagina="${respuesta.current_page - 1}">Anterior</button>
            <button type="button" class="btn btn-sm btn-outline-light" ${respuesta.current_page >= respuesta.last_page ? 'disabled' : ''} data-pagina="${respuesta.current_page + 1}">Siguiente</button>
        </div>`;
    contenedor.querySelectorAll('button[data-pagina]').forEach(btn => {
        btn.addEventListener('click', () => alCambiar(Number(btn.dataset.pagina)));
    });
}

// Modal para capturar piezas por presentación y costo de referencia sin salir de la pantalla.
// alGuardar(medicamentoActualizado) se llama tras guardar.
function invCapturarPresentacion(medicamento, alGuardar) {
    let modal = document.getElementById('modal_inv_presentacion');
    if (!modal) {
        modal = document.createElement('div');
        modal.className = 'modal fade';
        modal.id = 'modal_inv_presentacion';
        modal.tabIndex = -1;
        modal.innerHTML = `
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="ti ti-package me-1"></i>Datos de presentación</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="fw-medium mb-3" id="inv_presentacion_nombre"></p>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="inv_presentacion_piezas">Piezas por presentación</label>
                                <input type="number" min="1" class="form-control" id="inv_presentacion_piezas" placeholder="Ej. caja de 10 tabletas = 10">
                                <div class="form-text">Necesario para recibir en cajas completas.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="inv_presentacion_costo">Costo de referencia (por presentación)</label>
                                <div class="input-group"><span class="input-group-text">$</span><input type="number" min="0" step="0.01" class="form-control" id="inv_presentacion_costo" placeholder="0.00"></div>
                                <div class="form-text">Estimación para el valor del donativo; no es ingreso.</div>
                            </div>
                        </div>
                        <p class="fs-12 text-muted mt-3 mb-0" id="inv_presentacion_nota"></p>
                        <div class="text-danger fs-13 mt-2" id="inv_presentacion_error"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancelar</button>
                        <button type="button" class="btn btn-primary" id="inv_presentacion_guardar">Guardar en catálogo</button>
                    </div>
                </div>
            </div>`;
        document.body.appendChild(modal);
    }

    const puedeCambiar = invTieneRol(INV_ROLES_CATALOGO);
    const piezas = document.getElementById('inv_presentacion_piezas');
    const costo = document.getElementById('inv_presentacion_costo');
    const error = document.getElementById('inv_presentacion_error');
    document.getElementById('inv_presentacion_nombre').textContent = medicamento.nombre;
    piezas.value = medicamento.piezas_por_unidad ?? '';
    costo.value = medicamento.costo_referencia ?? '';
    // Caja solo completa lo que falta; lo ya capturado lo cambia administración en el catálogo
    piezas.disabled = !puedeCambiar && !!medicamento.piezas_por_unidad;
    costo.disabled = !puedeCambiar && medicamento.costo_referencia !== null && medicamento.costo_referencia !== undefined;
    document.getElementById('inv_presentacion_nota').textContent = puedeCambiar
        ? 'Se guarda en el catálogo de medicamentos (Administración → Medicamentos).'
        : 'Se guarda en el catálogo. Un dato ya capturado solo lo cambia administración.';
    error.textContent = '';

    const guardar = document.getElementById('inv_presentacion_guardar');
    guardar.onclick = async () => {
        const datos = {};
        if (!piezas.disabled && piezas.value !== '') datos.piezas_por_unidad = parseInt(piezas.value, 10);
        if (!costo.disabled && costo.value !== '') datos.costo_referencia = Number(costo.value);
        if (!Object.keys(datos).length) {
            error.textContent = 'Capture al menos un dato.';
            return;
        }
        guardar.disabled = true;
        const res = await invPost(`/inventario/medicamentos/${medicamento.id}/presentacion`, datos, 'PATCH');
        guardar.disabled = false;
        if (!res.ok) {
            error.innerHTML = invMensajeError(res);
            return;
        }
        bootstrap.Modal.getOrCreateInstance(modal).hide();
        alGuardar(res.data);
    };
    bootstrap.Modal.getOrCreateInstance(modal).show();
}

// ---------- Códigos de barras ----------

// Lo que llega de un lector o se teclea en el campo del medicamento: ¿es un código y no un nombre?
function invPareceCodigo(texto) {
    return /^\d{6,64}$/.test(String(texto).trim());
}

// Busca el medicamento de un código escaneado. Devuelve el medicamento, null si no está registrado
// o undefined si falló la consulta (ya se avisó al usuario).
async function invBuscarCodigo(codigo) {
    const res = await invFetch('/inventario/codigos/' + encodeURIComponent(String(codigo).trim()));
    if (res.ok) return res.data;
    if (res.status === 404) return null;
    invAlerta(invMensajeError(res));
    return undefined;
}

// Conecta un campo de escaneo: el lector escribe el código y envía Enter
function invCampoEscaneo(input, alEscanear) {
    input.addEventListener('keydown', async e => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        const codigo = input.value.trim();
        input.value = '';
        if (codigo) await alEscanear(codigo);
        // No devolver el foco aquí: al escanear se pasa a la cantidad, o el modal de
        // código desconocido enfoca su búsqueda. El campo conserva el foco si nada lo movió.
    });
}

// Código no registrado: se elige el medicamento del catálogo y se asocia. alAsociar(medicamento).
function invAsociarCodigo(codigo, alAsociar) {
    let modal = document.getElementById('modal_inv_codigo');
    if (!modal) {
        modal = document.createElement('div');
        modal.className = 'modal fade';
        modal.id = 'modal_inv_codigo';
        modal.tabIndex = -1;
        modal.innerHTML = `
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="ti ti-barcode me-1"></i>Código no registrado</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2">El código <strong id="inv_codigo_valor"></strong> no está en el catálogo. Elija a qué medicamento pertenece para asociarlo.</p>
                        <input type="text" class="form-control" id="inv_codigo_buscar" placeholder="Buscar medicamento (3 letras)">
                        <div class="list-group mt-2" id="inv_codigo_resultados" style="max-height:260px; overflow:auto"></div>
                        <div class="text-danger fs-13 mt-2" id="inv_codigo_error"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancelar</button>
                    </div>
                </div>
            </div>`;
        document.body.appendChild(modal);
    }

    const buscar = document.getElementById('inv_codigo_buscar');
    const resultados = document.getElementById('inv_codigo_resultados');
    const error = document.getElementById('inv_codigo_error');
    document.getElementById('inv_codigo_valor').textContent = codigo;
    buscar.value = '';
    resultados.innerHTML = '';
    error.textContent = '';

    buscar.oninput = invDebounce(async () => {
        const texto = buscar.value.trim();
        if (texto.length < 3) {
            resultados.innerHTML = '';
            return;
        }
        const res = await invFetch('/medicamentos/buscar?query=' + encodeURIComponent(texto));
        const lista = res.ok && Array.isArray(res.data) ? res.data : [];
        resultados.innerHTML = lista.length
            ? lista.map(m => `<a href="javascript:void(0);" class="list-group-item list-group-item-action fs-13" data-id="${m.id}">${invEscape(m.nombre)}</a>`).join('')
            : '<div class="list-group-item text-muted fs-13">Sin resultados</div>';
        resultados.querySelectorAll('a[data-id]').forEach(a => a.addEventListener('click', async () => {
            const medicamento = lista.find(m => m.id === Number(a.dataset.id));
            const res = await invPost(`/inventario/medicamentos/${medicamento.id}/codigos`, { codigo });
            if (!res.ok) {
                error.innerHTML = invMensajeError(res);
                return;
            }
            bootstrap.Modal.getOrCreateInstance(modal).hide();
            alAsociar(medicamento);
        }));
    });

    bootstrap.Modal.getOrCreateInstance(modal).show();
    setTimeout(() => buscar.focus(), 400);
}
