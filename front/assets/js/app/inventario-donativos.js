// Pantalla de existencias de donativos (inventario-donativos.php)

let existenciasPagina = 1;
const existenciasNombres = {};
// Medicamentos de la página actual, por id (para capturar costo de referencia)
const existenciasMedicamentos = {};

// Sin costo de referencia en catálogo: quien registra puede capturarlo desde aquí
function ValorReferenciaCelda(fila) {
    const m = fila.medicamento;
    const sinCosto = m.costo_referencia === null || m.costo_referencia === undefined;
    if (!invTieneRol(INV_ROLES_REGISTRAR) || (!sinCosto && !invTieneRol(INV_ROLES_CATALOGO))) {
        return invPesos(fila.valor_referencia);
    }
    if (sinCosto || !m.piezas_por_unidad) {
        return `—<br><a href="javascript:void(0);" class="fs-12 text-primary" onclick="CapturarCostoExistencia(${fila.medicamento_id})"><i class="ti ti-edit me-1"></i>Capturar costo</a>`;
    }
    return `${invPesos(fila.valor_referencia)}<br><a href="javascript:void(0);" class="fs-12 text-muted" onclick="CapturarCostoExistencia(${fila.medicamento_id})">Cambiar costo</a>`;
}

function CapturarCostoExistencia(medicamentoId) {
    const m = existenciasMedicamentos[medicamentoId];
    invCapturarPresentacion({ ...m, id: medicamentoId }, () => {
        CargarTarjetasExistencias();
        CargarExistencias(existenciasPagina);
    });
}

function IniciarExistencias() {
    document.getElementById('buscar_existencia').addEventListener('input', invDebounce(() => CargarExistencias(1)));
    document.getElementById('filtro_estado').addEventListener('change', () => CargarExistencias(1));
    CargarTarjetasExistencias();
    CargarExistencias(1);
}

async function CargarTarjetasExistencias() {
    const [todas, porCaducar, caducados] = await Promise.all([
        invFetch('/inventario/existencias?per_page=1000'),
        invFetch('/inventario/lotes?estado=por-caducar&per_page=1'),
        invFetch('/inventario/lotes?estado=caducado&per_page=1'),
    ]);
    if (!todas.ok) {
        invAlerta(invMensajeError(todas));
        return;
    }

    const filas = todas.data.data;
    const piezas = filas.reduce((s, f) => s + f.disponible_piezas, 0);
    const valor = filas.reduce((s, f) => s + (f.valor_referencia || 0), 0);
    const numPorCaducar = porCaducar.ok ? porCaducar.data.total : 0;
    const numCaducados = caducados.ok ? caducados.data.total : 0;

    const tarjeta = (titulo, valorTexto, icono, color, pie) => `
        <div class="col-xl-3 col-md-6 d-flex"><div class="card flex-fill"><div class="card-body">
            <div class="d-flex align-items-center justify-content-between border-bottom pb-3 mb-3">
                <div><p class="mb-1">${titulo}</p><h6 class="mb-0">${valorTexto}</h6></div>
                <span class="avatar rounded-circle badge-soft-${color}"><i class="ti ${icono} fs-24"></i></span>
            </div>
            <p class="fs-13 mb-0 text-muted">${pie}</p>
        </div></div></div>`;

    document.getElementById('tarjetas_existencias').innerHTML =
        tarjeta('Medicamentos', filas.filter(f => f.disponible_piezas > 0).length, 'ti-pill', 'primary', 'Con existencia disponible') +
        tarjeta('Piezas disponibles', invNumero(piezas), 'ti-packages', 'indigo', 'Sin contar lotes caducados') +
        tarjeta('Lotes por caducar', numPorCaducar, 'ti-clock-exclamation', 'orange', 'Entregar primero') +
        tarjeta('Valor de referencia', invPesos(valor), 'ti-receipt-tax', 'pink', 'Estimado · no es ingreso');

    const aviso = document.getElementById('aviso_caducados');
    aviso.classList.toggle('d-none', numCaducados === 0);
    document.getElementById('num_lotes_caducados').textContent = numCaducados + (numCaducados === 1 ? ' lote caducado' : ' lotes caducados');
}

async function CargarExistencias(pagina) {
    existenciasPagina = pagina;
    showLoading();
    const buscar = document.getElementById('buscar_existencia').value.trim();
    const estado = document.getElementById('filtro_estado').value;
    const params = new URLSearchParams({ per_page: 50, page: pagina });
    if (buscar) params.set('buscar', buscar);
    if (estado) params.set('estado', estado);

    const res = await invFetch('/inventario/existencias?' + params.toString());
    hideLoading();
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }

    const cuerpo = document.querySelector('#tabla_existencias tbody');
    if (!res.data.data.length) {
        cuerpo.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No hay medicamento donado con estos filtros.</td></tr>';
    } else {
        cuerpo.innerHTML = res.data.data.map(fila => {
            const m = fila.medicamento;
            existenciasNombres[fila.medicamento_id] = m.nombre;
            existenciasMedicamentos[fila.medicamento_id] = m;
            const proxima = fila.proxima_caducidad
                ? `${invFecha(fila.proxima_caducidad)} ${invBadgeLote(fila.por_caducar ? 'por-caducar' : 'vigente', invDiasHasta(fila.proxima_caducidad))}`
                : '—';
            return `
                <tr>
                    <td><a href="javascript:void(0);" class="text-muted" onclick="AlternarLotes(${fila.medicamento_id}, this)"><i class="ti ti-chevron-down"></i></a></td>
                    <td>
                        <h6 class="mb-0 fs-14 fw-medium">${invEscape(m.nombre)}${m.controlado ? ' <span class="badge badge-soft-danger ms-1">Controlado</span>' : ''}${m.dado_de_baja ? ' <span class="badge badge-soft-secondary ms-1">Dado de baja</span>' : ''}</h6>
                        <span class="fs-12 text-muted">${[invEscape(m.presentacion || ''), m.piezas_por_unidad ? m.piezas_por_unidad + ' pzas por presentación' : 'Sin piezas por presentación en catálogo'].filter(Boolean).join(' · ')}</span>
                    </td>
                    <td class="text-end">
                        <span class="fw-semibold">${invNumero(fila.disponible_piezas)} pzas</span><br>
                        <span class="fs-12 text-muted">${invDesglose(fila.disponible_piezas, m.piezas_por_unidad)}</span>
                        ${fila.caducado_piezas ? `<br><span class="fs-12 text-danger">${invNumero(fila.caducado_piezas)} pzas caducadas</span>` : ''}
                    </td>
                    <td class="text-center">${fila.lotes}</td>
                    <td>${proxima}</td>
                    <td class="text-end">${ValorReferenciaCelda(fila)}</td>
                    <td class="text-end">
                        <a href="javascript:void(0);" class="btn btn-sm btn-outline-light" onclick="VerKardex(${fila.medicamento_id})"><i class="ti ti-list-details me-1"></i>Kardex</a>
                    </td>
                </tr>
                <tr class="d-none" id="lotes_${fila.medicamento_id}"><td></td><td colspan="6" class="bg-light"></td></tr>`;
        }).join('');
    }

    document.getElementById('total_existencias').textContent = res.data.total;
    invPaginacion('paginacion_existencias', res.data, CargarExistencias);
}

async function AlternarLotes(medicamentoId, enlace) {
    const fila = document.getElementById('lotes_' + medicamentoId);
    const abierta = !fila.classList.contains('d-none');
    enlace.querySelector('i').className = abierta ? 'ti ti-chevron-down' : 'ti ti-chevron-up';
    if (abierta) {
        fila.classList.add('d-none');
        return;
    }
    fila.classList.remove('d-none');
    const celda = fila.children[1];
    celda.innerHTML = '<span class="fs-13 text-muted">Cargando lotes…</span>';

    const res = await invFetch('/inventario/existencias/' + medicamentoId);
    if (!res.ok) {
        celda.innerHTML = '<span class="text-danger fs-13">' + invMensajeError(res) + '</span>';
        return;
    }
    const donado = res.data.existencias.find(e => e.origen === 'DONADO');
    const ppu = res.data.medicamento.piezas_por_unidad;
    celda.innerHTML = `
        <table class="table table-sm mb-0 bg-white border fs-13">
            <thead><tr><th>Lote</th><th>Caducidad</th><th>Estado</th><th class="text-end">Piezas</th><th>Equivale a</th></tr></thead>
            <tbody>${donado.lotes.map(l => `
                <tr${l.estado === 'caducado' ? ' style="--bs-table-bg: rgba(220, 38, 38, .07)"' : ''}>
                    <td>${invEscape(l.lote)}</td>
                    <td>${invFecha(l.fecha_caducidad)}</td>
                    <td>${invBadgeLote(l.estado, l.dias_para_caducar)}</td>
                    <td class="text-end">${invNumero(l.cantidad_piezas)}</td>
                    <td class="text-muted">${invDesglose(l.cantidad_piezas, ppu)}</td>
                </tr>`).join('') || '<tr><td colspan="5" class="text-muted">Sin lotes con existencia.</td></tr>'}
            </tbody>
        </table>`;
}

async function VerKardex(medicamentoId) {
    document.getElementById('kardex_titulo').textContent = existenciasNombres[medicamentoId] || '';
    const cuerpo = document.getElementById('kardex_cuerpo');
    cuerpo.innerHTML = '<tr><td colspan="7" class="text-muted">Cargando…</td></tr>';
    $('#modal_kardex').modal('show');

    const res = await invFetch(`/inventario/movimientos?medicamento_id=${medicamentoId}&origen=DONADO&per_page=100`);
    if (!res.ok) {
        cuerpo.innerHTML = '<tr><td colspan="7" class="text-danger">' + invMensajeError(res) + '</td></tr>';
        return;
    }
    const etiqueta = { ENTRADA: ['success', 'Entrada'], SALIDA: ['info', 'Salida'], CANCELACION: ['secondary', 'Cancelación'] };
    cuerpo.innerHTML = res.data.data.map(mov => {
        const [color, texto] = etiqueta[mov.tipo_movimiento] || ['secondary', mov.tipo_movimiento];
        return `
            <tr>
                <td>${invFechaHora(mov.created_at)}</td>
                <td>${invEscape(mov.operacion ? mov.operacion.folio : '')}</td>
                <td><span class="badge badge-soft-${color}">${texto}</span>${mov.es_equivalente ? ' <span class="badge badge-soft-warning">Equivalente</span>' : ''}</td>
                <td>${invEscape(mov.lote)}</td>
                <td class="text-end ${mov.cantidad_piezas > 0 ? 'text-success' : 'text-danger'}">${mov.cantidad_piezas > 0 ? '+' : ''}${mov.cantidad_piezas}</td>
                <td class="text-end">${mov.existencia_anterior} → ${mov.existencia_nueva}</td>
                <td>${invEscape(mov.usuario ? mov.usuario.name : '')}</td>
            </tr>`;
    }).join('') || '<tr><td colspan="7" class="text-muted">Sin movimientos.</td></tr>';
}
