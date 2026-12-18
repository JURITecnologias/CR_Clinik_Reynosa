// Catálogo de donantes (donantes.php)

const DONANTE_TIPOS = { PERSONA: ['secondary', 'Persona'], EMPRESA: ['info', 'Empresa'], INSTITUCION: ['primary', 'Institución'] };
let donantesPagina = [];

function IniciarDonantes() {
    document.getElementById('buscar_donante').addEventListener('input', invDebounce(() => CargarDonantes(1)));
    document.getElementById('filtro_tipo_donante').addEventListener('change', () => CargarDonantes(1));
    CargarDonantes(1);
}

async function CargarDonantes(pagina) {
    showLoading();
    const params = new URLSearchParams({ per_page: 50, page: pagina });
    const buscar = document.getElementById('buscar_donante').value.trim();
    const tipo = document.getElementById('filtro_tipo_donante').value;
    if (buscar) params.set('buscar', buscar);
    if (tipo) params.set('tipo', tipo);

    const res = await invFetch('/inventario/donantes?' + params.toString());
    hideLoading();
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    donantesPagina = res.data.data;
    const puedeEditar = invTieneRol(INV_ROLES_REGISTRAR);
    const puedeEliminar = invTieneRol(INV_ROLES_CANCELAR);

    document.querySelector('#tabla_donantes tbody').innerHTML = donantesPagina.map(d => {
        const [color, tipoTexto] = DONANTE_TIPOS[d.tipo] || ['secondary', d.tipo];
        return `
            <tr${d.es_activo ? '' : ' class="text-muted"'}>
                <td><h6 class="mb-0 fs-14 fw-medium">${invEscape(d.nombre)}</h6>${d.rfc ? `<span class="fs-12 text-muted">${invEscape(d.rfc)}</span>` : ''}${d.es_activo ? '' : ' <span class="badge badge-soft-secondary">Inactivo</span>'}</td>
                <td><span class="badge badge-soft-${color}">${tipoTexto}</span></td>
                <td class="fs-13">${invEscape([d.contacto, d.telefono].filter(Boolean).join(' · ') || '—')}</td>
                <td class="text-center">${d.entradas_count}</td>
                <td>${d.ultima_entrada ? invFechaHora(d.ultima_entrada) : '—'}</td>
                <td class="text-end">${invPesos(d.valor_referencia_total)}</td>
                <td class="text-end">
                    ${puedeEditar ? `<a href="javascript:void(0);" class="btn btn-sm btn-outline-light" onclick="AbrirDonante(${d.id})"><i class="ti ti-edit"></i></a>` : ''}
                    ${puedeEliminar ? `<a href="javascript:void(0);" class="btn btn-sm btn-outline-danger" onclick="EliminarDonante(${d.id})"><i class="ti ti-trash"></i></a>` : ''}
                </td>
            </tr>`;
    }).join('') || '<tr><td colspan="7" class="text-center text-muted py-4">No hay donantes registrados.</td></tr>';

    document.getElementById('total_donantes').textContent = res.data.total;
    invPaginacion('paginacion_donantes', res.data, CargarDonantes);
}

function AbrirDonante(id = null) {
    const d = id ? donantesPagina.find(x => x.id === id) : null;
    document.getElementById('donante_titulo').textContent = d ? 'Editar donante' : 'Nuevo donante';
    document.getElementById('donante_id').value = d ? d.id : '';
    document.getElementById('donante_tipo').value = d ? d.tipo : 'PERSONA';
    document.getElementById('donante_nombre').value = d ? d.nombre : '';
    document.getElementById('donante_rfc').value = d ? (d.rfc || '') : '';
    document.getElementById('donante_telefono').value = d ? (d.telefono || '') : '';
    document.getElementById('donante_contacto').value = d ? (d.contacto || '') : '';
    document.getElementById('donante_notas').value = d ? (d.notas || '') : '';
    document.getElementById('donante_activo').checked = d ? !!d.es_activo : true;
    document.getElementById('donante_nombre').classList.remove('is-invalid');
    $('#modal_donante').modal('show');
}

async function GuardarDonante() {
    const id = document.getElementById('donante_id').value;
    const datos = {
        tipo: document.getElementById('donante_tipo').value,
        nombre: document.getElementById('donante_nombre').value.trim(),
        rfc: document.getElementById('donante_rfc').value.trim() || null,
        telefono: document.getElementById('donante_telefono').value.trim() || null,
        contacto: document.getElementById('donante_contacto').value.trim() || null,
        notas: document.getElementById('donante_notas').value.trim() || null,
        es_activo: document.getElementById('donante_activo').checked,
    };
    if (!datos.nombre) {
        document.getElementById('donante_nombre').classList.add('is-invalid');
        return;
    }
    const res = id ? await invPost('/inventario/donantes/' + id, datos, 'PUT') : await invPost('/inventario/donantes', datos);
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    $('#modal_donante').modal('hide');
    CargarDonantes(1);
}

async function EliminarDonante(id) {
    const d = donantesPagina.find(x => x.id === id);
    if (!confirm(`¿Eliminar al donante "${d ? d.nombre : ''}"? Sus entradas registradas se conservan.`)) return;
    const res = await invFetch('/inventario/donantes/' + id, { method: 'DELETE' });
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    CargarDonantes(1);
}
