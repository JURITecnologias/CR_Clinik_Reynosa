// Pantalla de movimientos de donativos (movimientos-donativos.php)

const MOV_TIPOS = {
    ENTRADA_DONATIVO: ['success', 'Entrada'],
    SALIDA_DONATIVO: ['info', 'Salida'],
    CANCELACION: ['secondary', 'Cancelación'],
};
let operacionACancelar = null;

function IniciarMovimientos() {
    document.getElementById('filtro_folio').addEventListener('input', invDebounce(() => CargarOperaciones(1)));
    ['filtro_tipo', 'filtro_estatus', 'filtro_desde', 'filtro_hasta'].forEach(id => {
        document.getElementById(id).addEventListener('change', () => CargarOperaciones(1));
    });
    document.getElementById('btn_abrir_cancelar').addEventListener('click', () => {
        $('#modal_detalle').modal('hide');
        document.getElementById('cancelar_folio').textContent = operacionACancelar.folio;
        document.getElementById('cancelar_motivo').value = '';
        $('#modal_cancelar').modal('show');
    });
    CargarOperaciones(1);
}

function PuedeCancelar(op) {
    return invTieneRol(INV_ROLES_CANCELAR) && op.estatus === 'APLICADA' && op.tipo_operacion !== 'CANCELACION';
}

function Contraparte(op) {
    if (op.donante) return `<h6 class="mb-0 fs-14 fw-medium">${invEscape(op.donante.nombre)}</h6><span class="fs-12 text-muted">Donante${op.documento_referencia ? ' · ' + invEscape(op.documento_referencia) : ''}</span>`;
    if (op.paciente) return `<h6 class="mb-0 fs-14 fw-medium">${invEscape(op.paciente.nombre + ' ' + op.paciente.apellido)}</h6><span class="fs-12 text-muted">${op.receta_medica_id ? 'Con receta' : 'Sin receta'}</span>`;
    if (op.operacion_cancelada) return `<span class="fs-13">Cancela ${invEscape(op.operacion_cancelada.folio)}</span>`;
    return '—';
}

async function CargarOperaciones(pagina) {
    showLoading();
    const params = new URLSearchParams({ per_page: 50, page: pagina, origen: 'DONADO' });
    const filtros = { folio: 'filtro_folio', tipo: 'filtro_tipo', estatus: 'filtro_estatus', desde: 'filtro_desde', hasta: 'filtro_hasta' };
    Object.entries(filtros).forEach(([clave, id]) => {
        const valor = document.getElementById(id).value.trim();
        if (valor) params.set(clave, valor);
    });

    const res = await invFetch('/inventario/operaciones?' + params.toString());
    hideLoading();
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }

    const cuerpo = document.querySelector('#tabla_operaciones tbody');
    cuerpo.innerHTML = res.data.data.map(op => {
        const [color, tipo] = MOV_TIPOS[op.tipo_operacion] || ['secondary', op.tipo_operacion];
        const piezas = Number(op.piezas_total || 0);
        return `
            <tr>
                <td><a href="javascript:void(0);" class="fw-medium" onclick="VerOperacion(${op.id})">${invEscape(op.folio)}</a></td>
                <td><span class="badge badge-soft-${color}">${tipo}</span></td>
                <td>${invFechaHora(op.created_at)}</td>
                <td>${Contraparte(op)}</td>
                <td>${invEscape(op.usuario ? op.usuario.name : '')}</td>
                <td class="text-end fw-semibold ${piezas > 0 ? 'text-success' : 'text-danger'}">${piezas > 0 ? '+' : ''}${invNumero(piezas)}</td>
                <td class="text-end">${invPesos(op.valor_referencia_total)}</td>
                <td><span class="badge badge-soft-${op.estatus === 'APLICADA' ? 'success' : 'danger'}">${op.estatus === 'APLICADA' ? 'Aplicada' : 'Cancelada'}</span></td>
                <td class="text-end"><a href="javascript:void(0);" class="btn btn-sm btn-outline-light" onclick="VerOperacion(${op.id})"><i class="ti ti-eye me-1"></i>Ver</a></td>
            </tr>`;
    }).join('') || '<tr><td colspan="9" class="text-center text-muted py-4">Sin operaciones con estos filtros.</td></tr>';

    document.getElementById('total_operaciones').textContent = res.data.total;
    invPaginacion('paginacion_operaciones', res.data, CargarOperaciones);
}

async function VerOperacion(id) {
    document.getElementById('detalle_titulo').textContent = 'Cargando…';
    document.getElementById('detalle_cuerpo').innerHTML = '';
    document.getElementById('btn_abrir_cancelar').classList.add('d-none');
    $('#modal_detalle').modal('show');

    const res = await invFetch('/inventario/operaciones/' + id);
    if (!res.ok) {
        document.getElementById('detalle_cuerpo').innerHTML = '<span class="text-danger">' + invMensajeError(res) + '</span>';
        return;
    }
    const op = res.data;
    const [color, tipo] = MOV_TIPOS[op.tipo_operacion] || ['secondary', op.tipo_operacion];
    document.getElementById('detalle_titulo').innerHTML = `${invEscape(op.folio)} <span class="badge badge-soft-${color} ms-1">${tipo}</span> <span class="badge badge-soft-primary ms-1">${op.origen}</span> <span class="badge badge-soft-${op.estatus === 'APLICADA' ? 'success' : 'danger'} ms-1">${op.estatus === 'APLICADA' ? 'Aplicada' : 'Cancelada'}</span>`;

    const datos = [];
    if (op.donante) datos.push(['Donante', invEscape(op.donante.nombre)]);
    if (op.documento_referencia) datos.push(['Documento de recepción', invEscape(op.documento_referencia)]);
    if (op.fecha_recepcion) datos.push(['Fecha de recepción', invFecha(op.fecha_recepcion)]);
    if (op.paciente) datos.push(['Paciente / beneficiario', invEscape(op.paciente.nombre + ' ' + op.paciente.apellido)]);
    if (op.receta) datos.push(['Receta', invEscape(op.receta.folio_receta)]);
    if (op.operacion_cancelada) datos.push(['Cancela a', invEscape(op.operacion_cancelada.folio)]);
    if (op.cancelacion) datos.push(['Cancelada por', `${invEscape(op.cancelacion.folio)} · ${invEscape(op.cancelacion.usuario ? op.cancelacion.usuario.name : '')} · ${invEscape(op.cancelacion.observaciones || '')}`]);
    datos.push(['Registrado por', `${invEscape(op.usuario ? op.usuario.name : '')} · ${invFechaHora(op.created_at)}`]);
    datos.push(['Auditoría', `IP ${invEscape(op.ip_address || '—')}`]);
    if (op.observaciones) datos.push([op.tipo_operacion === 'CANCELACION' ? 'Motivo' : 'Observaciones', invEscape(op.observaciones)]);

    const renglones = op.movimientos.map(mov => `
        <tr>
            <td>${invEscape(mov.medicamento ? mov.medicamento.nombre : '')}${mov.es_equivalente ? `<br><span class="fs-12 text-warning">Equivalente de: ${invEscape(mov.receta_item_nombre || '')}</span>` : ''}</td>
            <td>${mov.cantidad_capturada} ${mov.unidad_captura === 'UOM' ? 'presentaciones' : 'piezas'}</td>
            <td>${invEscape(mov.lote)}</td>
            <td>${invFecha(mov.fecha_caducidad)}</td>
            <td class="text-end ${mov.cantidad_piezas > 0 ? 'text-success' : 'text-danger'}">${mov.cantidad_piezas > 0 ? '+' : ''}${mov.cantidad_piezas}</td>
            <td class="text-end">${mov.existencia_anterior} → ${mov.existencia_nueva}</td>
            <td class="text-end">${invPesos(mov.valor_referencia)}</td>
        </tr>`).join('');

    document.getElementById('detalle_cuerpo').innerHTML = `
        <div class="row g-3 mb-3 fs-13">
            ${datos.map(([t, v]) => `<div class="col-md-4"><span class="text-muted d-block">${t}</span><strong>${v}</strong></div>`).join('')}
        </div>
        <div class="table-responsive">
            <table class="table table-sm border mb-0 fs-13">
                <thead class="table-light"><tr><th>Medicamento</th><th>Capturado</th><th>Lote</th><th>Caducidad</th><th class="text-end">Piezas</th><th class="text-end">Existencia antes → después</th><th class="text-end">Valor ref.</th></tr></thead>
                <tbody>${renglones}</tbody>
            </table>
        </div>`;

    operacionACancelar = op;
    document.getElementById('btn_abrir_cancelar').classList.toggle('d-none', !PuedeCancelar(op));
}

async function ConfirmarCancelacion() {
    const motivo = document.getElementById('cancelar_motivo').value.trim();
    if (motivo.length < 5) {
        document.getElementById('cancelar_motivo').classList.add('is-invalid');
        return;
    }
    document.getElementById('cancelar_motivo').classList.remove('is-invalid');
    const boton = document.getElementById('btn_confirmar_cancelar');
    boton.disabled = true;
    const res = await invPost(`/inventario/operaciones/${operacionACancelar.id}/cancelar`, { motivo });
    boton.disabled = false;
    $('#modal_cancelar').modal('hide');
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    invAlerta(`Operación ${invEscape(operacionACancelar.folio)} cancelada con ${invEscape(res.data.folio)}.`, 'success');
    CargarOperaciones(1);
}
