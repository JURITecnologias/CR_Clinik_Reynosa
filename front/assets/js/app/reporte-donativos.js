// Reporte mensual de donativos (reporte-donativos.php)

let reporteActual = null;

function IniciarReporteDonativos() {
    const [anio, mes] = invHoy().split('-').map(Number);
    const nombres = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    const selMes = document.getElementById('reporte_mes');
    const selAnio = document.getElementById('reporte_anio');
    selMes.innerHTML = nombres.map((n, i) => `<option value="${i + 1}"${i + 1 === mes ? ' selected' : ''}>${n}</option>`).join('');
    selAnio.innerHTML = [anio, anio - 1, anio - 2].map(a => `<option value="${a}">${a}</option>`).join('');
    selMes.addEventListener('change', CargarReporteDonativos);
    selAnio.addEventListener('change', CargarReporteDonativos);
    CargarReporteDonativos();
}

async function CargarReporteDonativos() {
    showLoading();
    const anio = document.getElementById('reporte_anio').value;
    const mes = document.getElementById('reporte_mes').value;
    const res = await invFetch(`/reports/donativos/mensual?anio=${anio}&mes=${mes}`);
    hideLoading();
    if (!res.ok) {
        invAlerta(invMensajeError(res));
        return;
    }
    reporteActual = res.data;
    const t = res.data.totales;

    const tarjeta = (titulo, valor, pie) => `
        <div class="col-xl-3 col-md-6 d-flex"><div class="card flex-fill"><div class="card-body">
            <p class="mb-1">${titulo}</p><h5 class="mb-2">${valor}</h5><p class="fs-13 text-muted mb-0">${pie}</p>
        </div></div></div>`;
    document.getElementById('tarjetas_reporte').innerHTML =
        tarjeta('Piezas recibidas', invNumero(t.entradas_piezas), Plural(res.data.donantes.reduce((s, d) => s + d.entradas, 0), 'entrada', 'entradas') + ' · ' + Plural(res.data.donantes.length, 'donante', 'donantes')) +
        tarjeta('Piezas entregadas', invNumero(t.salidas_piezas), 'Sin cobro') +
        tarjeta('Valor estimado recibido', invPesos(t.entradas_valor_referencia), 'Con costo de referencia') +
        tarjeta('Valor estimado entregado', invPesos(t.salidas_valor_referencia), 'Beneficio a pacientes');

    document.querySelector('#tabla_reporte_donantes tbody').innerHTML = res.data.donantes.map(d => `
        <tr><td>${invEscape(d.nombre)}</td><td class="text-center">${d.entradas}</td><td class="text-end">${invNumero(d.piezas)}</td><td class="text-end">${invPesos(d.valor_referencia)}</td></tr>`).join('')
        || '<tr><td colspan="4" class="text-muted text-center">Sin entradas en el mes.</td></tr>';

    document.querySelector('#tabla_reporte_medicamentos tbody').innerHTML = res.data.medicamentos.map(m => `
        <tr><td>${invEscape(m.nombre)}</td><td class="text-end">${invNumero(m.entradas_piezas)}</td><td class="text-end">${invNumero(m.salidas_piezas)}</td><td class="text-end">${invPesos(m.entradas_valor_referencia)}</td><td class="text-end">${invPesos(m.salidas_valor_referencia)}</td></tr>`).join('')
        || '<tr><td colspan="5" class="text-muted text-center">Sin movimientos en el mes.</td></tr>';
}

function Plural(n, uno, varios) {
    return n + ' ' + (n === 1 ? uno : varios);
}

function ExportarReporteCsv() {
    if (!reporteActual) return;
    const celda = v => `"${String(v ?? '').replace(/"/g, '""')}"`;
    const lineas = [
        ['Reporte mensual de donativos', `${reporteActual.anio}-${String(reporteActual.mes).padStart(2, '0')}`],
        ['Nota', reporteActual.nota],
        [],
        ['Medicamento', 'Piezas recibidas', 'Piezas entregadas', 'Valor ref. recibido', 'Valor ref. entregado'],
        ...reporteActual.medicamentos.map(m => [m.nombre, m.entradas_piezas, m.salidas_piezas, m.entradas_valor_referencia, m.salidas_valor_referencia]),
        [],
        ['Donante', 'Tipo', 'Entradas', 'Piezas', 'Valor ref.'],
        ...reporteActual.donantes.map(d => [d.nombre, d.tipo, d.entradas, d.piezas, d.valor_referencia]),
    ];
    const csv = '﻿' + lineas.map(l => l.map(celda).join(',')).join('\r\n');
    const enlace = document.createElement('a');
    enlace.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    enlace.download = `reporte-donativos-${reporteActual.anio}-${String(reporteActual.mes).padStart(2, '0')}.csv`;
    enlace.click();
    URL.revokeObjectURL(enlace.href);
}
