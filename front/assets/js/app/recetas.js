function buildRecetaError(response, text) {
    let data = null;
    try {
        data = text ? JSON.parse(text) : null;
    } catch (_) {
        data = text;
    }

    let message = '';
    if (data && typeof data === 'object' && data.errors) {
        message = Object.entries(data.errors)
            .map(([campo, errores]) => `${campo}: ${Array.isArray(errores) ? errores.join(', ') : errores}`)
            .join(' | ');
    }
    if (!message && data && typeof data === 'object') {
        message = data.message || data.error || data.mensaje || '';
    }
    if (!message && typeof data === 'string') {
        message = data;
    }
    if (!message) {
        message = `Network response was not ok: ${response.status}`;
    }

    const error = new Error(message);
    error.status = response.status;
    error.responseData = data;
    return error;
}

async function processReceta(recetaData) {
    try {
        const response = await fetch(apiHost + apiPath + '/receta-medica', {
            method: 'POST',
            headers: headersRequest,
            body: JSON.stringify(recetaData)
        });
        const text = await response.text();
        if (!response.ok) {
            throw buildRecetaError(response, text);
        }
        return text ? JSON.parse(text) : null;
    } catch (error) {
        console.error('Error processing receta:', error);
        throw error;
    }
}

async function getRecetaByConsultaId(consultaId) {
    try {
        const response = await fetch(apiHost + apiPath + `/receta-medica/consulta/${consultaId}`, {
            method: 'GET',
            headers: headersRequest
        });
        const text = await response.text();
        if (!response.ok) {
            console.warn('[Receta] Respuesta no ok', response.status, text);
            throw buildRecetaError(response, text);
        }
        return text ? JSON.parse(text) : null;
    } catch (error) {
        console.error('Error fetching receta by consulta ID:', error);
        throw error;
    }
}

async function downloadRecetaPdf(recetaId) {
    try {
        const response = await fetch(apiHost + apiPath + `/pdf/receta?p=${recetaId}`, {
            method: 'GET',
            headers: headersRequest
        });
        if (!response.ok) {
            throw new Error('Network response was not ok');
        }
        const blob = await response.blob();
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${recetaId}.pdf`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        window.URL.revokeObjectURL(url);
    } catch (error) {
        console.error('Error downloading receta PDF:', error);
        throw error;
    }
}
