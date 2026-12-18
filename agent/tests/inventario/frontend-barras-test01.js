// Pruebas de navegador del Feedback Test 01 de inventario (FT01-FT06).
// Usa Chrome/Edge headless por CDP (sin dependencias externas de Node).
// Requiere el stack levantado y datos preparados por aceptacion-test01.ps1.
'use strict';

const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const BASE = process.env.T01_BASE || 'http://localhost:8090';
const API = process.env.T01_API || (BASE.replace(/\/$/, '') + '/bkend/public/api');
const PASSWORD = process.env.T01_PASSWORD || 'Passw0rd!';
const PROJECT = process.env.T01_PROJECT || '';
const IDS = JSON.parse(process.env.T01_IDS || '{}');
const CODES = {
  paracetamol: process.env.T01_CODE_PARA || '7501000000001',
  amoxicilina: process.env.T01_CODE_AMOX || '7501000000002',
  sinPiezas: process.env.T01_CODE_SIN || '7501000000003',
  desconocido: process.env.T01_CODE_UNKNOWN || '7501000000009',
};

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const results = [];
let caseFails = [];
let dialogs = [];
let pageExceptions = [];
let autoAcceptDialogs = true;

function check(cond, msg) {
  if (!cond) caseFails.push(msg);
}

function startCase() {
  caseFails = [];
}

function endCase(id, name, evidence) {
  const ok = caseFails.length === 0;
  results.push({ id, name, ok, fails: caseFails.slice() });
  console.log(`  ${id.padEnd(5)} ${ok ? 'PASS' : 'FAIL'} ${name}`);
  if (evidence) console.log(`        ${evidence}`);
  if (!ok) {
    caseFails.forEach((f) => console.log(`        -> ${f}`));
  }
}

function clearRateLimit() {
  if (!PROJECT) return;
  try {
    execFileSync('docker', ['compose', '-p', PROJECT, 'exec', '-T', 'app', 'php', 'artisan', 'cache:clear'], { stdio: 'ignore' });
  } catch (e) {
    // Si no esta disponible, el manejo normal del limite aplica.
  }
}

function findChrome() {
  if (process.env.CHROME_PATH && fs.existsSync(process.env.CHROME_PATH)) return process.env.CHROME_PATH;
  const candidates = [
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
    '/usr/bin/chromium-browser',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  ];
  for (const c of candidates) {
    if (fs.existsSync(c)) return c;
  }
  throw new Error('No encontre Chrome/Edge. Defina CHROME_PATH.');
}

async function waitForHttp(url, timeoutMs = 15000) {
  const start = Date.now();
  while (Date.now() - start < timeoutMs) {
    try {
      const res = await fetch(url);
      if (res.ok) return res;
    } catch (e) { /* seguir esperando */ }
    await sleep(150);
  }
  throw new Error('No respondio el endpoint de depuracion de Chrome: ' + url);
}

class CDP {
  constructor(ws) {
    this.ws = ws;
    this.id = 0;
    this.pending = new Map();
    this.eventWaiters = [];
    this.onEvent = () => {};
    ws.addEventListener('message', (ev) => {
      const msg = JSON.parse(ev.data);
      if (msg.id && this.pending.has(msg.id)) {
        const { resolve, reject } = this.pending.get(msg.id);
        this.pending.delete(msg.id);
        if (msg.error) reject(new Error(msg.error.message || JSON.stringify(msg.error)));
        else resolve(msg.result);
        return;
      }
      if (msg.method) {
        this.onEvent(msg);
        for (let i = this.eventWaiters.length - 1; i >= 0; i--) {
          const w = this.eventWaiters[i];
          if (w.method === msg.method) {
            this.eventWaiters.splice(i, 1);
            w.resolve(msg.params);
          }
        }
      }
    });
  }

  send(method, params = {}) {
    return new Promise((resolve, reject) => {
      const id = ++this.id;
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }

  waitEvent(method, timeoutMs = 15000) {
    return new Promise((resolve, reject) => {
      const w = { method, resolve };
      this.eventWaiters.push(w);
      setTimeout(() => {
        const idx = this.eventWaiters.indexOf(w);
        if (idx >= 0) {
          this.eventWaiters.splice(idx, 1);
          reject(new Error('Timeout esperando evento ' + method));
        }
      }, timeoutMs);
    });
  }
}

const runtime = { cdp: null };

async function evalJs(expression) {
  const res = await runtime.cdp.send('Runtime.evaluate', {
    expression,
    awaitPromise: true,
    returnByValue: true,
    userGesture: true,
  });
  if (res.exceptionDetails) {
    const d = res.exceptionDetails.exception && res.exceptionDetails.exception.description
      ? res.exceptionDetails.exception.description
      : res.exceptionDetails.text;
    throw new Error('Error JS: ' + d + '\nExpresion: ' + expression.slice(0, 240));
  }
  return res.result ? res.result.value : undefined;
}

async function waitFor(expression, timeoutMs = 12000, desc = '') {
  const start = Date.now();
  let lastErr = null;
  while (Date.now() - start < timeoutMs) {
    try {
      if (await evalJs(`Boolean(${expression})`)) return true;
    } catch (e) {
      lastErr = e;
    }
    await sleep(150);
  }
  throw new Error('Timeout esperando ' + (desc || expression) + (lastErr ? ' (' + lastErr.message.split('\n')[0] + ')' : ''));
}

async function goto(url, timeoutMs = 20000) {
  const loaded = runtime.cdp.waitEvent('Page.loadEventFired', timeoutMs);
  await runtime.cdp.send('Page.navigate', { url });
  await loaded;
  await sleep(250);
}

async function setValue(selector, value) {
  const v = JSON.stringify(String(value));
  const s = JSON.stringify(selector);
  await evalJs(`(() => {
    const el = document.querySelector(${s});
    if (!el) throw new Error('No existe el campo ' + ${s});
    el.focus();
    el.value = ${v};
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
    return el.value;
  })()`);
}

async function pressEnter(selector) {
  const s = JSON.stringify(selector);
  await evalJs(`(() => {
    const el = document.querySelector(${s});
    if (!el) throw new Error('No existe el campo ' + ${s});
    el.focus();
    el.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true }));
  })()`);
}

async function click(selector) {
  const s = JSON.stringify(selector);
  await evalJs(`(() => {
    const el = document.querySelector(${s});
    if (!el) throw new Error('No existe el elemento ' + ${s});
    el.click();
  })()`);
}

async function textOf(selector) {
  const s = JSON.stringify(selector);
  return await evalJs(`(() => { const el = document.querySelector(${s}); return el ? el.textContent.trim() : ''; })()`);
}

async function isVisible(selector) {
  const s = JSON.stringify(selector);
  return await evalJs(`(() => {
    const el = document.querySelector(${s});
    if (!el) return false;
    const r = el.getBoundingClientRect();
    return r.width > 0 && r.height > 0;
  })()`);
}

async function modalShown(id) {
  return await evalJs(`(() => { const el = document.getElementById(${JSON.stringify(id)}); return !!(el && el.classList.contains('show')); })()`);
}

async function waitModalOpen(id, desc) {
  await waitFor(`document.getElementById(${JSON.stringify(id)}) && document.getElementById(${JSON.stringify(id)}).classList.contains('show')`, 10000, desc || ('modal ' + id));
  // Espera a que termine la transicion de apertura; Bootstrap ignora hide() mientras _isTransitioning.
  await sleep(500);
}

async function waitModalClosed(id, desc) {
  await waitFor(`(() => { const el = document.getElementById(${JSON.stringify(id)}); return !el || (!el.classList.contains('show') && getComputedStyle(el).display === 'none'); })()`, 10000, desc || ('cierre modal ' + id));
  await sleep(250);
}

async function login(email, password = PASSWORD) {
  await goto(BASE + '/login.php');
  await waitFor(`document.getElementById('email') !== null`, 8000, 'formulario de login');
  await setValue('#email', email);
  await setValue('#password', password);
  await click('button[onclick="login();"]');
  await waitFor(`location.pathname === '/index.php' && document.readyState === 'complete' && sessionStorage.getItem('token')`, 25000, 'redireccion tras login');
  await sleep(400);
}

async function apiFetch(method, route, token, body) {
  const headers = { Accept: 'application/json' };
  if (token) headers.Authorization = 'Basic ' + token;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  const res = await fetch(API + route, {
    method,
    headers,
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });
  const raw = await res.text();
  let data = null;
  try { data = JSON.parse(raw); } catch (e) { /* no json */ }
  return { status: res.status, data, raw };
}

async function sessionToken() {
  return await evalJs(`sessionStorage.getItem('token')`);
}

async function selectPacienteFixture() {
  await setValue('#buscar_paciente', 'INVENTARIO ACEPTACION');
  await evalJs(`document.querySelector('button[onclick="BuscarPacienteSalida()"]').click()`);
  await waitFor(`document.querySelectorAll('#resultados_paciente a[data-id]').length > 0`, 10000, 'resultados de paciente');
  await evalJs(`document.querySelector('#resultados_paciente a[data-id]').click()`);
  await waitFor(`document.getElementById('paciente_seleccionado').textContent.includes('Expediente #')`, 10000, 'paciente seleccionado');
}

async function main() {
  const chromePath = findChrome();
  const port = 9400 + Math.floor(Math.random() * 500);
  const userDir = fs.mkdtempSync(path.join(os.tmpdir(), 'clinik-test01-'));
  const chrome = spawn(chromePath, [
    '--headless=new',
    `--remote-debugging-port=${port}`,
    `--user-data-dir=${userDir}`,
    '--no-first-run',
    '--no-default-browser-check',
    '--disable-gpu',
    '--disable-dev-shm-usage',
    '--window-size=1366,900',
    'about:blank',
  ], { stdio: 'ignore' });

  let ws = null;
  try {
    await waitForHttp(`http://127.0.0.1:${port}/json/version`);
    const targetRes = await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' });
    const target = await targetRes.json();
    ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
      ws.addEventListener('open', resolve, { once: true });
      ws.addEventListener('error', reject, { once: true });
    });
    runtime.cdp = new CDP(ws);

    runtime.cdp.onEvent = (msg) => {
      if (msg.method === 'Runtime.exceptionThrown') {
        const p = msg.params.exceptionDetails || {};
        const text = p.exception && p.exception.description ? p.exception.description : (p.text || 'excepcion JS');
        pageExceptions.push(text);
      }
      if (msg.method === 'Page.javascriptDialogOpening') {
        const d = msg.params;
        dialogs.push({ type: d.type, message: d.message });
        runtime.cdp.send('Page.handleJavaScriptDialog', { accept: autoAcceptDialogs }).catch(() => {});
      }
    };

    await runtime.cdp.send('Page.enable');
    await runtime.cdp.send('Runtime.enable');
    await runtime.cdp.send('Network.enable');

    console.log('== Pruebas de navegador: Feedback Test 01 ==');

    // =====================================================================
    // FT01 - Login Caja, menu Manuales, manual accesible y scripts con ?v=
    // =====================================================================
    clearRateLimit();
    startCase();
    await login('caja@example.com');
    const roles = await evalJs(`JSON.parse(sessionStorage.getItem('user') || '{}').roles || []`);
    check(Array.isArray(roles) && roles.includes('Caja'), 'La sesion debe tener rol Caja (recibio ' + JSON.stringify(roles) + ').');
    const linksManual = await evalJs(`[...document.querySelectorAll('a[href*="manual-donativos.html"]')].map(a => a.getAttribute('href'))`);
    check(linksManual.includes('/manual/manual-donativos.html'), 'Debe existir enlace al manual de donativos.');
    check(linksManual.includes('/manual/manual-donativos.html#entrada'), 'Debe existir enlace al manual seccion entrada.');
    check(linksManual.includes('/manual/manual-donativos.html#salida'), 'Debe existir enlace al manual seccion salida.');
    const scripts = await evalJs(`[...document.querySelectorAll('script[src]')].map(s => s.getAttribute('src'))`);
    check(scripts.some((s) => /assets\/js\/app\/notificaciones\.js\?v=\d+/.test(s)), 'Los scripts de la app deben llevar ?v=<mtime> (notificaciones.js).');
    check(scripts.some((s) => /assets\/js\/app\/config\.js\?v=\d+/.test(s)), 'Los scripts de la app deben llevar ?v=<mtime> (config.js).');
    const manualRes = await fetch(BASE + '/manual/manual-donativos.html');
    const manualHtml = await manualRes.text();
    check(manualRes.status === 200, 'Manual de donativos debe responder 200.');
    check(manualHtml.includes('id="entrada"') && manualHtml.includes('id="salida"') && manualHtml.includes('id="codigos"'), 'El manual debe tener secciones entrada/salida/codigos.');
    const indexRes = await fetch(BASE + '/manual/index.html');
    const indexHtml = await indexRes.text();
    check(indexRes.status === 200 && indexHtml.includes('manual-consultas.html') && indexHtml.includes('manual-donativos.html'), 'El indice de manuales debe listar consultas y donativos.');
    endCase('FT01', 'Login Caja, menu Manuales y cache-busting ?v=', 'Rol Caja; 3 enlaces a manual-donativos; manual 200 con secciones; scripts con ?v=.');

    // =====================================================================
    // FT02 - Existencias: Caja captura costo vacio, Admon lo cambia
    // =====================================================================
    clearRateLimit();
    startCase();
    await login('caja@example.com');
    await goto(BASE + '/inventario-donativos.php');
    await waitFor(`document.getElementById('buscar_existencia') !== null`, 8000, 'pantalla de existencias');
    await setValue('#buscar_existencia', 'AMOXICILINA 500 MG ACEPTACION');
    await waitFor(`[...document.querySelectorAll('#tabla_existencias tbody tr')].some(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION'))`, 12000, 'fila de amoxicilina en existencias');
    let filaTexto = await evalJs(`(() => { const tr = [...document.querySelectorAll('#tabla_existencias tbody tr')].find(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION')); return tr ? tr.textContent : ''; })()`);
    check(filaTexto.includes('Capturar costo'), 'Caja debe ver "Capturar costo" cuando el costo esta vacio (texto: ' + filaTexto.replace(/\s+/g, ' ').slice(0, 160) + ').');
    await evalJs(`(() => { const tr = [...document.querySelectorAll('#tabla_existencias tbody tr')].find(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION')); tr.querySelector('a[onclick*="CapturarCostoExistencia"]').click(); })()`);
    await waitModalOpen('modal_inv_presentacion', 'modal de presentacion');
    const camposCaja = await evalJs(`({ piezas: document.getElementById('inv_presentacion_piezas').disabled, costo: document.getElementById('inv_presentacion_costo').disabled, piezasVal: document.getElementById('inv_presentacion_piezas').value, costoVal: document.getElementById('inv_presentacion_costo').value })`);
    check(camposCaja.piezas === true, 'Caja no debe editar piezas ya capturadas (disabled esperado).');
    check(camposCaja.costo === false, 'Caja debe poder capturar el costo vacio.');
    check(String(camposCaja.piezasVal) === '12', 'El modal debe mostrar las piezas del catalogo (12).');
    await setValue('#inv_presentacion_costo', '30');
    await click('#inv_presentacion_guardar');
    await waitModalClosed('modal_inv_presentacion', 'cierre del modal al guardar costo');
    await waitFor(`[...document.querySelectorAll('#tabla_existencias tbody tr')].some(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION') && tr.textContent.includes('$30.00'))`, 12000, 'valor 30.00 en existencias');
    filaTexto = await evalJs(`(() => { const tr = [...document.querySelectorAll('#tabla_existencias tbody tr')].find(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION')); return tr ? tr.textContent : ''; })()`);
    check(!filaTexto.includes('Capturar costo') && !filaTexto.includes('Cambiar costo'), 'Tras capturar, Caja no debe ver ligas de captura/cambio de costo.');

    // Admon cambia el costo ya capturado
    await login('admin@example.com');
    await goto(BASE + '/inventario-donativos.php');
    await waitFor(`document.getElementById('buscar_existencia') !== null`, 8000, 'existencias para Admon');
    await setValue('#buscar_existencia', 'AMOXICILINA 500 MG ACEPTACION');
    await waitFor(`[...document.querySelectorAll('#tabla_existencias tbody tr')].some(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION'))`, 12000, 'fila de amoxicilina para Admon');
    filaTexto = await evalJs(`(() => { const tr = [...document.querySelectorAll('#tabla_existencias tbody tr')].find(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION')); return tr ? tr.textContent : ''; })()`);
    check(filaTexto.includes('Cambiar costo'), 'Admon debe ver "Cambiar costo" en existencias.');
    await evalJs(`(() => { const tr = [...document.querySelectorAll('#tabla_existencias tbody tr')].find(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION')); tr.querySelector('a[onclick*="CapturarCostoExistencia"]').click(); })()`);
    await waitModalOpen('modal_inv_presentacion', 'modal de presentacion para Admon');
    const camposAdmin = await evalJs(`({ piezas: document.getElementById('inv_presentacion_piezas').disabled, costo: document.getElementById('inv_presentacion_costo').disabled, piezasVal: document.getElementById('inv_presentacion_piezas').value, costoVal: document.getElementById('inv_presentacion_costo').value })`);
    check(camposAdmin.piezas === false && camposAdmin.costo === false, 'Admon debe poder editar piezas y costo ya capturados.');
    check(Number(camposAdmin.costoVal) === 30, 'El modal debe mostrar el costo capturado (30).');
    await setValue('#inv_presentacion_costo', '36');
    await click('#inv_presentacion_guardar');
    await waitModalClosed('modal_inv_presentacion', 'cierre del modal al cambiar costo');
    await waitFor(`[...document.querySelectorAll('#tabla_existencias tbody tr')].some(tr => tr.textContent.includes('AMOXICILINA 500 MG ACEPTACION') && tr.textContent.includes('$36.00'))`, 12000, 'valor 36.00 en existencias');
    endCase('FT02', 'Existencias: captura de costo (Caja) y cambio (Admon)', 'Caja vio Capturar costo, guardo 30 -> $30.00; Admon cambio a 36 -> $36.00.');

    // =====================================================================
    // FT03 - Entrada: escaneo conocido, codigo desconocido, captura y registro
    // =====================================================================
    clearRateLimit();
    startCase();
    await login('caja@example.com');
    await goto(BASE + '/entrada-donativo.php');
    await waitFor(`document.querySelectorAll('#donante option').length > 1 && document.querySelectorAll('#tabla_renglones tbody tr').length >= 1`, 12000, 'pantalla de entrada cargada');
    const scriptsEntrada = await evalJs(`[...document.querySelectorAll('script[src]')].map(s => s.getAttribute('src'))`);
    check(scriptsEntrada.some((s) => /assets\/js\/app\/inventario-common\.js\?v=\d+/.test(s)), 'inventario-common.js debe cargar con ?v=.');
    check(scriptsEntrada.some((s) => /assets\/js\/app\/entrada-donativo\.js\?v=\d+/.test(s)), 'entrada-donativo.js debe cargar con ?v=.');
    check(await isVisible('#escanear_entrada'), 'Debe existir el campo de escaneo de entrada.');

    // Codigo conocido -> llena el primer renglon
    await setValue('#escanear_entrada', CODES.paracetamol);
    await pressEnter('#escanear_entrada');
    await waitFor(`document.querySelector('#tabla_renglones tbody tr .r-medicamento').value === 'PARACETAMOL 500 MG ACEPTACION'`, 10000, 'medicamento por codigo conocido en entrada');
    check(await evalJs(`document.activeElement && document.activeElement.classList.contains('r-cantidad')`), 'Al escanear debe enfocar la cantidad del renglon.');

    // Codigo desconocido -> modal de asociacion
    await setValue('#escanear_entrada', CODES.desconocido);
    await pressEnter('#escanear_entrada');
    await waitModalOpen('modal_inv_codigo', 'modal de codigo no registrado');
    check((await textOf('#inv_codigo_valor')).trim() === CODES.desconocido, 'El modal debe mostrar el codigo escaneado.');
    await setValue('#inv_codigo_buscar', 'SIN PIEZAS');
    await waitFor(`document.querySelectorAll('#inv_codigo_resultados a[data-id]').length > 0`, 10000, 'resultados de medicamento para asociar codigo');
    await evalJs(`document.querySelector('#inv_codigo_resultados a[data-id]').click()`);
    await waitModalClosed('modal_inv_codigo', 'cierre modal asociacion');
    await waitFor(`document.querySelectorAll('#tabla_renglones tbody tr')[1] && document.querySelectorAll('#tabla_renglones tbody tr')[1].querySelector('.r-medicamento').value === 'SIN PIEZAS ACEPTACION'`, 10000, 'medicamento asociado en segundo renglon');
    const linkCapturar = await evalJs(`(() => { const tr = document.querySelectorAll('#tabla_renglones tbody tr')[1]; const a = tr.querySelector('.r-capturar'); return a ? a.textContent.trim() : ''; })()`);
    check(linkCapturar.includes('Capturar piezas'), 'Sin piezas debe mostrar liga para capturar desde la entrada (recibio "' + linkCapturar + '").');

    // Capturar piezas y costo desde el renglon
    await evalJs(`document.querySelectorAll('#tabla_renglones tbody tr')[1].querySelector('.r-capturar').click()`);
    await waitModalOpen('modal_inv_presentacion', 'modal capturar presentacion en entrada');
    await setValue('#inv_presentacion_piezas', '20');
    await setValue('#inv_presentacion_costo', '30');
    await click('#inv_presentacion_guardar');
    await waitModalClosed('modal_inv_presentacion', 'cierre modal presentacion');
    await waitFor(`document.querySelectorAll('#tabla_renglones tbody tr')[1].querySelector('.r-info').textContent.includes('20 pzas')`, 10000, 'renglon actualizado con 20 piezas');

    // Capturar cantidad/lote/caducidad en el renglon y quitar el renglon de paracetamol
    await evalJs(`(() => { const tr = document.querySelectorAll('#tabla_renglones tbody tr')[0]; tr.querySelector('button').click(); })()`);
    await waitFor(`document.querySelectorAll('#tabla_renglones tbody tr').length === 1`, 5000, 'renglon de paracetamol eliminado');
    await setValue('#tabla_renglones tbody tr .r-cantidad', '2');
    await setValue('#tabla_renglones tbody tr .r-lote', 'BT01-FRONT');
    await setValue('#tabla_renglones tbody tr .r-caducidad', '2027-12-31');
    await waitFor(`document.querySelector('#tabla_renglones tbody tr .r-piezas').textContent.includes('40')`, 8000, 'calculo 2 cajas x 20 = 40 piezas');
    const valorFila = await textOf('#tabla_renglones tbody tr .r-valor');
    check(valorFila.includes('$60.00'), 'El valor estimado de 2 cajas con costo 30 debe ser $60.00 (recibio "' + valorFila + '").');
    await setValue('#donante', String(IDS.donante));
    await evalJs(`document.getElementById('tabla_renglones').dispatchEvent(new Event('change', { bubbles: true }))`);
    await evalJs(`document.getElementById('btn_registrar_entrada').click()`);
    await waitModalOpen('modal_entrada_ok', 'modal de entrada registrada');
    const folioEntrada = await textOf('#entrada_ok_folio');
    const resumenEntrada = await textOf('#entrada_ok_resumen');
    check(/^ED-\d{6}$/.test(folioEntrada.trim()), 'El folio de entrada debe tener formato ED-000000 (recibio "' + folioEntrada + '").');
    check(resumenEntrada.includes('40 piezas'), 'El resumen debe indicar 40 piezas (recibio "' + resumenEntrada + '").');
    endCase('FT03', 'Entrada: codigo conocido, asociacion de desconocido y captura en linea', 'Folio ' + folioEntrada.trim() + '; 40 piezas; valor $60.00.');

    // =====================================================================
    // FT04 - Salida sin receta: escanear agrega el medicamento y registra
    // =====================================================================
    clearRateLimit();
    startCase();
    await login('caja@example.com');
    await goto(BASE + '/salida-donativo.php');
    await waitFor(`document.querySelector('input[name="tipo_salida"]') !== null`, 8000, 'pantalla de salida');
    await evalJs(`document.getElementById('sin_receta').click()`);
    await waitFor(`!document.getElementById('panel_sin_receta').classList.contains('d-none') && document.querySelectorAll('#tabla_salida tbody tr .r-medicamento').length >= 1`, 8000, 'modo sin receta');
    await setValue('#escanear_salida', CODES.paracetamol);
    await pressEnter('#escanear_salida');
    await waitFor(`(() => { const tr = document.querySelector('#tabla_salida tbody tr'); return tr && tr.querySelector('.r-medicamento') && tr.querySelector('.r-medicamento').value === 'PARACETAMOL 500 MG ACEPTACION' && tr.dataset.medicamentoId === ${JSON.stringify(String(IDS.paracetamol))}; })()`, 12000, 'paracetamol agregado por codigo en salida sin receta');
    await waitFor(`document.querySelector('#tabla_salida tbody tr .r-disponible').textContent.includes('20')`, 10000, 'disponible 20 en el renglon');
    await setValue('#tabla_salida tbody tr .r-cantidad', '3');
    await waitFor(`document.getElementById('total_piezas').textContent.includes('3')`, 5000, 'total de piezas 3');
    await selectPacienteFixture();
    await evalJs(`document.getElementById('btn_registrar_salida').click()`);
    await waitModalOpen('modal_salida_ok', 'modal de salida registrada');
    const folioSalida = await textOf('#salida_ok_folio');
    const resumenSalida = await textOf('#salida_ok_resumen');
    check(/^SD-\d{6}$/.test(folioSalida.trim()), 'El folio de salida debe tener formato SD-000000 (recibio "' + folioSalida + '").');
    check(resumenSalida.includes('3 piezas'), 'El resumen debe indicar 3 piezas (recibio "' + resumenSalida + '").');
    const tokenCaja = await sessionToken();
    const exisRes = await apiFetch('GET', '/inventario/existencias/' + IDS.paracetamol, tokenCaja);
    const donado = exisRes.data && Array.isArray(exisRes.data.existencias) ? exisRes.data.existencias.find((e) => e.origen === 'DONADO') : null;
    check(donado && donado.disponible_piezas === 17, 'El stock de paracetamol debe quedar en 17 piezas (recibio ' + (donado ? donado.disponible_piezas : 'sin datos') + ').');
    endCase('FT04', 'Salida sin receta: escaneo, beneficiario y registro', 'Folio ' + folioSalida.trim() + '; 3 piezas; stock 20 -> 17.');

    // =====================================================================
    // FT05 - Salida con receta: codigo del renglon y equivalente con confirmacion
    // =====================================================================
    clearRateLimit();
    startCase();
    await login('caja@example.com');
    await goto(BASE + '/salida-donativo.php');
    await waitFor(`document.querySelector('input[name="tipo_salida"]') !== null`, 8000, 'pantalla de salida con receta');
    check(await evalJs(`document.getElementById('con_receta').checked`), 'Por defecto debe estar seleccionado Con receta.');
    await selectPacienteFixture();
    await waitFor(`document.getElementById('receta') && !document.getElementById('receta').disabled && document.querySelectorAll('#receta option').length > 1`, 10000, 'recetas del paciente cargadas');
    await setValue('#receta', String(IDS.receta));
    await waitFor(`document.querySelectorAll('#tabla_salida tbody tr').length === 3`, 10000, 'renglones de la receta');
    await waitFor(`document.querySelector('#tabla_salida tbody tr[data-medicamento-id="${IDS.paracetamol}"]') !== null`, 10000, 'fila de paracetamol preparada en receta');

    // Escanear codigo de un medicamento si recetado: marca su renglon
    const dialogsAntes = dialogs.length;
    await setValue('#escanear_salida', CODES.paracetamol);
    await pressEnter('#escanear_salida');
    await waitFor(`document.querySelector('#tabla_salida tbody tr[data-medicamento-id="${IDS.paracetamol}"] .r-entregar').checked`, 10000, 'renglon de paracetamol marcado al escanear');
    check(dialogs.length === dialogsAntes, 'El codigo de un medicamento recetado no debe pedir confirmacion.');

    // Escanear codigo de un medicamento fuera de la receta tal cual -> equivalente en renglon de texto libre
    await setValue('#escanear_salida', CODES.amoxicilina);
    await pressEnter('#escanear_salida');
    await waitFor(`document.querySelector('#tabla_salida tbody tr[data-medicamento-id="${IDS.amoxicilina}"]') !== null`, 12000, 'fila equivalente de amoxicilina');
    check(dialogs.some((d) => d.type === 'confirm' && /equivalente/i.test(d.message)), 'Al escanear un equivalente debe pedir confirmacion.');
    const equiv = await evalJs(`(() => {
      const tr = document.querySelector('#tabla_salida tbody tr[data-medicamento-id="${IDS.amoxicilina}"]');
      return { valor: tr.querySelector('.r-medicamento').value, texto: tr.querySelector('.r-equivalente').textContent, checked: tr.querySelector('.r-entregar').checked };
    })()`);
    check(equiv.valor === 'AMOXICILINA 500 MG ACEPTACION', 'El renglon equivalente debe mostrar amoxicilina (recibio "' + equiv.valor + '").');
    check(/equivalente/i.test(equiv.texto), 'Debe marcar el renglon como equivalente (recibio "' + equiv.texto + '").');
    check(equiv.checked === true, 'El renglon equivalente debe quedar marcado para entregar.');

    // Codigo desconocido en salida: aviso y no modifica renglones
    await setValue('#escanear_salida', '7501999999999');
    await pressEnter('#escanear_salida');
    await waitFor(`document.getElementById('alert_placeholder').textContent.includes('registrado')`, 10000, 'aviso de codigo no registrado en salida');
    endCase('FT05', 'Salida con receta: escaneo directo y equivalente confirmado', 'Paracetamol marcado sin confirmar; amoxicilina confirmada como equivalente; codigo desconocido avisa.');

    // =====================================================================
    // FT06 - Catalogo: codigos en modal (ver/agregar/quitar) y medicamento nuevo
    // =====================================================================
    clearRateLimit();
    startCase();
    await login('admin@example.com');
    await goto(BASE + '/medicamentos-catalog.php?busqueda=PARACETAMOL%20500%20MG%20ACEPTACION');
    await waitFor(`[...document.querySelectorAll('#user_table tbody tr')].some(tr => tr.textContent.includes('PARACETAMOL 500 MG ACEPTACION'))`, 12000, 'fila de paracetamol en catalogo');
    // Ver detalle con codigos
    await evalJs(`LoadMedicamentoToView(${IDS.paracetamol})`);
    await waitModalOpen('view_medicamento', 'modal de detalle');
    await waitFor(`document.getElementById('view_codigos_barras').textContent.includes(${JSON.stringify(CODES.paracetamol)})`, 8000, 'codigo en detalle del medicamento');
    await evalJs(`$('#view_medicamento').modal('hide')`);
    await waitModalClosed('view_medicamento', 'cierre modal detalle');

    // Editar: seccion y lista de codigos
    await evalJs(`LoadMedicamentoToEdit(${IDS.paracetamol})`);
    await waitModalOpen('add_medicamento', 'modal de edicion');
    await waitFor(`document.getElementById('lista_codigos_barras').textContent.includes(${JSON.stringify(CODES.paracetamol)})`, 8000, 'codigo en modal de edicion');
    check(await isVisible('#codigos_barras_seccion'), 'La seccion Codigos de barras debe estar visible en el modal.');
    check(await isVisible('#nuevo_codigo_barras'), 'Admin debe ver el campo para agregar codigos.');

    const nuevoCodigo = '750' + String(Date.now()).slice(-10);
    await setValue('#nuevo_codigo_barras', nuevoCodigo);
    await pressEnter('#nuevo_codigo_barras');
    await waitFor(`document.getElementById('lista_codigos_barras').textContent.includes(${JSON.stringify(nuevoCodigo)})`, 10000, 'codigo nuevo agregado al medicamento');
    // Quitar el codigo recien agregado (admin, confirmacion automatica)
    await evalJs(`(() => {
      const badge = [...document.querySelectorAll('#lista_codigos_barras .badge')].find(b => b.textContent.includes(${JSON.stringify(nuevoCodigo)}));
      if (!badge) throw new Error('No encontre el badge del codigo nuevo');
      badge.querySelector('a[title="Quitar"]').click();
    })()`);
    await waitFor(`!document.getElementById('lista_codigos_barras').textContent.includes(${JSON.stringify(nuevoCodigo)})`, 10000, 'codigo nuevo eliminado');
    await evalJs(`$('#add_medicamento').modal('hide')`);
    await waitModalClosed('add_medicamento', 'cierre modal edicion');

    // Medicamento nuevo con codigo pendiente asociado al guardar (partida limpia)
    await goto(BASE + '/medicamentos-catalog.php?busqueda=PARACETAMOL%20500%20MG%20ACEPTACION');
    await waitFor(`[...document.querySelectorAll('#user_table tbody tr')].some(tr => tr.textContent.includes('PARACETAMOL 500 MG ACEPTACION'))`, 12000, 'catalogo recargado');
    const nombreNuevo = 'TEST01 CATALOGO ' + Date.now();
    const codigoNuevo = '750' + String(Date.now() + 7).slice(-10);
    await evalJs(`document.querySelector('a[data-bs-target="#add_medicamento"]').click()`);
    await waitModalOpen('add_medicamento', 'modal de alta');
    await setValue('#nombre', nombreNuevo);
    await setValue('#piezas_por_unidad', '10');
    await setValue('#costo_referencia', '25');
    await setValue('#nuevo_codigo_barras', codigoNuevo);
    await pressEnter('#nuevo_codigo_barras');
    await waitFor(`document.getElementById('lista_codigos_barras').textContent.includes(${JSON.stringify(codigoNuevo)}) && document.getElementById('lista_codigos_barras').textContent.includes('al guardar')`, 8000, 'codigo pendiente en alta');
    await evalJs(`InsertMedicamento()`);
    await waitModalClosed('add_medicamento', 'cierre modal al guardar medicamento nuevo');
    await sleep(800);
    const tokenAdmin = await sessionToken();
    const busq = await apiFetch('GET', '/medicamentos/buscar?query=' + encodeURIComponent(codigoNuevo), tokenAdmin);
    const encontrado = Array.isArray(busq.data) ? busq.data.find((m) => m.nombre === nombreNuevo) : null;
    check(busq.status === 200 && !!encontrado, 'El medicamento nuevo debe quedar guardado y asociado al codigo (' + busq.status + ').');
    if (encontrado) {
      const det = await apiFetch('GET', '/medicamentos/' + encontrado.id, tokenAdmin);
      const codigos = det.data && Array.isArray(det.data.codigos_barras) ? det.data.codigos_barras.map((c) => c.codigo) : [];
      check(codigos.includes(codigoNuevo), 'El codigo pendiente debe quedar asociado al medicamento nuevo (codigos: ' + JSON.stringify(codigos) + ').');
    }
    endCase('FT06', 'Catalogo: ver/agregar/quitar codigos y alta con codigo pendiente', 'Codigo ' + nuevoCodigo + ' agregado y quitado; alta "' + nombreNuevo + '" con codigo ' + codigoNuevo + ' persistida.');

    check(pageExceptions.length === 0, 'No debe haber excepciones JS no controladas (' + pageExceptions.join(' | ').slice(0, 300) + ').');
    if (pageExceptions.length) {
      console.log('  Excepciones JS: ' + pageExceptions.join(' | '));
    }
  } finally {
    try { if (ws) ws.close(); } catch (e) { /* ignore */ }
    try { chrome.kill(); } catch (e) { /* ignore */ }
    await sleep(300);
    try { fs.rmSync(userDir, { recursive: true, force: true }); } catch (e) { /* ignore */ }
  }

  const total = results.length;
  const pass = results.filter((r) => r.ok).length;
  const fail = total - pass;
  console.log(`\n== Frontend: ${pass} PASS, ${fail} FAIL de ${total} casos ==`);
  if (fail > 0 || pageExceptions.length > 0) process.exit(1);
}

main().catch((err) => {
  console.error('Error fatal en pruebas de navegador:', err && err.stack ? err.stack : err);
  process.exit(1);
});
