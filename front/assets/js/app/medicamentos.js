async function getMedicamentos(perPage = 10, page = 1, search = '') {
    try {
        const response = await fetch(apiHost+apiPath+'/medicamentos?per_page='+perPage+'&page='+page+'&nombre='+search, {
            method: 'GET',
            headers: headersRequest
        });

        if (!response.ok) {
            throw new Error('Network response was not ok');
        }

        const data = await response.json();
        return data;
    } catch (error) {
        console.error('Error fetching medicamentos:', error);
        return null;
    }
    
}

async function addMedicamento(medicamentoData) {
    try {
        const response = await fetch(apiHost+apiPath+'/medicamentos', {
            method: 'POST',
            // Accept JSON: Laravel responde la validación como 422 en lugar de redirigir
            headers: new Headers([...headersRequest, ['Accept', 'application/json']]),
            body: JSON.stringify(medicamentoData)
        });

        if (!response.ok) {
            const errorData = await response.json().catch(() => ({}));
            const detalle = errorData.errors ? Object.values(errorData.errors).flat().join(' ') : (errorData.error || errorData.message);
            throw new Error(detalle || (response.status === 403 ? 'sin permiso para modificar el catálogo' : 'error ' + response.status));
        }

        const data = await response.json();
        return data;
    } catch (error) {
        console.error('Error adding medicamento:', error);
        alert('No se pudo guardar el medicamento: ' + error.message);
        return null;
    }
}

async function getMedicamento(id) {
    try {
        const response = await fetch(apiHost+apiPath+'/medicamentos/'+id, {
            method: 'GET',
            headers: headersRequest
        });

        if (!response.ok) {
            throw new Error('Network response was not ok');
        }

        const data = await response.json();
        return data;
    } catch (error) {
        console.error('Error fetching medicamento:', error);
        return null;
    }
}

async function updateMedicamento(id, medicamentoData) {
    try {
        const response = await fetch(apiHost+apiPath+'/medicamentos/'+id, {
            method: 'PUT',
            // Accept JSON: Laravel responde la validación como 422 en lugar de redirigir
            headers: new Headers([...headersRequest, ['Accept', 'application/json']]),
            body: JSON.stringify(medicamentoData)
        });

        if (!response.ok) {
            const errorData = await response.json().catch(() => ({}));
            const detalle = errorData.errors ? Object.values(errorData.errors).flat().join(' ') : (errorData.error || errorData.message);
            throw new Error(detalle || (response.status === 403 ? 'sin permiso para modificar el catálogo' : 'error ' + response.status));
        }

        const data = await response.json();
        return data;
    } catch (error) {
        console.error('Error editing medicamento:', error);
        alert('No se pudo guardar el medicamento: ' + error.message);
        return null;
    }
}

async function deleteMedicamento(id) {
    try {
        const response = await fetch(apiHost+apiPath+'/medicamentos/'+id, {
            method: 'DELETE',
            headers: headersRequest
        });

        if (!response.ok) {
            const errorData = await response.json().catch(() => ({}));
            const detalle = errorData.errors ? Object.values(errorData.errors).flat().join(' ') : (errorData.error || errorData.message);
            throw new Error(detalle || (response.status === 403 ? 'sin permiso para modificar el catálogo' : 'error ' + response.status));
        }

        return true;
    } catch (error) {
        console.error('Error deleting medicamento:', error);
        return false;
    }
}

async function searchMedicamentosByName(name) {
    try {
        const response = await fetch(apiHost+apiPath+'/medicamentos/buscar?query='+encodeURIComponent(name), {
            method: 'GET',
            headers: headersRequest
        });

        if (!response.ok) {
            throw new Error('Network response was not ok');
        }

        const data = await response.json();
        return data;
    } catch (error) {
        console.error('Error fetching medicamentos:', error);
        return null;
    }
}

async function renderMedicamentosTable(perPage = 50, page = 1, search = '') {
    showLoading();

    const medicamentos = await getMedicamentos(perPage, page, search);
    if (!medicamentos) {
        console.error('No se pudieron obtener los medicamentos');
        return;
    }

    const tableBody = document.querySelector('#user_table tbody');
    tableBody.innerHTML = '';

    medicamentos.data.forEach((medicamento, index) => {
        const row = document.createElement('tr');
        const user = sessionStorage.user ? JSON.parse(sessionStorage.user) : null;
        row.innerHTML = `
            <td>${(page - 1) * perPage + index + 1}</td>
            <td> <a href="javascript:void(0);" class="text-primary" onclick="LoadMedicamentoToView(${medicamento.id});">${medicamento.nombre}</a></td>
            <td>${medicamento.nombre_generico}</td>
            <td>${medicamento.presentacion}</td>
            <td class="text-center">${medicamento.piezas_por_unidad ? medicamento.piezas_por_unidad : '<span class="badge badge-soft-warning">Sin capturar</span>'}</td>
            <td class="text-end">${medicamento.costo_referencia !== null && medicamento.costo_referencia !== undefined ? '$' + Number(medicamento.costo_referencia).toFixed(2) : '—'}</td>
            <td>${medicamento.controlado ? 'Sí' : 'No'}</td>
            <td>
             ${(user && user.permissions && user.permissions.includes('modificar')) ?
                `<a href="javascript:LoadMedicamentoToEdit(${medicamento.id});" class="btn btn-sm btn-primary">Editar</a>` : '&nbsp;'
            }
            ${(user && user.permissions && user.permissions.includes('borrar')) ? 
                `<a href="javascript:DeleteMedicamento(${medicamento.id});" class="btn btn-sm btn-danger">Eliminar</a>` : '&nbsp;'
            }
            </td>
        `;
        tableBody.appendChild(row);
    });

    LoadPagesControl('medicamentos-catalog',medicamentos.last_page, perPage, page);
    hideLoading();
    document.querySelector('.info').classList.remove('d-none');
    document.getElementById('total_medicamentos').textContent = medicamentos.total;
}

function BuscarMedicamento(){
    const searchInput = document.getElementById('searchInput');
    window.searchTerm = searchInput.value.trim();
    const urlParams = new URLSearchParams(window.location.search);
    const perPage = parseInt(urlParams.get('registros')) || 50;
    //const page = parseInt(urlParams.get('pagina')) || 1;
    //renderMedicamentosTable(perPage, 1, searchTerm);
    window.location.search = `?registros=${perPage}&pagina=1&busqueda=${encodeURIComponent(searchTerm)}`;
}

async function InsertMedicamento(){
    if(document.getElementById('edit_medicamento_id').value){
        EditMedicamento(document.getElementById('edit_medicamento_id').value);
        return;
    }
    const medicamentoData = {
        nombre: document.getElementById('nombre').value,
        nombre_generico: document.getElementById('nombre_generico').value,
        presentacion: document.getElementById('presentacion').value,
        via_administracion: document.getElementById('via_administracion').value,
        concentracion: document.getElementById('concentracion').value,
        unidad: document.getElementById('unidad').value,
        piezas_por_unidad: document.getElementById('piezas_por_unidad').value ? parseInt(document.getElementById('piezas_por_unidad').value, 10) : null,
        costo_referencia: document.getElementById('costo_referencia').value !== '' ? Number(document.getElementById('costo_referencia').value) : null,
        controlado: document.getElementById('controlado').value,
        descripcion: document.getElementById('descripcion').value
    };

    const result = await addMedicamento(medicamentoData);
    if (result) {
        await GuardarCodigosPendientes(result.id);
        // Aquí puedes agregar lógica adicional, como cerrar el modal o actualizar la tabla
        $('#add_medicamento').modal('hide');
        const urlParams = new URLSearchParams(window.location.search);
        const perPage = parseInt(urlParams.get('registros')) || 50;
        const page = parseInt(urlParams.get('pagina')) || 1;
        const buscar = urlParams.get('busqueda') || '';
        cleanForm();
        renderMedicamentosTable(perPage, page, buscar);
    } else {
        console.error('Error al agregar medicamento');
    }
}

async function LoadMedicamentoToEdit(id) {
    const medicamento = await getMedicamento(id);
    if (!medicamento) {
        console.error('Medicamento no encontrado');
        return;
    }

    // Rellenar el formulario de edición con los datos del medicamento
    document.getElementById('nombre').value = medicamento.nombre;
    document.getElementById('nombre_generico').value = medicamento.nombre_generico;
    document.getElementById('presentacion').value = medicamento.presentacion;
    document.getElementById('via_administracion').value = medicamento.via_administracion;
    document.getElementById('concentracion').value = medicamento.concentracion;
    document.getElementById('unidad').value = medicamento.unidad;
    document.getElementById('piezas_por_unidad').value = medicamento.piezas_por_unidad ?? '';
    document.getElementById('costo_referencia').value = medicamento.costo_referencia ?? '';
    document.getElementById('controlado').value = medicamento.controlado ? '1' : '0';
    document.getElementById('descripcion').value = medicamento.descripcion;
    document.getElementById('edit_medicamento_id').value = medicamento.id;
    codigosBarrasEdicion = medicamento.codigos_barras || [];
    RenderCodigosBarras();

    // Mostrar el modal de edición
    $('#add_medicamento').modal('show');
}

async function EditMedicamento(id) {
    const medicamentoData = {
        nombre: document.getElementById('nombre').value,
        nombre_generico: document.getElementById('nombre_generico').value,
        presentacion: document.getElementById('presentacion').value,
        via_administracion: document.getElementById('via_administracion').value,
        concentracion: document.getElementById('concentracion').value,
        unidad: document.getElementById('unidad').value,
        piezas_por_unidad: document.getElementById('piezas_por_unidad').value ? parseInt(document.getElementById('piezas_por_unidad').value, 10) : null,
        costo_referencia: document.getElementById('costo_referencia').value !== '' ? Number(document.getElementById('costo_referencia').value) : null,
        controlado: document.getElementById('controlado').value,
        descripcion: document.getElementById('descripcion').value
    };

    const result = await updateMedicamento(id, medicamentoData);
    if (result) {
        // Aquí puedes agregar lógica adicional, como cerrar el modal o actualizar la tabla
        $('#add_medicamento').modal('hide');
        const urlParams = new URLSearchParams(window.location.search);
        const perPage = parseInt(urlParams.get('registros')) || 50;
        const page = parseInt(urlParams.get('pagina')) || 1;
        const buscar = urlParams.get('busqueda') || '';
        cleanForm();
        renderMedicamentosTable(perPage, page, buscar);
    } else {
        console.error('Error al editar medicamento');
    }
}

async function DeleteMedicamento(id){
    const result = await deleteMedicamento(id);
    if (result) {
        // Aquí puedes agregar lógica adicional, como actualizar la tabla
        const urlParams = new URLSearchParams(window.location.search);
        const perPage = parseInt(urlParams.get('registros')) || 50;
        const page = parseInt(urlParams.get('pagina')) || 1;
        const buscar = urlParams.get('busqueda') || '';
        renderMedicamentosTable(perPage, page, buscar);
    } else {
        console.error('Error al eliminar medicamento');
    }
}

async function LoadMedicamentoToView(id) {
    const medicamento = await getMedicamento(id);
    if (!medicamento) {
        console.error('Medicamento no encontrado');
        return;
    }

    // Rellenar el formulario de vista con los datos del medicamento
    document.getElementById('view_nombre').textContent = medicamento.nombre;
    document.getElementById('view_nombre_generico').textContent = medicamento.nombre_generico;
    document.getElementById('view_presentacion').textContent = medicamento.presentacion;
    document.getElementById('view_via_administracion').textContent = medicamento.via_administracion;
    document.getElementById('view_concentracion').textContent = medicamento.concentracion;
    document.getElementById('view_unidad').textContent = medicamento.unidad;
    document.getElementById('view_piezas_por_unidad').textContent = medicamento.piezas_por_unidad ?? 'Sin capturar';
    document.getElementById('view_costo_referencia').textContent = medicamento.costo_referencia !== null && medicamento.costo_referencia !== undefined ? '$' + Number(medicamento.costo_referencia).toFixed(2) : '—';
    document.getElementById('view_codigos_barras').textContent = (medicamento.codigos_barras || []).map(c => c.codigo).join(', ') || 'Sin códigos';
    document.getElementById('view_controlado').textContent = medicamento.controlado ? 'Sí' : 'No';
    document.getElementById('view_descripcion').textContent = medicamento.descripcion;

    // Mostrar el modal de vista
    $('#view_medicamento').modal('show');
}

function cleanForm() {
    document.getElementById('nombre').value = '';
    document.getElementById('nombre_generico').value = '';
    document.getElementById('presentacion').value = '';
    document.getElementById('via_administracion').value = '';
    document.getElementById('concentracion').value = '';
    document.getElementById('unidad').value = '';
    document.getElementById('piezas_por_unidad').value = '';
    document.getElementById('costo_referencia').value = '';
    document.getElementById('controlado').value = '';
    document.getElementById('descripcion').value = '';
    document.getElementById('edit_medicamento_id').value = '';
    codigosBarrasEdicion = [];
    RenderCodigosBarras();
}
// ---------- Códigos de barras del catálogo ----------

// Códigos del medicamento en edición: { id, codigo } guardados, o { codigo } pendientes (medicamento nuevo)
let codigosBarrasEdicion = [];

function UsuarioTieneRol(roles) {
    const user = sessionStorage.user ? JSON.parse(sessionStorage.user) : null;
    return !!(user && Array.isArray(user.roles) && user.roles.some(r => roles.includes(r)));
}

function RenderCodigosBarras() {
    const lista = document.getElementById('lista_codigos_barras');
    if (!lista) return;
    // Asociar requiere un rol que registra inventario; quitar, administración
    const puedeAgregar = UsuarioTieneRol(['Main Admin', 'Admon', 'Caja']);
    const puedeQuitar = UsuarioTieneRol(['Main Admin', 'Admon']);
    document.getElementById('nuevo_codigo_barras').closest('.input-group').classList.toggle('d-none', !puedeAgregar);
    lista.innerHTML = codigosBarrasEdicion.length
        ? codigosBarrasEdicion.map((c, i) => `
            <span class="badge badge-soft-primary fs-13 d-inline-flex align-items-center">
                ${String(c.codigo).replace(/[&<>"']/g, '')}${c.id ? '' : ' <em class="ms-1">(al guardar)</em>'}
                ${(puedeQuitar || !c.id) ? `<a href="javascript:void(0);" class="ms-2 text-danger" title="Quitar" onclick="QuitarCodigoBarras(${i})"><i class="ti ti-x"></i></a>` : ''}
            </span>`).join('')
        : '<span class="fs-12 text-muted">Sin códigos de barras</span>';
}

async function AgregarCodigoBarras() {
    const input = document.getElementById('nuevo_codigo_barras');
    const codigo = input.value.trim();
    if (!codigo) return;
    if (codigosBarrasEdicion.some(c => c.codigo === codigo)) {
        input.value = '';
        return;
    }
    const medicamentoId = document.getElementById('edit_medicamento_id').value;
    if (!medicamentoId) {
        // Medicamento nuevo: se asocia después de crearlo
        codigosBarrasEdicion.push({ codigo });
    } else {
        const guardado = await PostCodigoBarras(medicamentoId, codigo);
        if (!guardado) return;
        codigosBarrasEdicion.push(guardado);
    }
    input.value = '';
    RenderCodigosBarras();
}

async function QuitarCodigoBarras(indice) {
    const codigo = codigosBarrasEdicion[indice];
    if (codigo.id) {
        if (!confirm(`¿Quitar el código ${codigo.codigo}?`)) return;
        const response = await fetch(apiHost + apiPath + '/inventario/codigos/' + codigo.id, { method: 'DELETE', headers: headersRequest });
        if (!response.ok) {
            alert('No se pudo quitar el código (' + response.status + ').');
            return;
        }
    }
    codigosBarrasEdicion.splice(indice, 1);
    RenderCodigosBarras();
}

async function PostCodigoBarras(medicamentoId, codigo) {
    const response = await fetch(apiHost + apiPath + '/inventario/medicamentos/' + medicamentoId + '/codigos', {
        method: 'POST',
        headers: new Headers([...headersRequest, ['Accept', 'application/json']]),
        body: JSON.stringify({ codigo })
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const detalle = data.errors ? Object.values(data.errors).flat().join(' ') : (data.error || ('error ' + response.status));
        alert('No se pudo agregar el código ' + codigo + ': ' + detalle);
        return null;
    }
    return data;
}

async function GuardarCodigosPendientes(medicamentoId) {
    for (const c of codigosBarrasEdicion.filter(c => !c.id)) {
        await PostCodigoBarras(medicamentoId, c.codigo);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const input = document.getElementById('nuevo_codigo_barras');
    if (!input) return;
    // El lector escribe el código y envía Enter
    input.addEventListener('keydown', e => {
        if (e.key === 'Enter') {
            e.preventDefault();
            AgregarCodigoBarras();
        }
    });
    RenderCodigosBarras();
});
