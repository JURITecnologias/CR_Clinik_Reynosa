// Pantalla de entrada de donativo (entrada-donativo.php)

// Medicamentos encontrados en el catálogo, por nombre (para el datalist de cada renglón)
const entradaCatalogo = new Map();
let entradaDonantes = [];

async function IniciarEntrada() {
    document.getElementById('fecha_recepcion').value = invHoy();
    document.getElementById('responsable').value = invResponsable();
    document.getElementById('donante').addEventListener('change', MostrarInfoDonante);
    await CargarDonantesEntrada();
    AgregarRenglonEntrada();
    invCampoEscaneo(document.getElementById('escanear_entrada'), codigo => EscanearEntrada(codigo));
    document.getElementById('escanear_entrada').focus();
    document.querySelector('#tabla_renglones tbody').addEventListener('click', e => {
        if (!e.target.closest('.r-capturar')) return;
        const tr = e.target.closest('tr');
        const medicamento = entradaCatalogo.get(tr.querySelector('.r-medicamento').value.trim());
        if (!medicamento) return;
        invCapturarPresentacion(medicamento, actualizado => {
            Object.assign(medicamento, actualizado);
            RecalcularEntrada();
        });
    });
}

async function CargarDonantesEntrada(seleccionarId = null) {
    const res = await invFetch('/inventario/donantes?solo_activos=1&per_page=1000');
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    entradaDonantes = res.data.data;
    const select = document.getElementById('donante');
    select.innerHTML = '<option value="">Seleccione…</option>' + entradaDonantes
        .map(d => `<option value="${d.id}">${invEscape(d.nombre)}</option>`).join('');
    if (seleccionarId) select.value = String(seleccionarId);
    MostrarInfoDonante();
}

function MostrarInfoDonante() {
    const id = Number(document.getElementById('donante').value);
    const donante = entradaDonantes.find(d => d.id === id);
    const tipos = { PERSONA: 'Persona', EMPRESA: 'Empresa', INSTITUCION: 'Institución' };
    document.getElementById('donante_info').innerHTML = donante
        ? `<span class="badge badge-soft-info me-1">${tipos[donante.tipo] || donante.tipo}</span>${invEscape(donante.contacto || donante.telefono || '')}`
        : '';
}

async function GuardarNuevoDonante() {
    const datos = {
        tipo: document.getElementById('nuevo_donante_tipo').value,
        nombre: document.getElementById('nuevo_donante_nombre').value.trim(),
        rfc: document.getElementById('nuevo_donante_rfc').value.trim() || null,
        telefono: document.getElementById('nuevo_donante_telefono').value.trim() || null,
        contacto: document.getElementById('nuevo_donante_contacto').value.trim() || null,
    };
    if (!datos.nombre) {
        document.getElementById('nuevo_donante_nombre').classList.add('is-invalid');
        return;
    }
    const res = await invPost('/inventario/donantes', datos);
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    $('#modal_donante').modal('hide');
    ['nuevo_donante_nombre', 'nuevo_donante_rfc', 'nuevo_donante_telefono', 'nuevo_donante_contacto'].forEach(id => {
        document.getElementById(id).value = '';
        document.getElementById(id).classList.remove('is-invalid');
    });
    await CargarDonantesEntrada(res.data.id);
}

const BuscarEnCatalogo = invDebounce(async (texto) => {
    if (texto.length < 3) return;
    const res = await invFetch('/medicamentos/buscar?query=' + encodeURIComponent(texto));
    if (!res.ok || !Array.isArray(res.data)) return;
    res.data.forEach(m => entradaCatalogo.set(m.nombre, m));
    document.getElementById('catalogo_medicamentos').innerHTML = res.data
        .map(m => `<option value="${invEscape(m.nombre)}">`).join('');
});

function AgregarRenglonEntrada() {
    const tr = document.createElement('tr');
    tr.innerHTML = `
        <td>
            <input class="form-control form-control-sm r-medicamento" list="catalogo_medicamentos" placeholder="Escriba 3 letras o escanee">
            <div class="fs-12 mt-1 r-info"></div>
        </td>
        <td class="text-center">
            <div class="form-check form-switch d-inline-block"><input class="form-check-input r-abierto" type="checkbox"></div>
            <div class="fs-12 text-muted r-modo">No · cajas</div>
        </td>
        <td><div class="input-group input-group-sm"><input type="number" min="1" class="form-control r-cantidad"><span class="input-group-text r-unidad">cajas</span></div></td>
        <td><input class="form-control form-control-sm r-lote" maxlength="50" placeholder="Lote"></td>
        <td><input type="date" class="form-control form-control-sm r-caducidad"><div class="mt-1 r-cad-info"></div></td>
        <td class="text-end fw-semibold r-piezas">—</td>
        <td class="text-end text-muted r-valor">—</td>
        <td><button type="button" class="btn btn-icon btn-sm btn-outline-light" title="Quitar"><i class="ti ti-trash"></i></button></td>`;
    document.querySelector('#tabla_renglones tbody').appendChild(tr);

    const medicamento = tr.querySelector('.r-medicamento');
    medicamento.addEventListener('input', () => {
        BuscarEnCatalogo(medicamento.value.trim());
        RecalcularEntrada();
    });
    medicamento.addEventListener('keydown', e => {
        if (e.key === 'Enter' && invPareceCodigo(medicamento.value)) {
            e.preventDefault();
            const codigo = medicamento.value.trim();
            medicamento.value = '';
            EscanearEntrada(codigo, tr);
        }
    });
    tr.querySelectorAll('input').forEach(i => i.addEventListener('change', RecalcularEntrada));
    tr.querySelectorAll('.r-cantidad, .r-caducidad, .r-abierto').forEach(i => i.addEventListener('input', RecalcularEntrada));
    tr.querySelector('button').addEventListener('click', () => {
        tr.remove();
        RecalcularEntrada();
    });
    medicamento.focus();
}

// Código escaneado: coloca el medicamento en el renglón indicado, en el último vacío o en uno nuevo.
// Si el código no está registrado, se asocia a un medicamento del catálogo y se continúa.
async function EscanearEntrada(codigo, tr = null) {
    const medicamento = await invBuscarCodigo(codigo);
    if (medicamento === undefined) return;
    if (medicamento === null) {
        invAsociarCodigo(codigo, m => ColocarMedicamentoEntrada(m, tr));
        return;
    }
    ColocarMedicamentoEntrada(medicamento, tr);
}

function ColocarMedicamentoEntrada(medicamento, tr = null) {
    if (!tr) {
        const filas = [...document.querySelectorAll('#tabla_renglones tbody tr')];
        tr = filas.find(f => !f.querySelector('.r-medicamento').value.trim());
        if (!tr) {
            AgregarRenglonEntrada();
            tr = document.querySelector('#tabla_renglones tbody tr:last-child');
        }
    }
    entradaCatalogo.set(medicamento.nombre, medicamento);
    tr.querySelector('.r-medicamento').value = medicamento.nombre;
    RecalcularEntrada();
    tr.querySelector('.r-cantidad').focus();
}

// Lee y valida un renglón; devuelve { medicamento, piezas, valor, error }
function LeerRenglonEntrada(tr) {
    const nombre = tr.querySelector('.r-medicamento').value.trim();
    const medicamento = entradaCatalogo.get(nombre) || null;
    const abierto = tr.querySelector('.r-abierto').checked;
    const cantidad = parseInt(tr.querySelector('.r-cantidad').value, 10) || 0;
    const lote = tr.querySelector('.r-lote').value.trim();
    const caducidad = tr.querySelector('.r-caducidad').value;
    const ppu = medicamento ? medicamento.piezas_por_unidad : null;

    let error = null;
    if (!nombre) error = '';
    else if (!medicamento) error = 'Elija un medicamento del catálogo.';
    else if (!abierto && !ppu) error = 'Sin piezas por presentación en el catálogo.';
    else if (cantidad < 1) error = 'Indique la cantidad.';
    else if (!lote) error = 'Indique el lote.';
    else if (!caducidad) error = 'Indique la caducidad.';
    else if (caducidad < invHoy()) error = 'Caducado: no se puede ingresar.';

    const piezas = medicamento && (abierto || ppu) ? (abierto ? cantidad : cantidad * ppu) : 0;
    const valor = medicamento && medicamento.costo_referencia && ppu ? Number(medicamento.costo_referencia) * piezas / ppu : null;

    return { medicamento, abierto, cantidad, lote, caducidad, piezas, valor, error };
}

function RecalcularEntrada() {
    let totalPiezas = 0;
    let totalValor = 0;
    document.querySelectorAll('#tabla_renglones tbody tr').forEach(tr => {
        const r = LeerRenglonEntrada(tr);
        tr.querySelector('.r-unidad').textContent = r.abierto ? 'piezas' : 'cajas';
        tr.querySelector('.r-modo').textContent = r.abierto ? 'Sí · piezas' : 'No · cajas';

        const info = tr.querySelector('.r-info');
        if (r.medicamento) {
            const m = r.medicamento;
            const partes = [invEscape(m.presentacion || ''), m.piezas_por_unidad ? '<strong>' + m.piezas_por_unidad + ' pzas</strong> por presentación' : ''].filter(Boolean);
            info.innerHTML = `<span class="text-muted">${partes.join(' · ')}</span>${m.controlado ? ' <span class="badge badge-soft-danger">Controlado</span>' : ''}`;
        } else {
            info.innerHTML = '';
        }
        if (r.error) info.innerHTML += `<div class="text-danger"><i class="ti ti-alert-triangle me-1"></i>${r.error}</div>`;
        // Faltan datos del catálogo: se capturan aquí mismo, sin salir de la entrada
        if (r.medicamento && (!r.medicamento.piezas_por_unidad || r.medicamento.costo_referencia === null || r.medicamento.costo_referencia === undefined)) {
            const falta = !r.medicamento.piezas_por_unidad ? 'Capturar piezas por presentación' : 'Capturar costo de referencia';
            info.innerHTML += `<a href="javascript:void(0);" class="r-capturar fs-12 text-primary"><i class="ti ti-edit me-1"></i>${falta}</a>`;
        }

        const cadInfo = tr.querySelector('.r-cad-info');
        const dias = r.caducidad ? invDiasHasta(r.caducidad) : null;
        cadInfo.innerHTML = dias !== null && dias >= 0 && dias <= 90 ? invBadgeLote('por-caducar', dias) : '';

        invMarcarFila(tr, !!r.error);
        tr.querySelector('.r-piezas').textContent = r.piezas ? invNumero(r.piezas) + ' pzas' : '—';
        tr.querySelector('.r-valor').textContent = r.valor !== null && r.piezas ? invPesos(r.valor) : '—';
        if (!r.error) {
            totalPiezas += r.piezas;
            totalValor += r.valor || 0;
        }
    });
    document.getElementById('total_piezas').textContent = invNumero(totalPiezas) + ' pzas';
    document.getElementById('total_valor').textContent = invPesos(totalValor);
}

async function RegistrarEntrada() {
    const donanteId = Number(document.getElementById('donante').value);
    if (!donanteId) {
        invAlerta('Seleccione el donante.');
        return;
    }

    const filas = [...document.querySelectorAll('#tabla_renglones tbody tr')].map(LeerRenglonEntrada).filter(r => r.medicamento || r.error);
    const conError = filas.find(r => r.error !== null);
    if (!filas.length || conError) {
        RecalcularEntrada();
        invAlerta(conError && conError.error ? 'Revise los renglones marcados: ' + conError.error : 'Agregue al menos un medicamento.');
        return;
    }

    const boton = document.getElementById('btn_registrar_entrada');
    boton.disabled = true;
    const res = await invPost('/inventario/donativos/entradas', {
        donante_id: donanteId,
        documento_referencia: document.getElementById('documento_referencia').value.trim() || null,
        fecha_recepcion: document.getElementById('fecha_recepcion').value || null,
        observaciones: document.getElementById('observaciones').value.trim() || null,
        renglones: filas.map(r => ({
            medicamento_id: r.medicamento.id,
            unidad_captura: r.abierto ? 'PIEZA' : 'UOM',
            cantidad: r.cantidad,
            lote: r.lote,
            fecha_caducidad: r.caducidad,
        })),
    });
    boton.disabled = false;

    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    const piezas = res.data.movimientos.reduce((s, m) => s + m.cantidad_piezas, 0);
    document.getElementById('entrada_ok_folio').textContent = res.data.folio;
    document.getElementById('entrada_ok_resumen').textContent = `${res.data.movimientos.length} medicamentos · ${invNumero(piezas)} piezas agregadas. Registrada por ${invResponsable()}.`;
    $('#modal_entrada_ok').modal('show');
}
