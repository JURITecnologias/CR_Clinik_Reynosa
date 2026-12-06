# Órdenes clínicas en consultas normales y de emergencia — análisis y plan de corrección

**Estado:** aprobado, implementado, matriz Docker y producción (2 deploys) ejecutada y firmada (2026-12-05); PR #35 mergeable
**Rama de trabajo:** `fix/revision-ordenes-clinicas-emergencia` (creada desde `main` actualizado, HEAD `e7f8686`)
**Fecha:** 2026-12-05
**Fuente de verdad consultada:** código de este checkout, base de datos local desechable y pruebas de navegador.

---

## 1. Resumen ejecutivo

El comportamiento esperado, confirmado con el cliente, es:

1. **Solo los servicios de categoría `enfermeria` generan orden clínica.** Los demás servicios se pueden prescribir en la receta, pero el paciente los obtiene por fuera y no los atiende enfermería. **No se debe mostrar ningún aviso** cuando se elige un servicio que no genera orden.
2. **Una consulta genera una sola orden, aunque incluya varios servicios de enfermería.**
3. **En consulta normal la orden se genera al imprimir la receta**, que es el acto con el que se da por terminada la consulta. “Guardar Datos de Consulta” solo guarda el avance y **no** genera la orden.
4. **En emergencia la orden también debe generarse al guardar.** La página de emergencia no tiene botón de imprimir; su única acción de cierre es “Guardar Datos de Consulta”. Por eso el flujo de emergencia debe identificar el origen y sincronizar la orden en el guardado (además de la creación que ya hace al agregar servicios/consumibles).
5. **Los duplicados históricos se dejan como están por ahora.** Producción no está al 100%; no se limpian en esta entrega. La corrección debe evitar duplicados nuevos sin exigir una limpieza previa.
6. **El selector de doctor se queda como está:** el doctor puede elegir a otro doctor si hace falta. Se debe preseleccionar al doctor logueado cuando el usuario tenga perfil de doctor; si no, el primero por defecto.

El código **sí intenta respetar las reglas 1-3**, pero falla en la implementación:

- La categoría del servicio se pierde cuando el doctor escribe el nombre a mano y no selecciona la sugerencia del catálogo. El servicio queda con `categoria: null`, la receta sí se imprime y **no se crea ninguna orden**. Reproducido.
- No hay idempotencia ni unicidad por consulta. Dos llamadas concurrentes crearon **dos órdenes activas para la misma consulta**. Reproducido.
- La orden se arma con `sessionStorage`, no con los servicios persistidos de la consulta. La mezcla entre consultas no se reprodujo con navegación limpia, pero es estructuralmente posible.
- **El origen de la consulta (emergencia) no se persiste.** El frontend envía `tipo_consulta_origen: "emergencia"`, pero el backend lo descarta. Por eso hoy no hay forma de que el backend sepa que una consulta es emergencia y aplique la regla 4.
- **Bug adicional reportado:** al abrir una consulta que todavía no tiene receta aparece **“Error al obtener la receta. Por favor, intente nuevamente.”** El backend responde correctamente `404` (“Receta no encontrada”), pero el frontend no propaga el `status` y lo trata como falla. Se documenta y se corrige en la sección 5.

---

## 2. Entorno de reproducción

**Preferencia de entorno:** usar **Docker** para las pruebas de aceptación, en especial las de concurrencia. Si Docker no está disponible en la máquina, usar **Laragon/PHP local** como alternativa.

La reproducción inicial de este documento se hizo con Laragon (Docker no estaba disponible en ese momento) sobre el mismo commit de la rama:

| Componente | Versión / valor |
| --- | --- |
| MySQL | 8.0.30 (Laragon) |
| PHP | 8.4.12 (el `composer.lock` exige >= 8.3; PHP 8.1 falla en `platform_check.php`) |
| Laravel | 10.48.29 |
| Base de datos | `crclinik_bugtest` (desechable, creada para esta prueba) |
| API | `php artisan serve` en `http://127.0.0.1:8000` |
| Frontend | `php -S` con router que emula el rewrite de `.htaccess` a `src/`, en `http://127.0.0.1:8001` |

Docker ya está disponible en la máquina (daemon 29.8.2). El stack `cr_clinik_reynosa` arrancó correctamente en `http://localhost:8090` y responde 200 en `login.php`, `/bkend/public/` y login de API. La imagen actual es previa a esta rama; para la validación final se prefiere Docker y hay que reconstruirla con `docker compose up --build -d`.

Datos sintéticos agregados (sin datos reales de pacientes): perfil de doctor para el usuario sembrado, paciente “Paciente Demo”, historial médico mínimo, horario activo de lunes a domingo y los servicios de enfermería que siembra `ServiciosMedicosSeeder`.

> Nota: el intento inicial con un paciente sin historial médico reveló otro defecto: `renderConsultaPaciente()` truena con `historial_medico[0].sexo` cuando el arreglo viene vacío. Se agregó un historial mínimo para poder continuar. Se documenta como hallazgo aparte.

---

## 3. Flujo actual (as-is)

### 3.1 Consulta normal

1. El doctor crea la consulta desde `consultas.php`; `CrearConsulta()` hace `POST /api/consultas` y redirige a `nueva-consulta.php?p=<base64(id)>`.
2. En `nueva-consulta.php`, `LoadConsulta()` limpia `medicamentos` y `servicios_medicos` de `sessionStorage` y los vuelve a llenar desde la consulta (`front/assets/js/app/consultas.js:901-935`).
3. Al agregar un servicio, `appendServicioMedicoToList()` (`consultas.js:528-593`) guarda el servicio en `sessionStorage` y hace `PUT /api/consultas/{id}`. **No crea orden clínica.** La llamada a `upsertOrdenClinicaPorServiciosEnConsulta()` está condicionada a que la página sea `nueva-consulta-emergencia.php` (`consultas.js:576-579`).
4. Al presionar **“Guardar Datos de Consulta”**, `GuardarConsulta()` (`consultas.js:1097`) solo hace `PUT /api/consultas/{id}`. **No crea orden.** Esto coincide con la regla 3: guardar no termina la consulta.
5. Al presionar **“Imprimir Receta Médica”**, `ImprimirReceta()` (`consultas.js:1547-1608`) hace:
   - `ProcesaReceta()` → `POST /api/receta-medica`.
   - Recalcula el estatus: `completada` o `enfermeria`.
   - `PUT /api/consultas/{id}` con los servicios persistidos.
   - Solo si `createOrdenClinica === true`, llama `createOrdenClinicaPorConsulta()`.
6. La selección de qué servicios entran a la orden es esta (`consultas.js:1572-1583`):

```js
consultaData.servicios_medicos = servicios ? JSON.parse(servicios) : [];
if (consultaData.servicios_medicos && consultaData.servicios_medicos.length > 0) {
    consultaData.servicios_medicos.forEach(servicio => {
        if (servicio.categoria && servicio.categoria.toLowerCase() === 'enfermeria') {
            consultaData.estatus = 'enfermeria';
            createOrdenClinica = true;
            serviciosSolicitadosOrdenClinica.push(servicio);
        }
    });
}
```

7. `createOrdenClinicaPorConsulta()` (`orden-clinica.js:146-166`) hace **un solo** `POST /api/ordenes-clinicas` con el arreglo `serviciosSolicitados` (todos los servicios de enfermería). Es decir, la intención de “una orden con varios servicios” sí está en el código normal.

Conclusión: las reglas 1, 2 y 3 están implementadas en la consulta normal, pero dependen de que la categoría venga bien capturada y de que la impresión llegue al final sin errores.

### 3.2 Consulta de emergencia

1. La enfermera (rol `Enfermera`) entra a `consultas.php`, usa el botón **Emergencia**, elige paciente y doctor; `CrearConsultaEmergencia()` hace `POST /api/consultas/emergencia` y redirige a `nueva-consulta-emergencia.php?p=<id>`.
2. El asistente tiene 4 pasos. En el paso 3 (Orden Clínica / Servicios Médicos), `appendServicioMedicoToList()` guarda el servicio y, **solo en esta página**, llama `upsertOrdenClinicaPorServiciosEnConsulta()` (`consultas.js:576-579`). La orden se crea **al agregar el servicio**, no al guardar.
3. `upsertOrdenClinicaPorServiciosEnConsulta()` (`consultas.js:644-702`):
   - Lee `consulta_id`, `paciente_id`, `doctor_id` del DOM.
   - Lee los servicios de `sessionStorage`.
   - Consulta `GET /api/ordenes-clinicas?consulta_id=...`.
   - Si hay una orden activa (`estado !== cancelada && estado !== completada`), la actualiza.
   - Si no hay, hace `POST /api/ordenes-clinicas`.
4. **Diferencia con la regla 1:** el `upsert` de emergencia mapea **todos** los servicios, sin filtrar `categoria === 'enfermeria'` (`consultas.js:674-679` y `nueva-consulta-emergencia-consumibles.js:83-90`). Un servicio médico o auxiliar capturado en emergencia termina dentro de la orden, cosa que la consulta normal no hace.
5. En el paso 4, `nueva-consulta-emergencia-consumibles.js` usa `ensureOrdenClinicaActiva(true)` para crear una orden si el usuario agrega un consumible antes de que exista una orden (líneas 191-233). Es un **segundo punto de creación** de órdenes.
6. La página de emergencia **no tiene botón “Imprimir Receta Médica”**; sus acciones son “Guardar Datos de Consulta” y “Cerrar Consulta”. Por eso la regla 4 debe implementarse en el guardado (y en el cierre), no en una impresión que no existe.

### 3.3 El origen de la consulta no se persiste

`insertConsultaEmergencia()` envía `tipo_consulta_origen: 'emergencia'` (`consultas.js:192-196`), pero:

- No hay columna `tipo_consulta_origen` en `consultas` (no aparece en las migraciones).
- No está en `$fillable` del modelo `Consulta`.
- `ConsultasController::storeEmergencia()` solo guarda los campos de `$request->only([...])` y no incluye ese campo.
- `ConsultasController::store()` tampoco lo guarda.

Consecuencia: hoy el backend no puede distinguir una consulta normal de una emergencia. Cualquier regla de negocio que dependa del origen (por ejemplo, generar la orden al guardar) tiene que basarse solo en el nombre de la página, que no es una fuente de verdad persistente.

### 3.4 Backend de órdenes

- `Routes`: `GET /api/ordenes-clinicas` con `basic.auth` + `check.permission:ver`; `POST/PUT/PATCH` con `basic.auth` + rol clínico, sin permiso adicional (`routes/api.php:349-363`).
- `OrdenClinicaController::store()` (`app/Http/Controllers/OrdenClinicaController.php:89-124`):
  - Valida `consulta_id` y `doctor_id` como **nullable**.
  - La migración los declara **NOT NULL** (`2025_10_14_002204_add_table_ordenes_clinicas.php:18,22`).
  - Lee el folio de `configuracion_sistema`, crea la orden y luego actualiza el folio **sin transacción ni lock**.
  - No valida que ya exista una orden activa para la consulta.
- No existe índice único por `consulta_id` ni una columna que identifique la orden activa.

---

## 4. Hallazgos

Severidad: **Alta** = rompe el flujo reportado; **Media** = riesgo de datos o de soporte; **Baja** = calidad/consistencia.

### H1 — La regla “solo enfermería” es correcta, pero la categoría se pierde al capturar el servicio (Alta)

Evidencia:

- `consultas.js:1577`: la comparación es exacta: `servicio.categoria.toLowerCase() === 'enfermeria'`.
- `appendServicioMedicoToList()` intenta resolver la categoría desde el catálogo, pero solo si el nombre coincide exactamente con `displayName` o con `nombre` (`consultas.js:535-551`). Si el doctor teclea “Toma de Signos” y no selecciona la sugerencia “Toma de Signos Vitales - Enfermeria”, el servicio se guarda con `categoria: ""` / `null` y un `id` UUID.
- Al imprimir, ese servicio no cumple la condición y **no se crea la orden**. La receta sí se genera y la consulta cambia a `completada`.

Consecuencia: la regla no es el problema; el problema es que la categoría no se garantiza en la captura. Reproducido con la consulta 4: servicio “Toma de Signos” (`categoria: null`), guardada correctamente, **sin orden**.

**Restricción confirmada:** no se debe avisar al doctor cuando el servicio no es de enfermería. El servicio simplemente se prescribe en la receta y no genera orden. La corrección debe ser silenciosa para el usuario y solo asegurar que los servicios de enfermería se identifiquen bien.

### H2 — El `upsert` de emergencia no respeta “solo enfermería” (Alta)

`upsertOrdenClinicaPorServiciosEnConsulta()` y `serializarServiciosSolicitados()` mandan todos los servicios, sin filtro de categoría (`consultas.js:674-679`, `nueva-consulta-emergencia-consumibles.js:83-90`). En emergencia, un servicio de laboratorio o rayos X puede terminar en la orden de enfermería, a diferencia de la consulta normal. Hay que alinear ambos flujos a la misma regla.

### H3 — No hay idempotencia: se pueden crear varias órdenes activas para una consulta (Alta)

Evidencia reproducida: dos llamadas concurrentes a `upsertOrdenClinicaPorServiciosEnConsulta()` sobre una consulta sin orden crearon **dos órdenes** (`ordenes_clinicas` ids 3 y 4 para `consulta_id=3`). El `GET` de ambas llamadas vio la lista vacía antes de que la otra insertara.

Además, la consulta normal hace `POST /api/ordenes-clinicas` sin comprobar si ya existe una orden. La única protección es que `ImprimirReceta()` cambia el estatus en el DOM antes de continuar, pero no es una garantía de servidor.

**Restricción confirmada:** los duplicados históricos se dejan como están. No se debe ejecutar una limpieza ni crear un índice único que falle por los duplicados existentes. La corrección debe garantizar que **no se creen duplicados nuevos** mediante lógica de aplicación (transacción + lock por consulta) y dejar un índice único como mejora futura, cuando el cliente autorice limpiar el histórico.

### H4 — Si la orden falla, la consulta ya quedó terminada y no se puede reintentar (Alta)

En `ImprimirReceta()` el orden es: receta → `updateConsulta` (estatus `enfermeria`/`completada`) → `createOrdenClinicaPorConsulta`. Si la creación de la orden falla (500, 422, red), la consulta ya quedó cerrada y la receta ya existe. Al volver a presionar “Imprimir Receta Médica”, `ImprimirReceta()` ve `consulta_estatus !== 'abierta'` y **solo descarga el PDF**; nunca reintenta la orden (`consultas.js:1549-1553`). La orden queda perdida.

Esto explica el “limbo”: servicios y receta guardados, pero sin orden visible para la enfermera. También explica por qué el doctor no puede corregirlo volviendo a imprimir.

### H5 — `sessionStorage` es la fuente de verdad de los servicios (Alta/Media)

`upsertOrdenClinicaPorServiciosEnConsulta()` y `ensureOrdenClinicaActiva()` leen `sessionStorage.getItem('servicios_medicos')`, no la consulta guardada. `SaveConsultaData()` empuja el servicio a `sessionStorage` **antes** de intentar guardar la consulta (`consultas.js:704-742`). Si el `PUT /api/consultas/{id}` falla, el servicio queda en `sessionStorage` aunque no se haya guardado en la consulta.

Ruta reproducida de inconsistencia: en la página de emergencia, con signos vitales vacíos, `ValidaConsulta()` devuelve `false`, `updateConsulta(false)` hace `PUT /api/consultas/undefined` (404) y el usuario ve “Error al agregar servicio médico”; sin embargo, el servicio **ya quedó** en `sessionStorage`. Al corregir los signos vitales y volver a agregar, la orden incluye el servicio “fantasma”.

No se reprodujo la mezcla entre consultas por navegación normal porque `LoadConsulta()` limpia `sessionStorage` al inicio (`consultas.js:907-908`). Pero el diseño depende de que esa limpieza siempre ocurra; si la página no ejecuta `LoadConsulta()`, si la carga falla antes, o si se reutiliza el estado del asistente, el contenido de otra consulta puede terminar en la orden actual. Es una causa estructuralmente posible de lo que describe el cliente y debe eliminarse.

### H6 — El backend acepta datos que la base rechaza y devuelve 500 en vez de 422 (Media)

`consulta_id` y `doctor_id` son `nullable` en `OrdenClinicaController::store()`, pero `NOT NULL` en la migración. Un `POST` sin esos campos produce un error de base de datos (500) en lugar de una validación clara. Esto también deja órdenes imposibles de crear sin que el frontend sepa por qué.

### H7 — El folio de orden no es atómico (Media)

`store()` lee `configuracion_sistema.folio_orden_clinica`, inserta la orden y luego actualiza el folio, sin transacción ni `lockForUpdate`. Bajo concurrencia real (Apache/Nginx con varios workers) dos órdenes pueden tomar el mismo folio; `folio_orden` es `unique`, así que una inserción fallará con 500. En la prueba local el servidor de PHP es de un solo hilo y no se reprodujo la colisión, pero el riesgo es real.

### H8 — El origen de la consulta no se guarda (Alta para la regla 4)

Como se describió en 3.3, `tipo_consulta_origen` se envía desde el navegador pero no se persiste. Sin ese dato, el backend no puede saber si una consulta es emergencia y no puede aplicar la regla “en emergencia también se genera la orden al guardar”. Es la pieza que falta para la corrección solicitada.

### H9 — El registro de la consulta normal cambió de “doctor logueado” a “doctor del selector” (Media)

La integración de emergencias cambió `CrearConsulta()`:

- Antes: `doctor_id: PerfilUsuario.doctor_info.id` y validaba que el usuario tuviera perfil de doctor.
- Ahora: `doctor_id: parseInt(document.getElementById('doctor_select').value)` (`consultas.js:1342,1377`) y el selector se llena con **todos** los doctores (`cargarDoctoresEnModal()`), quedando el primero por defecto.

**Decisión confirmada:** el selector se queda y el doctor puede elegir a otro. La mejora es preseleccionar al doctor logueado cuando el usuario tenga `doctor_info`; si no, dejar el primero por defecto. No se debe eliminar la posibilidad de elegir otro doctor.

### H10 — Errores silenciados o con mensaje engañoso (Media)

- `ImprimirReceta()` atrapa cualquier error de `ProcesaReceta`, `updateConsulta` o `createOrdenClinicaPorConsulta` y muestra **“Error al actualizar la consulta”**. El doctor no sabe si falló la receta, la consulta o la orden.
- `GuardarConsulta()` muestra “Consulta actualizada correctamente” aunque el servicio se haya guardado con `categoria` nula y no vaya a generar orden.
- En la página de emergencia, el fallo de signos vitales se muestra como “Error al agregar servicio médico”, aunque el problema sea la validación de signos.

### H11 — Paciente sin historial médico rompe el render de la consulta (Media)

`renderConsultaPaciente()` hace:

```js
const historialMedico = consulta.paciente.historial_medico ? consulta.paciente.historial_medico[0] : 'N/A';
document.getElementById('paciente_genero').innerText = historialMedico.sexo;
```

Si `historial_medico` es `[]`, `historialMedico` es `undefined` y lanza `TypeError`. La función se detiene a la mitad: no carga motivo, diagnóstico, indicaciones ni signos vitales. En la prueba, eso dejó la consulta “a medias” y fue la causa de que el primer intento de agregar un servicio apuntara a `PUT /api/consultas/undefined`. Es un defecto independiente, pero comparte el mismo flujo y puede explicar fallos intermitentes.

### H12 — Detalles menores (Baja)

- `front/partials/sidebar.php:147` compara `$page == 'ordenes_clinicas.php'` pero el archivo es `ordenes-clinicas.php`; el menú nunca se marca activo.
- `ConsultasController::store()` calcula el horario con `$request->create_at`, que el JS de nueva consulta no envía; `Carbon::parse(null)` usa “ahora”. `storeEmergencia()` sí usa `fecha_consulta`. El cálculo de `fuera_de_horario` es inconsistente entre ambos flujos.
- `ConsultasController::update()` no está envuelto en transacción junto con signos vitales.

---

## 5. Bug adicional: aviso falso de “la receta no está”

### 5.1 Síntoma

Al abrir una consulta que todavía **no tiene receta** (el estado normal antes de imprimir), aparece el aviso rojo:

> “Error al obtener la receta. Por favor, intente nuevamente.”

El aviso también aparece al recargar una consulta recién creada o una consulta en borrador. No impide trabajar, pero confunde al doctor y hace creer que la receta o la consulta están rotas.

### 5.2 Causa

- `LoadConsulta()` intenta cargar la receta de la consulta (`consultas.js:950-974`).
- El backend `RecetaMedicaController::showByConsultaId()` responde **404** con `{"message":"Receta no encontrada"}` cuando no hay receta (`RecetaMedicaController.php:94-100`). Ese 404 es el comportamiento correcto.
- `getRecetaByConsultaId()` (`front/assets/js/app/recetas.js:18-34`) lanza un `Error` genérico y **no adjunta `error.status`**:

```js
if (!response.ok) {
    const text = await response.text();
    console.warn('[Receta] Respuesta no ok', response.status, text);
    throw new Error(`Network response was not ok: ${response.status}`);
}
```

- El `catch` de `LoadConsulta()` decide si muestra el aviso con `if (error?.status !== 404)`. Como `error.status` es `undefined`, la condición siempre es verdadera y muestra el aviso incluso para el 404 esperado (`consultas.js:960-972`).

### 5.3 Bug relacionado: errores 422 de receta con mensaje genérico

Cuando `POST /api/receta-medica` falla por validación (por ejemplo, `telefono_doctor` o `diagnostico` requeridos), `processReceta()` (`recetas.js:1-16`) también lanza un `Error` sin `status` ni cuerpo de respuesta. `ImprimirReceta()` lo muestra como **“Error al actualizar la consulta”**, ocultando la causa real. En la prueba se vio un 422 por `telefono_doctor` y `diagnostico`.

### 5.4 Corrección propuesta

1. En `recetas.js`, adjuntar el estado y el cuerpo a los errores, igual que ya se hace en `updateConsulta()`:

```js
if (!response.ok) {
    const text = await response.text();
    let data = null;
    try { data = text ? JSON.parse(text) : null; } catch (_) { data = text; }
    const error = new Error(data?.message || data?.error || `Network response was not ok: ${response.status}`);
    error.status = response.status;
    error.responseData = data;
    throw error;
}
```

2. En `LoadConsulta()`, tratar el 404 como “sin receta” y **no mostrar alerta**:

```js
catch (error) {
    if (error?.status !== 404) {
        renderAlertMessage("Error al obtener la receta. Por favor, intente nuevamente.", 'danger');
    } else {
        console.info('No existe receta para esta consulta todavía.');
    }
    // El resto del manejo actual...
}
```

3. En `ImprimirReceta()` / `processReceta()`, mostrar el mensaje real de validación (por ejemplo, “Falta el teléfono del doctor” o “Falta el diagnóstico”) en lugar de “Error al actualizar la consulta”.
4. Evaluar si una consulta `completada` sin receta debe ocultar el botón de imprimir o permitir regenerarla. Hoy se oculta (`consultas.js:964-967`), lo que puede dejar al doctor sin salida si la receta no se creó pero la consulta ya quedó cerrada.
5. Pruebas: consulta `abierta` sin receta → sin alerta; consulta con receta → sin alerta; error 500 → alerta; `POST /receta-medica` con 422 → mensaje de validación claro.

---

## 6. Reproducciones realizadas

### R1 — Camino feliz (control)

- Consulta 1, servicio **“Curaciones”** seleccionado del catálogo (`categoria = enfermeria`).
- Se presiona **Imprimir Receta Médica**.
- Resultado: consulta `estatus = enfermeria`, receta creada, **orden 1 creada** con `consulta_id = 1` y un solo arreglo de servicios.
- La enfermera ve la orden en `ordenes-clinicas.php`.

Conclusión: el camino existe y funciona cuando se cumplen las tres condiciones (servicio de categoría exacta, botón Imprimir, receta exitosa).

### R2 — Bug reportado: servicio capturado sin seleccionar catálogo

- Consulta 4, servicio escrito a mano **“Toma de Signos”** (sin seleccionar la sugerencia; quedó `categoria: null`).
- Se presiona **Guardar Datos de Consulta**.
- Resultado: `consultas.servicios_medicos` contiene el servicio; `ordenes_clinicas` **no tiene fila** para `consulta_id = 4`.
- La enfermera no ve la orden. La interfaz mostró “Consulta actualizada correctamente”.

Conclusión: se reproduce exactamente el síntoma “el doctor genera una orden clínica y no aparece en el listado de la enfermera”.

### R3 — Guardar sin imprimir (sin orden)

- Después de agregar un servicio válido y antes de imprimir, la tabla `ordenes_clinicas` sigue vacía.
- Solo al presionar Imprimir Receta se crea la orden en la consulta normal.

Conclusión: el comportamiento coincide con la regla 3; el problema no es que guardar no cree la orden en normal, sino que la impresión no siempre la crea. En emergencia sí debe crearse al guardar (regla 4).

### R4 — Órdenes duplicadas por concurrencia

- Sobre una consulta sin orden (`consulta_id = 3`) se ejecutaron dos `upsertOrdenClinicaPorServiciosEnConsulta()` en paralelo.
- Resultado: **dos órdenes activas** para la misma consulta (folios 3 y 4).
- El listado de la enfermera mostró ambas.

Conclusión: se reproduce el patrón “tres órdenes en vez de una” cuando el `upsert` se dispara más de una vez antes de que exista la orden.

### R5 — Intento de mezcla entre consultas

- Se cargó una consulta con servicios en `sessionStorage`, se navegó a otra consulta y luego a una emergencia.
- `LoadConsulta()` limpió `sessionStorage` de forma síncrona al inicio y lo repobló con los servicios de la consulta destino.
- **No se observó** mezcla directa de servicios entre consultas con navegación normal.

Conclusión: la mezcla descrita por el cliente no se reprodujo por navegación limpia; se deja como hipótesis a validar con los videos y logs. Aun así, `sessionStorage` como fuente de verdad es un riesgo que conviene eliminar.

### R6 — Signos vitales inválidos en emergencia

- En la página de emergencia, con signos vitales vacíos, al agregar un servicio se observó `PUT /api/consultas/undefined` (404) y el mensaje “Error al agregar servicio médico”.
- El servicio quedó en `sessionStorage` aunque la consulta no se guardó.

Conclusión: el estado del asistente y la consulta pueden desincronizarse; es una fuente potencial de servicios “en el limbo”.

### R7 — Aviso falso de receta inexistente

- Se abrió la consulta 1 antes de imprimir la receta.
- `GET /api/receta-medica/consulta/1` respondió **404** con `{"message":"Receta no encontrada"}`.
- La pantalla mostró **“Error al obtener la receta. Por favor, intente nuevamente.”**

Conclusión: el 404 esperado se presenta como error por falta de `error.status` en `getRecetaByConsultaId()`.

---

## 7. Plan de corrección propuesto

### Fase 1 — Identificar y persistir el origen de la consulta

1. Crear migración `add_tipo_consulta_origen_to_consultas_table`:
   - `tipo_consulta_origen` enum/string con valores `consulta` y `emergencia`, default `consulta`, indexado si se va a filtrar por origen.
2. Agregar el campo a `$fillable` de `Consulta` y a los `$request->only([...])` de `ConsultasController::store()` y `storeEmergencia()`.
3. En `store()` guardar `consulta`; en `storeEmergencia()` guardar `emergencia` (sin confiar en el valor que manda el cliente, o validándolo).
4. Devolver el campo en `show()`/`index()` para que el frontend pueda saber el origen sin depender del nombre de la página.
5. Migración segura para datos existentes: default `consulta`; no requiere limpieza.

### Fase 2 — Resolver la categoría “enfermeria” sin avisos

1. En `appendServicioMedicoToList()`, si no hay `frm_servicio_id`, buscar el servicio en el catálogo antes de guardar:
   - Intentar coincidencia exacta y normalizada (sin acentos, minúsculas, `trim`).
   - Si hay una coincidencia única, guardar su `id` y `categoria`.
   - Si no hay coincidencia, guardar el texto libre con `categoria: null` (se prescribe en la receta, no genera orden) **sin mostrar aviso**.
2. En `ImprimirReceta()`, antes de filtrar, volver a resolver los servicios con `categoria` faltante contra el catálogo (cubre datos viejos y capturas manuales).
3. Normalizar la comparación en frontend y backend (`trim`, minúsculas, sin acentos).
4. Aplicar el mismo filtro en emergencia: `upsertOrdenClinicaPorServiciosEnConsulta()` y `serializarServiciosSolicitados()` solo incluyen servicios de enfermería.
5. No mostrar mensajes de “este servicio no genera orden”; el comportamiento es silencioso por diseño.

### Fase 3 — Una sola orden por consulta, sin tocar el histórico

1. Hacer idempotente la creación en el backend:
   - En `OrdenClinicaController::store()`, abrir `DB::transaction()`, bloquear la consulta (`Consulta::whereKey($consulta_id)->lockForUpdate()->first()`), buscar la orden activa y actualizarla si existe; si no, crearla.
   - Si se decide mantener el `POST` puro, agregar un `idempotency_key` único por consulta para las filas nuevas (las históricas quedan con `NULL`, que no colisiona en un índice único).
2. Aplicar la misma lógica en el `upsert` del frontend o, mejor, reemplazarlo por una llamada al backend idempotente.
3. En la consulta normal, antes de `createOrdenClinicaPorConsulta()`, consultar si ya existe una orden activa y actualizarla en lugar de crear otra.
4. Envolver la asignación de folio en la misma transacción con `lockForUpdate()` sobre `configuracion_sistema`.
5. **No** ejecutar limpieza de duplicados ni crear un índice único sobre `consulta_id` en esta entrega. Dejar anotado que, cuando el cliente autorice limpiar el histórico, se puede agregar la restricción única.

### Fase 4 — Cerrar la consulta normal de forma atómica

1. Ordenar la secuencia: **crear/actualizar la orden antes de marcar la consulta como terminada**, o ejecutar ambos en una sola operación de backend.
2. Opción recomendada: endpoint `POST /api/consultas/{id}/finalizar` (o un método en `ConsultasController`) que, en una transacción:
   - Valide y persista los servicios de la consulta.
   - Genere/actualice la única orden de enfermería.
   - Marque la consulta como `enfermeria` o `completada`.
   - Devuelva la receta/orden resultante.
3. Si la orden falla, la consulta **no** debe quedar terminada; el doctor debe ver el error y poder reintentar.
4. Al presionar “Imprimir Receta Médica” sobre una consulta ya terminada, verificar si existe la orden; si no existe, crearla/actualizarla (reparación idempotente) antes de descargar el PDF. Esto elimina el “limbo” actual.
5. Mensajes claros: “No se pudo generar la orden clínica; la consulta no se cerró. Intente nuevamente.”

### Fase 5 — Generar la orden al guardar en emergencia

1. En la página de emergencia, después de un `GuardarConsulta()` exitoso (y de `CerrarConsulta()` si aplica), llamar a la sincronización idempotente de la orden.
2. Mantener la creación en el paso 3/4 (servicios y consumibles) porque el asistente necesita una orden para adjuntar consumibles; pero hacerla idempotente y filtrada a enfermería.
3. Si el backend ya conoce `tipo_consulta_origen = 'emergencia'`, puede aplicar la sincronización automáticamente al guardar, sin depender de que el frontend la invoque. Esta es la opción más robusta.
4. Si no hay servicios de enfermería, no crear orden; no mostrar aviso.
5. Probar el flujo completo del asistente: guardar con servicios y sin imprimir, y verificar que la enfermera ve la orden.

### Fase 6 — Quitar `sessionStorage` como fuente de verdad de la orden

1. Armar el payload de la orden con los servicios **persistidos** de la consulta (respuesta de `PUT /api/consultas/{id}` o una consulta fresca por `GET /api/consultas/{id}`), no con `sessionStorage`.
2. Si se conserva `sessionStorage` para el borrador visual, usar una clave por consulta (`servicios_medicos_<consultaId>`) y limpiarla al salir.
3. En emergencia, esperar y validar `LoadConsulta()` antes de habilitar el paso 3; si la carga falla, bloquear el asistente y mostrar el error.
4. Si `ValidaConsulta()` devuelve `false`, no llamar `updateConsulta()` con `false`; abortar con un mensaje claro y no dejar el servicio en `sessionStorage`.

### Fase 7 — Corregir el aviso falso de receta (sección 5)

1. Adjuntar `status` y `responseData` en `getRecetaByConsultaId()` y `processReceta()`.
2. Tratar el 404 de `GET /receta-medica/consulta/{id}` como “sin receta”, sin alerta.
3. Mostrar el mensaje real de validación cuando `POST /receta-medica` falle (422).
4. Revisar si una consulta `completada` sin receta debe permitir regenerar la receta en lugar de ocultar el botón.

### Fase 8 — Correcciones adicionales

1. `renderConsultaPaciente()`: tolerar `historial_medico` vacío (`consulta.paciente.historial_medico?.[0] ?? null`).
2. Preseleccionar al doctor logueado en `doctor_select` cuando `PerfilUsuario.doctor_info` exista; si no, dejar el primero. Mantener la posibilidad de elegir otro doctor.
3. `sidebar.php`: comparar con `ordenes-clinicas.php`.
4. `ConsultasController::store()`: usar `fecha_consulta` o enviar `create_at` desde el JS para que `fuera_de_horario` sea consistente con emergencia.
5. `ConsultasController::update()`: envolver consulta + signos vitales en una transacción.

### Fase 9 — Pruebas automatizadas y manuales

La guía de aceptación completa vive en [`agent/tests/`](../tests/README.md):

| Documento | Contenido |
| --- | --- |
| [`tests/README.md`](../tests/README.md) | Índice, precondiciones, entornos Docker/Laragon, seguridad, tabla de aceptación. |
| [`tests/backend.md`](../tests/backend.md) | Casos B1-B12: API, base de datos, validaciones, idempotencia, concurrencia, folios, origen de consulta y receta. |
| [`tests/frontend.md`](../tests/frontend.md) | Casos F1-F10: flujos de doctor y enfermera en navegador, red, consola y evidencias. |
| [`tests/fixtures/aceptacion-seed.sql`](../tests/fixtures/aceptacion-seed.sql) | Datos sintéticos (doctor, segundo doctor, pacientes, horarios, consumible). |
| [`tests/fixtures/aceptacion.http`](../tests/fixtures/aceptacion.http) | Colección opcional de peticiones HTTP para pruebas manuales. |

Las listas siguientes son el resumen; la ejecución y el registro de evidencia se hacen con los casos B y F de esas guías.

Pruebas de API (feature tests):

- Consulta normal con servicio de enfermería e imprimir → existe **una** orden con todos los servicios de enfermería.
- Consulta normal con servicios médicos/auxiliares → no se incluyen en la orden, sin error visible.
- Guardar sin imprimir en normal → no hay orden.
- Emergencia: guardar con servicios de enfermería → existe **una** orden, sin imprimir.
- Emergencia: guardar con servicios no enfermería → no hay orden y no hay error visible.
- Guardar dos veces y luego imprimir → una sola orden.
- Dos requests concurrentes de creación → una sola orden; el segundo actualiza la misma.
- `POST /ordenes-clinicas` sin `consulta_id` o `doctor_id` → 422, no 500.
- Colisión de folio bajo concurrencia → folios únicos.
- Enfermera consulta `GET /ordenes-clinicas` → ve la orden.
- `tipo_consulta_origen` se guarda como `consulta`/`emergencia` y se devuelve en el JSON.

Pruebas de navegador (E2E):

- Doctor: crear consulta, agregar servicio de enfermería desde catálogo, **Imprimir Receta**, entrar como enfermera y ver **una** orden con el servicio.
- Doctor: escribir el servicio de enfermería a mano sin seleccionar catálogo → la orden se genera igual (resolución por catálogo) y no se muestra aviso.
- Doctor: servicio no enfermería → se prescribe en la receta, no se genera orden y no se muestra aviso.
- Enfermera: crear emergencia, agregar 2 servicios de enfermería + 1 de laboratorio, agregar consumibles, **Guardar**, verificar **una** orden con solo los 2 de enfermería.
- Repetir el flujo del cliente con dos consultas normales + una emergencia y comparar contra la base.
- Abrir una consulta sin receta → **no** aparece “Error al obtener la receta”.
- Simular un 422 de receta → mensaje de validación claro.

Pruebas manuales de regresión:

- Receta médica sigue generando PDF y UUID.
- El estatus de la consulta (`abierta`, `enfermeria`, `completada`) sigue siendo correcto.
- El listado de órdenes muestra folio, servicios, doctor, paciente y estado.
- Los duplicados históricos siguen visibles sin que la migración falle.

### Fase 10 — Migración y despliegue

1. Migración aditiva de `tipo_consulta_origen` (default `consulta`); no requiere limpieza de datos.
2. No ejecutar limpieza de duplicados ni índice único en esta entrega.
3. Desplegar backend y frontend juntos; el backend debe tolerar el frontend anterior durante la ventana de despliegue.
4. Reconstruir y validar en Docker (`docker compose up --build -d`, migraciones y seeds en una base desechable).
5. Monitorear logs de sincronización y errores 422/500 de `ordenes-clinicas` durante las primeras 48 horas.
6. Plan de rollback: la migración es aditiva; el rollback puede dejar la columna sin uso sin romper el sistema.

---

## 8. Decisiones confirmadas

1. **Solo enfermería genera orden.** Los demás servicios se prescriben en la receta y no generan orden; no se muestra aviso.
2. **Una sola orden por consulta, con varios servicios.**
3. **Consulta normal:** la orden se genera al imprimir la receta. Guardar no la genera.
4. **Emergencia:** la orden también se genera al guardar, porque no hay impresión. Se debe persistir el origen de la consulta.
5. **Duplicados históricos:** se dejan como están por ahora; no se limpian en esta entrega.
6. **Selector de doctor:** se queda y permite elegir otro doctor; se preselecciona al doctor logueado si existe, si no, el primero.

Pendiente único para implementar: aprobación de este documento y del alcance de la fase 10 (sin limpieza de históricos).

---

## 9. Criterios de aceptación

La verificación detallada y el registro de evidencia se realizan con los casos B y F de [`agent/tests/`](../tests/README.md).

- [ ] El doctor agrega un servicio de enfermería y presiona **Imprimir Receta Médica**; la enfermera ve **una** orden con todos los servicios de enfermería de esa consulta.
- [ ] “Guardar Datos de Consulta” **no** genera orden en consulta normal.
- [ ] En emergencia, “Guardar Datos de Consulta” genera/actualiza **una** orden con los servicios de enfermería.
- [ ] Un servicio de enfermería capturado a mano (sin seleccionar sugerencia) genera la orden si se resuelve contra el catálogo; si no se resuelve, se prescribe sin orden y sin aviso.
- [ ] Un servicio que no es de enfermería no entra en la orden (ni en normal ni en emergencia) y no muestra aviso.
- [ ] El doctor imprime dos veces o guarda dos veces; existe **una sola** orden activa para la consulta.
- [ ] Dos guardados/impresiones concurrentes no crean órdenes duplicadas ni folios repetidos.
- [ ] Si la orden falla, la consulta no queda terminada y el doctor puede reintentar.
- [ ] Al reimprimir una consulta terminada sin orden, el sistema la repara de forma idempotente.
- [ ] La orden creada desde una consulta normal contiene **solo** los servicios de esa consulta.
- [ ] La orden creada desde una emergencia contiene **solo** los servicios de enfermería de esa emergencia.
- [ ] `tipo_consulta_origen` se persiste y se puede consultar.
- [ ] Abrir una consulta sin receta **no** muestra “Error al obtener la receta”.
- [ ] Un 422 de receta muestra el mensaje de validación real, no “Error al actualizar la consulta”.
- [ ] La receta médica, el PDF y el UUID siguen funcionando.
- [ ] El listado de órdenes de la enfermera muestra folio, servicios, doctor, paciente y estado.
- [ ] Los duplicados históricos no bloquean la migración ni el despliegue.

---

## 10. Anexo — Evidencia técnica

### 10.1 Consultas y órdenes en la base de prueba

```sql
SELECT id, estatus, servicios_medicos FROM consultas;
SELECT id, consulta_id, folio_orden, estado, servicios_solicitados FROM ordenes_clinicas;
```

Resultado relevante:

- Consulta 1: `estatus = enfermeria`, servicio `Curaciones` (`categoria = enfermeria`) → orden 1.
- Consulta 2 (emergencia): 2 servicios, uno con `categoria = null` → orden 2 (incluye el servicio no enfermería; hallazgo H2).
- Consulta 3: sin orden después de guardar; luego 2 órdenes duplicadas (3 y 4) por el `upsert` concurrente.
- Consulta 4: servicio `Toma de Signos` con `categoria = null`, guardada con “Consulta actualizada correctamente” → **sin orden**.

### 10.2 Peticiones observadas

- `PUT /api/consultas/undefined` → 404 cuando `ValidaConsulta()` devuelve `false` (signos vitales inválidos o render incompleto).
- `POST /api/receta-medica` → 422 cuando faltan `telefono_doctor` o `diagnostico`; el mensaje que ve el usuario es “Error al actualizar la consulta”.
- `GET /api/receta-medica/consulta/{id}` → 404 `{"message":"Receta no encontrada"}` cuando no hay receta; el frontend muestra “Error al obtener la receta”.
- `GET /api/ordenes-clinicas?consulta_id=X` → 200 con `data: []` antes de la primera orden; es la base del `upsert`.
- `POST /api/consultas/emergencia` envía `tipo_consulta_origen: "emergencia"`, pero el backend no lo guarda.

### 10.3 Archivos clave

| Archivo | Uso |
| --- | --- |
| `front/assets/js/app/consultas.js` | Alta/edición de consulta, servicios, receta, `upsert` de orden |
| `front/assets/js/app/orden-clinica.js` | `createOrdenClinicaPorConsulta`, listado y detalle de órdenes |
| `front/assets/js/app/recetas.js` | `getRecetaByConsultaId`, `processReceta`, descarga de PDF |
| `front/assets/js/app/nueva-consulta-emergencia-consumibles.js` | Paso 4 de emergencia, `ensureOrdenClinicaActiva` |
| `front/src/nueva-consulta.php` | UI de consulta normal |
| `front/src/nueva-consulta-emergencia.php` | UI del asistente de emergencia |
| `front/src/ordenes-clinicas.php` | Listado de órdenes (vista enfermera) |
| `backend/api-consulmdregister/app/Http/Controllers/OrdenClinicaController.php` | CRUD y folio de órdenes |
| `backend/api-consulmdregister/app/Http/Controllers/ConsultasController.php` | Alta/edición de consultas y origen |
| `backend/api-consulmdregister/app/Models/Consulta.php` | `$fillable` y casts; falta `tipo_consulta_origen` |
| `backend/api-consulmdregister/app/Http/Controllers/RecetaMedicaController.php` | Receta por consulta (404 esperado) |
| `backend/api-consulmdregister/routes/api.php` | Gates de rutas |
| `backend/api-consulmdregister/database/migrations/2025_10_14_002204_add_table_ordenes_clinicas.php` | Esquema `NOT NULL` de `consulta_id`/`doctor_id` |

---

## 11. Registro de implementación (2026-12-05)

### Backend

- Migración `2026_12_05_000000_add_tipo_consulta_origen_to_consultas_table.php`: agrega `tipo_consulta_origen` (`consulta`/`emergencia`, default `consulta`) e índice.
- `app/Models/Consulta.php`: `tipo_consulta_origen` en `$fillable`.
- `app/Http/Controllers/ConsultasController.php`: persiste `consulta`/`emergencia`; el cálculo de horario usa `create_at ?: fecha_consulta`.
- `app/Http/Controllers/OrdenClinicaController.php`:
  - `consulta_id` y `doctor_id` obligatorios (422, no 500).
  - Filtra servicios de enfermería con normalización de acentos/mayúsculas y validación contra el catálogo.
  - `store()` es idempotente por consulta: transacción, `lockForUpdate()` sobre la consulta, actualización de la orden activa o creación de una nueva.
  - Si no hay orden activa pero existe una cerrada, reutiliza la más reciente sin reabrirla ni modificarla (evita duplicados al reimprimir); conserva `en_proceso` y `atencion_usuario_id` cuando la petición no los cambia.
  - Folio asignado dentro de la misma transacción con lock sobre `configuracion_sistema`.
  - `update()` también filtra servicios de enfermería.

### Frontend

- `front/assets/js/app/consultas.js`:
  - Resolución de servicios contra el catálogo (incluye nombres parciales únicos) y filtro `enfermeria`.
  - La receta se resuelve primero; si falla, no se crea la orden. Después se crea/actualiza la orden y hasta el final se cierra la consulta. Si la orden falla, la consulta no se marca como terminada.
  - Reutiliza la receta existente y repara la orden al reimprimir una consulta ya terminada.
  - En emergencia, sincroniza la orden al guardar.
  - Guarda de `historial_medico` vacío, preselección del doctor logueado y guards para signos vitales inválidos.
- `front/assets/js/app/recetas.js`: los errores llevan `status` y `responseData`; el 404 se trata como “sin receta”.
- `front/assets/js/app/nueva-consulta-emergencia-consumibles.js`: serialización asíncrona y solo servicios de enfermería.
- `front/partials/vendor-scripts.php`: `dashboard.js` ya no se carga en `nueva-consulta.php`.
- `front/partials/sidebar.php`: corrige la clave del menú de órdenes.

### Infraestructura y documentación

- `.gitattributes`: `deploy/*.sh` con LF para que el entrypoint funcione en Docker.
- `agent/tests/`: guías de aceptación, fixtures y colección HTTP.
- `agent/README.md`: agrega `tests/`.

### Validación realizada (matriz B/F)

Ejecución completa del 2026-12-05 en Docker Compose (`http://localhost:8090`), base limpia + `DatabaseSeeder` + `aceptacion-seed.sql`:

- **21 PASS, 1 N/A, 0 FAIL.** El detalle y la evidencia están en [`agent/tests/README.md`](../tests/README.md#tabla-de-registro--ejecución-2026-12-05).
- B1-B12: persistencia, idempotencia, filtro enfermería, validaciones, lectura de enfermería, concurrencia (200+201, una orden), origen, 404/422 de receta, migración de históricos y folios únicos. B10 es N/A porque no se agregó `/finalizar`; se cubre con F5.
- F1-F10: consulta normal, servicio manual, servicio no enfermería, reimpresión, emergencia con consumible, emergencia sin enfermería, aviso falso de receta, 422 de receta, paciente sin historial y selector de doctor.
- **Producción** (`https://crclinik.juritecnologias.com`, deploy `47561061772`): misma matriz, **21 PASS, 1 N/A, 0 FAIL**, con paciente sintético `PACIENTE PRUEBA ACEPTACION` (id 15). Detalle en la sección “Validación adicional en producción” de [`agent/tests/README.md`](../tests/README.md#validación-adicional-en-producción--2026-12-05).
- **Re-ejecución post-merge** (deploy `47563914824`, head `9c22202` con `main` `3a3169d`): **21 PASS, 1 N/A, 0 FAIL**; consultas 75-85 y órdenes 29-33. `/pacientes/buscar` quedó resuelto (200).
- **Laragon** se usó además para validar el flujo de reimpresión y la reparación de la orden.
- Incidencias de la ejecución (no de la app): límite de 60 req/min que obligó a reintentar F3/F4/F5/F10; B9 se reejecutó con body UTF-8 sin BOM.

### Observaciones del entorno de producción

- `GET /api/pacientes/buscar?nombre=...` respondió 404 en el primer deploy (ruta capturada por `/pacientes/{id}`); **quedó resuelto tras el redeploy** `47563914824` (200).
- El workflow de deploy escribe `APP_DEBUG=true` en producción; debe cambiarse a `false`.
- La migración `tipo_consulta_origen` fue aplicada manualmente; el workflow de FTP no ejecuta migraciones.

### Pendiente

- Matriz B1-B12 y F1-F10 ejecutada y firmada por Marco A. Cantu Gea el 2026-12-05 (21 PASS, 1 N/A, 0 FAIL).
- Revisar el diff, hacer commit y abrir el PR.

---

## 12. Siguiente paso

1. Ejecutar los casos B y F de [`agent/tests/`](../tests/README.md) sobre la base desechable y registrar el resultado.
2. Revisar el diff de la rama `fix/revision-ordenes-clinicas-emergencia`.
3. Hacer commit y abrir el PR.
4. Mantener este plan y las guías de pruebas indexados según `agent/tools/markdown-approval-and-indexing.md`.
