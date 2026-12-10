// Utilidades compartidas por las pantallas de inventario de donativos

const INV_ROLES_REGISTRAR = ['Main Admin', 'Admon', 'Caja'];
const INV_ROLES_CANCELAR = ['Main Admin', 'Admon'];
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
