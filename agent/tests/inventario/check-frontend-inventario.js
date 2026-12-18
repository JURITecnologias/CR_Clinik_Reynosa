// Verificación estática de las pantallas de inventario:
//  1) cada script cargado desde vendor-scripts.php existe
//  2) los getElementById() de cada JS tienen su id en la página que lo carga
//  3) los enlaces nuevos del sidebar apuntan a archivos existentes
// Uso: node check-frontend-inventario.js <ruta-raiz-del-repo>
const fs = require('fs');
const path = require('path');

const root = process.argv[2] || path.resolve(__dirname, '..', '..', '..');
const front = path.join(root, 'front');

let fallos = 0;
const ok = (msg) => console.log('  OK    ' + msg);
const fallo = (msg) => { fallos++; console.log('  FALLO ' + msg); };

// Página -> scripts que carga (según vendor-scripts.php)
const pantallas = {
  'entrada-donativo.php': ['inventario-common.js', 'entrada-donativo.js'],
  'salida-donativo.php': ['inventario-common.js', 'salida-donativo.js'],
  'inventario-donativos.php': ['inventario-common.js', 'inventario-donativos.js'],
  'movimientos-donativos.php': ['inventario-common.js', 'movimientos-donativos.js'],
  'donantes.php': ['inventario-common.js', 'donantes.js'],
  'reporte-donativos.php': ['inventario-common.js', 'reporte-donativos.js'],
  'inventario-consumibles.php': ['inventario-consumibles.js'],
  'registrar-movimiento-consumo.php': ['inventario-consumibles.js'],
  'detalle-movimiento-consumo.php': ['inventario-consumibles.js'],
};

// IDs generados en tiempo de ejecución (no están en el HTML)
const dinamicos = /^(row_|spinner_|success_|waring_error_|btn_remove_|lotes_|modal_inv_|inv_)/;

// IDs de la página + partials que se incluyen siempre
const partials = ['main.php', 'header.php', 'footer.php', 'sidebar.php', 'loading-section.php']
  .map((f) => path.join(front, 'partials', f))
  .filter((f) => fs.existsSync(f))
  .map((f) => fs.readFileSync(f, 'utf8'))
  .join('\n');

// Union de ids de las páginas que comparten un mismo script
const idsPorScript = {};
for (const [pagina, scripts] of Object.entries(pantallas)) {
  const archivo = path.join(front, 'src', pagina);
  if (!fs.existsSync(archivo)) {
    fallo('falta la página ' + pagina);
    continue;
  }
  const html = fs.readFileSync(archivo, 'utf8') + partials;
  const ids = new Set([...html.matchAll(/id=["']([A-Za-z0-9_-]+)["']/g)].map((m) => m[1]));
  for (const script of scripts) {
    idsPorScript[script] = idsPorScript[script] || new Set();
    ids.forEach((id) => idsPorScript[script].add(id));
  }
}

const scriptsFront = path.join(front, 'assets', 'js', 'app');
for (const [script, ids] of Object.entries(idsPorScript)) {
  const archivo = path.join(scriptsFront, script);
  if (!fs.existsSync(archivo)) {
    fallo('falta el script ' + script);
    continue;
  }
  const codigo = fs.readFileSync(archivo, 'utf8');
  const usados = [...codigo.matchAll(/getElementById\(['"]([A-Za-z0-9_-]+)['"]\)/g)].map((m) => m[1]);
  const faltantes = [...new Set(usados)].filter((id) => !ids.has(id) && !dinamicos.test(id));
  if (faltantes.length) {
    fallo(script + ' usa ids que no existen en sus páginas: ' + faltantes.join(', '));
  } else {
    ok(script + ' (' + new Set(usados).size + ' ids verificados)');
  }
}

// Enlaces del sidebar a las pantallas nuevas
const sidebar = fs.readFileSync(path.join(front, 'partials', 'sidebar.php'), 'utf8');
for (const pagina of Object.keys(pantallas)) {
  if (!sidebar.includes(pagina)) continue; // las pantallas de consumibles no están en el menú
  if (!fs.existsSync(path.join(front, 'src', pagina))) {
    fallo('el sidebar enlaza ' + pagina + ' y el archivo no existe');
  } else {
    ok('sidebar -> ' + pagina);
  }
}

// Las 6 pantallas de donativos deben estar enlazadas desde el menú
for (const pagina of ['inventario-donativos.php', 'entrada-donativo.php', 'salida-donativo.php', 'movimientos-donativos.php', 'donantes.php', 'reporte-donativos.php']) {
  if (!sidebar.includes(pagina)) fallo('el sidebar no enlaza ' + pagina);
}

if (fallos) {
  console.log('\n' + fallos + ' problema(s) de frontend.');
  process.exit(1);
}
console.log('\nFrontend de inventario: sin problemas estáticos.');
