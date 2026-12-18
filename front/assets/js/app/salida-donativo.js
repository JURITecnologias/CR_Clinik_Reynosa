// Pantalla de salida de donativo (salida-donativo.php)

let salidaPaciente = null;
let salidaRecetas = [];
// Medicamentos con existencia donada encontrados al buscar, por nombre
const salidaStock = new Map();
// Existencia por lote de cada medicamento ya consultado, por id
const salidaLotes = new Map();

function IniciarSalida() {
    document.getElementById('responsable').textContent = invResponsable();
    document.querySelectorAll('input[name="tipo_salida"]').forEach(r => r.addEventListener('change', CambiarTipoSalida));
    document.getElementById('buscar_paciente').addEventListener('keydown', e => {
        if (e.key === 'Enter') BuscarPacienteSalida();
    });
    document.getElementById('receta').addEventListener('change', RenderRenglonesReceta);
    invCampoEscaneo(document.getElementById('escanear_salida'), codigo => EscanearSalida(codigo));
    CambiarTipoSalida();
}

function EsConReceta() {
    return document.getElementById('con_receta').checked;
}

function CambiarTipoSalida() {
    const con = EsConReceta();
    document.getElementById('panel_receta').classList.toggle('d-none', !con);
    document.getElementById('panel_sin_receta').classList.toggle('d-none', con);
    document.getElementById('btn_agregar_salida').classList.toggle('d-none', con);
    const thead = document.querySelector('#tabla_salida thead');
    const tbody = document.querySelector('#tabla_salida tbody');
    if (con) {
        thead.innerHTML = '<tr><th style="width:40px">Entregar</th><th>Recetado</th><th style="min-width:260px">Se entrega del inventario</th><th class="text-end">Disponible</th><th style="min-width:230px">Lote</th><th style="width:110px">Piezas</th></tr>';
        RenderRenglonesReceta();
    } else {
        thead.innerHTML = '<tr><th style="min-width:300px">Medicamento</th><th class="text-end">Disponible</th><th style="min-width:230px">Lote</th><th style="width:110px">Piezas</th><th></th></tr>';
        tbody.innerHTML = '';
        AgregarRenglonSinReceta();
    }
}

// ---------- Paciente ----------

async function BuscarPacienteSalida() {
    const texto = document.getElementById('buscar_paciente').value.trim();
    const lista = document.getElementById('resultados_paciente');
    if (texto.length < 2) return;
    const res = await invFetch('/pacientes/buscar?per_page=10&nombre=' + encodeURIComponent(texto));
    const pacientes = res.ok && res.data && res.data.data ? res.data.data : [];
    lista.innerHTML = pacientes.length
        ? pacientes.map(p => `<a href="javascript:void(0);" class="list-group-item list-group-item-action" data-id="${p.id}">${invEscape(p.nombre + ' ' + p.apellido)}<span class="fs-12 text-muted ms-2">#${p.id}${p.fecha_nacimiento ? ' · ' + invFecha(p.fecha_nacimiento) : ''}</span></a>`).join('')
        : '<div class="list-group-item text-muted fs-13">Sin resultados</div>';
    lista.classList.remove('d-none');
    lista.querySelectorAll('a[data-id]').forEach(a => a.addEventListener('click', () => {
        const paciente = pacientes.find(p => p.id === Number(a.dataset.id));
        SeleccionarPaciente(paciente);
    }));
}

async function SeleccionarPaciente(paciente) {
    salidaPaciente = paciente;
    document.getElementById('resultados_paciente').classList.add('d-none');
    document.getElementById('buscar_paciente').value = paciente.nombre + ' ' + paciente.apellido;
    document.getElementById('paciente_seleccionado').innerHTML = `<i class="ti ti-user-check text-success me-1"></i>Expediente #${paciente.id}`;

    const select = document.getElementById('receta');
    select.disabled = true;
    select.innerHTML = '<option value="">Cargando recetas…</option>';
    const res = await invFetch('/inventario/recetas?paciente_id=' + paciente.id);
    salidaRecetas = res.ok ? res.data : [];
    select.innerHTML = salidaRecetas.length
        ? '<option value="">Seleccione la receta…</option>' + salidaRecetas.map(r => `<option value="${r.id}">${invEscape(r.folio_receta)} · ${invFechaHora(r.fecha_emision)} · ${invEscape(r.nombre_doctor || '')}</option>`).join('')
        : '<option value="">El paciente no tiene recetas</option>';
    select.disabled = !salidaRecetas.length;
    if (salidaRecetas.length === 1) select.value = String(salidaRecetas[0].id);
    RenderRenglonesReceta();
}

// ---------- Existencias ----------

const BuscarStock = invDebounce(async (texto) => {
    if (texto.length < 3) return;
    const res = await invFetch('/inventario/existencias?per_page=20&buscar=' + encodeURIComponent(texto));
    if (!res.ok) return;
    res.data.data.forEach(f => salidaStock.set(f.medicamento.nombre, f.medicamento));
    document.getElementById('stock_medicamentos').innerHTML = res.data.data
        .map(f => `<option value="${invEscape(f.medicamento.nombre)}">${invNumero(f.disponible_piezas)} pzas</option>`).join('');
});

async function ObtenerLotes(medicamentoId) {
    if (!salidaLotes.has(medicamentoId)) {
        const res = await invFetch('/inventario/existencias/' + medicamentoId);
        if (!res.ok) return null;
        const donado = res.data.existencias.find(e => e.origen === 'DONADO');
        salidaLotes.set(medicamentoId, {
            medicamento: res.data.medicamento,
            lotes: donado.lotes.filter(l => l.estado !== 'caducado'),
            disponible: donado.disponible_piezas,
        });
    }
    return salidaLotes.get(medicamentoId);
}

// Llena el selector de lote del renglón para el medicamento elegido
async function PrepararRenglon(tr, medicamentoId) {
    const select = tr.querySelector('.r-lote');
    tr.dataset.medicamentoId = medicamentoId || '';
    if (!medicamentoId) {
        select.innerHTML = '';
        tr.querySelector('.r-disponible').textContent = '—';
        RecalcularSalida();
        return;
    }
    const datos = await ObtenerLotes(medicamentoId);
    if (!datos) return;
    select.innerHTML = '<option value="">Automático</option>' + datos.lotes
        .map(l => `<option value="${l.existencia_id}">${invEscape(l.lote)} · ${invFecha(l.fecha_caducidad)} · ${l.cantidad_piezas} pzas</option>`).join('');
    tr.querySelector('.r-disponible').innerHTML = `<span class="fw-semibold">${invNumero(datos.disponible)} pzas</span>`;
    RecalcularSalida();
}

// Reparte las piezas entre lotes vigentes (FEFO) o toma el lote elegido; igual que el servidor
function AsignarLotes(datos, piezas, existenciaId) {
    const lotes = existenciaId ? datos.lotes.filter(l => l.existencia_id === existenciaId) : datos.lotes;
    let resto = piezas;
    const partes = [];
    lotes.forEach(l => {
        if (resto <= 0) return;
        const toma = Math.min(resto, l.cantidad_piezas);
        if (toma > 0) {
            partes.push({ lote: l.lote, caducidad: l.fecha_caducidad, piezas: toma });
            resto -= toma;
        }
    });
    return { partes, faltan: resto };
}

// ---------- Renglones ----------

function RenderRenglonesReceta() {
    if (!EsConReceta()) return;
    const tbody = document.querySelector('#tabla_salida tbody');
    const receta = salidaRecetas.find(r => r.id === Number(document.getElementById('receta').value));
    if (!receta) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-muted text-center py-4">Seleccione al paciente y la receta.</td></tr>';
        RecalcularSalida();
        return;
    }
    tbody.innerHTML = '';
    receta.medicamentos.forEach(item => {
        const tr = document.createElement('tr');
        tr.dataset.recetaItemId = item.id;
        const entregado = item.entregado_piezas
            ? `<br><span class="badge badge-soft-warning mt-1">Ya entregado: ${item.entregado_piezas} pzas</span>`
            : '';
        const aviso = item.en_catalogo
            ? '<span class="badge badge-soft-success mt-1">Del catálogo</span>'
            : '<span class="badge badge-soft-warning mt-1"><i class="ti ti-alert-triangle me-1"></i>Recetado fuera de catálogo · elija equivalente</span>';
        tr.innerHTML = `
            <td class="text-center"><input class="form-check-input r-entregar" type="checkbox" ${item.entregado_piezas ? '' : 'checked'}></td>
            <td><div class="fw-medium">${invEscape(item.nombre)}</div><span class="fs-12 text-muted">${invEscape([item.dosis, item.frecuencia && 'cada ' + item.frecuencia, item.duracion && 'por ' + item.duracion].filter(Boolean).join(' '))}</span>${entregado}</td>
            <td>
                <input class="form-control form-control-sm r-medicamento" list="stock_medicamentos" placeholder="Medicamento con existencia" value="${item.en_catalogo ? invEscape(item.medicamento.nombre) : ''}">
                ${aviso}
                <div class="fs-12 r-equivalente"></div>
            </td>
            <td class="text-end r-disponible">—</td>
            <td><select class="form-select form-select-sm r-lote"></select><div class="fs-12 mt-1 r-asignacion"></div></td>
            <td><input type="number" min="1" class="form-control form-control-sm r-cantidad"><div class="fs-12 mt-1 r-aviso"></div></td>`;
        tbody.appendChild(tr);
        EnlazarRenglon(tr);
        if (item.en_catalogo) {
            salidaStock.set(item.medicamento.nombre, item.medicamento);
            PrepararRenglon(tr, item.medicamento.id);
        }
    });
    RecalcularSalida();
}

function AgregarRenglonSinReceta() {
    const tr = document.createElement('tr');
    tr.innerHTML = `
        <td><input class="form-control form-control-sm r-medicamento" list="stock_medicamentos" placeholder="Escriba 3 letras o escanee"><div class="fs-12 mt-1 r-info"></div></td>
        <td class="text-end r-disponible">—</td>
        <td><select class="form-select form-select-sm r-lote"></select><div class="fs-12 mt-1 r-asignacion"></div></td>
        <td><input type="number" min="1" class="form-control form-control-sm r-cantidad"><div class="fs-12 mt-1 r-aviso"></div></td>
        <td><button type="button" class="btn btn-icon btn-sm btn-outline-light" title="Quitar"><i class="ti ti-trash"></i></button></td>`;
    document.querySelector('#tabla_salida tbody').appendChild(tr);
    EnlazarRenglon(tr);
    tr.querySelector('button').addEventListener('click', () => {
        tr.remove();
        RecalcularSalida();
    });
}

function EnlazarRenglon(tr) {
    const entrada = tr.querySelector('.r-medicamento');
    entrada.addEventListener('keydown', e => {
        if (e.key === 'Enter' && invPareceCodigo(entrada.value)) {
            e.preventDefault();
            const codigo = entrada.value.trim();
            entrada.value = '';
            EscanearSalida(codigo, tr);
        }
    });
    entrada.addEventListener('input', () => {
        BuscarStock(entrada.value.trim());
        const m = salidaStock.get(entrada.value.trim());
        if ((m ? String(m.id) : '') !== (tr.dataset.medicamentoId || '')) PrepararRenglon(tr, m ? m.id : null);
    });
    entrada.addEventListener('change', () => {
        const m = salidaStock.get(entrada.value.trim());
        if ((m ? String(m.id) : '') !== (tr.dataset.medicamentoId || '')) PrepararRenglon(tr, m ? m.id : null);
    });
    tr.querySelectorAll('.r-lote, .r-cantidad, .r-entregar').forEach(el => {
        el.addEventListener('input', RecalcularSalida);
        el.addEventListener('change', RecalcularSalida);
    });
}

// Código escaneado. Con receta: se ubica el renglón recetado de ese medicamento (o se usa como
// equivalente de un renglón escrito a mano); si no está en la receta se avisa. Sin receta: se agrega.
async function EscanearSalida(codigo, trDestino = null) {
    const medicamento = await invBuscarCodigo(codigo);
    if (medicamento === undefined) return;
    if (medicamento === null) {
        invAlerta(`El código ${invEscape(codigo)} no está registrado. Asócielo en Medicamentos o al recibir el donativo.`, 'warning');
        return;
    }
    salidaStock.set(medicamento.nombre, medicamento);
    const filas = [...document.querySelectorAll('#tabla_salida tbody tr')].filter(f => f.querySelector('.r-medicamento'));

    if (EsConReceta()) {
        if (!filas.length) {
            invAlerta('Seleccione primero al paciente y la receta.', 'warning');
            return;
        }
        let tr = filas.find(f => f.dataset.medicamentoId === String(medicamento.id));
        if (!tr) {
            // Renglón recetado fuera de catálogo que aún no tiene equivalente
            tr = trDestino || filas.find(f => !f.querySelector('.r-medicamento').value.trim());
            if (!tr) {
                invAlerta(`${invEscape(medicamento.nombre)} no está en la receta.`, 'warning');
                return;
            }
            // Escaneado en la barra general: confirmar antes de entregarlo como equivalente
            const recetado = tr.querySelector('td:nth-child(2) .fw-medium').textContent;
            if (!trDestino && !confirm(`${medicamento.nombre} no está recetado como tal. ¿Entregarlo como equivalente de "${recetado}"?`)) return;
            tr.querySelector('.r-medicamento').value = medicamento.nombre;
            await PrepararRenglon(tr, medicamento.id);
        }
        tr.querySelector('.r-entregar').checked = true;
        RecalcularSalida();
        tr.querySelector('.r-cantidad').focus();
        return;
    }

    let tr = filas.find(f => f.dataset.medicamentoId === String(medicamento.id));
    if (!tr) {
        tr = trDestino || filas.find(f => !f.querySelector('.r-medicamento').value.trim());
        if (!tr) {
            AgregarRenglonSinReceta();
            tr = document.querySelector('#tabla_salida tbody tr:last-child');
        }
        tr.querySelector('.r-medicamento').value = medicamento.nombre;
        await PrepararRenglon(tr, medicamento.id);
    }
    tr.querySelector('.r-cantidad').focus();
}

// Lee un renglón; devuelve null si no se entrega
function LeerRenglonSalida(tr) {
    const conReceta = EsConReceta();
    if (conReceta && !tr.querySelector('.r-entregar').checked) return null;
    const medicamentoId = Number(tr.dataset.medicamentoId) || null;
    const nombre = tr.querySelector('.r-medicamento').value.trim();
    if (!conReceta && !nombre) return null;

    const datos = medicamentoId ? salidaLotes.get(medicamentoId) : null;
    const piezas = parseInt(tr.querySelector('.r-cantidad').value, 10) || 0;
    const existenciaId = Number(tr.querySelector('.r-lote').value) || null;
    let error = null;
    let asignacion = null;

    if (!medicamentoId || !datos) error = 'Elija un medicamento con existencia.';
    else if (!conReceta && datos.medicamento.controlado) error = 'Controlado: solo con receta.';
    else if (piezas < 1) error = 'Indique las piezas.';
    else {
        asignacion = AsignarLotes(datos, piezas, existenciaId);
        if (asignacion.faltan > 0) error = `Existencia insuficiente: disponible ${piezas - asignacion.faltan} pzas.`;
    }

    return { tr, medicamentoId, datos, piezas, existenciaId, asignacion, error, recetaItemId: tr.dataset.recetaItemId || null };
}

function RecalcularSalida() {
    let totalPiezas = 0;
    let totalValor = 0;
    const bloqueos = [];
    document.querySelectorAll('#tabla_salida tbody tr').forEach(tr => {
        if (!tr.querySelector('.r-medicamento')) return;
        const r = LeerRenglonSalida(tr);
        tr.style.opacity = r === null && EsConReceta() ? 0.5 : 1;
        invMarcarFila(tr, !!(r && r.error));
        const aviso = tr.querySelector('.r-aviso');
        const asignacion = tr.querySelector('.r-asignacion');
        aviso.innerHTML = '';
        asignacion.innerHTML = '';
        const info = tr.querySelector('.r-info');
        if (info) {
            const m = r && r.datos ? r.datos.medicamento : null;
            info.innerHTML = m ? `<span class="text-muted">${invEscape(m.presentacion || '')}</span>${m.controlado ? ' <span class="badge badge-soft-danger">Controlado</span>' : ''}` : '';
        }
        const equivalente = tr.querySelector('.r-equivalente');
        if (equivalente) {
            const esEquivalente = r && r.medicamentoId && String(r.medicamentoId) !== String(r.recetaItemId);
            equivalente.innerHTML = esEquivalente ? '<span class="text-warning"><i class="ti ti-switch-horizontal me-1"></i>Se registra como equivalente</span>' : '';
        }
        if (!r) return;
        if (r.error) {
            asignacion.innerHTML = `<span class="text-danger"><i class="ti ti-alert-circle me-1"></i>${r.error}</span>`;
            bloqueos.push(r.error);
            return;
        }
        asignacion.innerHTML = r.asignacion.partes.map(p => `<i class="ti ti-arrow-right me-1"></i>${invEscape(p.lote)} (cad. ${invFecha(p.caducidad)}) · ${p.piezas} pzas`).join('<br>');
        totalPiezas += r.piezas;
        const m = r.datos.medicamento;
        if (m.costo_referencia && m.piezas_por_unidad) totalValor += Number(m.costo_referencia) * r.piezas / m.piezas_por_unidad;
    });
    document.getElementById('total_piezas').textContent = invNumero(totalPiezas) + ' pzas';
    document.getElementById('total_valor').textContent = invPesos(totalValor);
    document.getElementById('bloqueos_salida').innerHTML = bloqueos.length ? '<i class="ti ti-ban me-1"></i>Revise: ' + [...new Set(bloqueos)].join(' · ') : '';
}

async function RegistrarSalida() {
    const conReceta = EsConReceta();
    const recetaId = Number(document.getElementById('receta').value) || null;
    if (!salidaPaciente) {
        invAlerta('Seleccione al paciente o beneficiario.');
        return;
    }
    if (conReceta && !recetaId) {
        invAlerta('Seleccione la receta.');
        return;
    }

    const renglones = [...document.querySelectorAll('#tabla_salida tbody tr')]
        .filter(tr => tr.querySelector('.r-medicamento'))
        .map(LeerRenglonSalida)
        .filter(r => r !== null);
    const conError = renglones.find(r => r.error);
    if (!renglones.length || conError) {
        RecalcularSalida();
        invAlerta(conError ? 'Revise los renglones marcados: ' + conError.error : 'Agregue al menos un medicamento.');
        return;
    }

    const cuerpo = {
        observaciones: document.getElementById('observaciones').value.trim() || null,
        renglones: renglones.map(r => ({
            medicamento_id: r.medicamentoId,
            cantidad: r.piezas,
            existencia_id: r.existenciaId,
            receta_item_id: conReceta ? r.recetaItemId : null,
        })),
    };
    if (conReceta) cuerpo.receta_medica_id = recetaId;
    else cuerpo.paciente_id = salidaPaciente.id;

    const boton = document.getElementById('btn_registrar_salida');
    boton.disabled = true;
    const res = await invPost('/inventario/donativos/salidas', cuerpo);
    boton.disabled = false;

    if (!res.ok) {
        // La existencia pudo cambiar mientras se capturaba: se vuelve a consultar
        salidaLotes.clear();
        document.querySelectorAll('#tabla_salida tbody tr').forEach(tr => {
            if (tr.dataset.medicamentoId) PrepararRenglon(tr, Number(tr.dataset.medicamentoId));
        });
        invAlerta(invMensajeError(res));
        return;
    }
    const piezas = res.data.movimientos.reduce((s, m) => s - m.cantidad_piezas, 0);
    document.getElementById('salida_ok_folio').textContent = res.data.folio;
    document.getElementById('salida_ok_resumen').textContent = `${invNumero(piezas)} piezas entregadas a ${salidaPaciente.nombre} ${salidaPaciente.apellido}. Registrada por ${invResponsable()}.`;
    $('#modal_salida_ok').modal('show');
}
