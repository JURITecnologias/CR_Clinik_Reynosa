# Pruebas de aceptación — Frontend (navegador)

**Estado:** aprobado (2026-12-05)
**Carpeta:** `agent/tests/`
**Documento relacionado:** [`../plans/ordenes-clinicas-emergencia-analisis.md`](../plans/ordenes-clinicas-emergencia-analisis.md)

Estas pruebas validan el flujo real del doctor y de la enfermera en el navegador. Se complementan con [`backend.md`](backend.md).

---

## 1. Preparación

**Preferencia de entorno:** usar **Docker**. Si Docker no está disponible en la máquina, usar **Laragon** como alternativa.

### 1.1 URLs

| Entorno | Frontend | API |
| --- | --- | --- |
| Docker | `http://localhost:8090/login.php` | `http://localhost:8090/bkend/public/api` |
| Laragon | `http://127.0.0.1:8001/login.php` | `http://127.0.0.1:8000/api` |

En Docker, la imagen no incluye la llave privada de la receta por seguridad. Antes de los escenarios que imprimen receta, inyectar una llave de prueba:

```powershell
docker compose exec -T app sh -c 'mkdir -p storage/app/keys'
docker compose cp backend/api-consulmdregister/storage/app/keys/private.pem app:/var/www/html/backend/api-consulmdregister/storage/app/keys/private.pem
docker compose cp backend/api-consulmdregister/storage/app/keys/public.pem app:/var/www/html/backend/api-consulmdregister/storage/app/keys/public.pem
```

No usar la llave de producción. Si se reconstruye la imagen, repetir la inyección.

En Docker, reconstruir la imagen desde la rama actual:

```powershell
docker compose up --build -d
```

### 1.2 Usuarios

Usar los usuarios de `UsersTableSeeder`:

| Rol | Email | Uso |
| --- | --- | --- |
| Doctor | `doctor@example.com` | Consulta normal, impresión de receta. |
| Enfermera | `enfermera@example.com` | Emergencia y listado de órdenes. |
| Admon | `admin@example.com` | Verificación de acceso y selector de doctor. |

La contraseña se lee del seeder y se usa solo en la sesión local.

### 1.3 Aislamiento de sesión

El frontend usa **cookies PHP** para la sesión y `sessionStorage` para el token/borrador. Las cookies se comparten entre pestañas del mismo navegador.

Para evitar que la sesión de la enfermera sobrescriba la del doctor (y viceversa):

- Usar **dos perfiles de navegador** o **una ventana de incógnito separada** por rol.
- O cerrar sesión y volver a entrar entre escenarios.
- Antes de cada escenario, abrir una pestaña nueva y limpiar `sessionStorage`:

```js
sessionStorage.clear();
```

### 1.4 Datos del fixture

Cargar [`fixtures/aceptacion-seed.sql`](fixtures/aceptacion-seed.sql) y anotar:

- `doctor_id` (doctor logueado).
- `doctor2_id` (segundo doctor).
- `paciente_id` (con historial).
- `paciente_sin_historial_id`.
- `consumible_id`.

### 1.5 Evidencia

Para cada escenario guardar:

- Captura de pantalla del estado final.
- Consola del navegador (errores y warnings).
- Peticiones de red relevantes (`/consultas`, `/ordenes-clinicas`, `/receta-medica`).
- Resultado SQL de la consulta de verificación.

---

## 2. Escenarios

### F1 — Doctor: consulta normal, servicio de enfermería, imprimir receta

**Objetivo:** al imprimir la receta se crea **una** orden con el servicio de enfermería y la enfermera la ve.

**Pasos:**

1. Entrar como doctor.
2. Ir a **Consultas** → **Nueva Consulta**.
3. Buscar y seleccionar el paciente del fixture.
4. Confirmar la creación de la consulta.
5. En la consulta, capturar signos vitales válidos (temperatura, frecuencia cardiaca, frecuencia respiratoria, saturación, presión arterial, peso, estatura).
6. En **Orden Clínica / Servicios Médicos**, escribir `Curaciones`, seleccionar la sugerencia **“Curaciones - Enfermeria”**, capturar una solicitud y presionar **+**.
7. Presionar **Imprimir Receta Médica**.
8. Esperar el PDF y el mensaje de éxito.
9. Entrar como enfermera (perfil/incógnito separado) y abrir **Órdenes Clínicas**.

**Esperado:**

- La consulta queda en estatus `enfermeria` o `completada`.
- Se descarga el PDF de la receta.
- Existe **una** orden para la consulta, con el servicio `Curaciones`.
- La enfermera ve la orden en el listado con folio, doctor, paciente y estado `Pendiente`.
- `GET /api/ordenes-clinicas?consulta_id={id}` devuelve **una** fila.

**Verificación SQL:**

```sql
SELECT COUNT(*) FROM ordenes_clinicas
WHERE consulta_id = @consulta_id AND estado IN ('pendiente','en_proceso');
-- Esperado: 1
```

---

### F2 — Doctor: servicio de enfermería escrito a mano

**Objetivo:** si el doctor escribe el nombre sin seleccionar la sugerencia, el sistema lo resuelve contra el catálogo y genera la orden.

**Pasos:**

1. Repetir F1, pero en el paso 6 escribir `Toma de Signos` y **no** seleccionar la sugerencia.
2. Capturar la solicitud y presionar **+**.
3. Verificar que el servicio se guardó con categoría `enfermeria` (consola o `sessionStorage`).
4. Imprimir la receta.
5. Verificar la orden en el listado de enfermería.

**Esperado:**

- La orden se crea correctamente.
- No aparece ningún aviso de “servicio no válido” ni de “no genera orden”.
- La orden contiene el servicio resuelto.

**Si el nombre no coincide con ningún servicio del catálogo:** se guarda como texto libre, no genera orden y **no** se muestra aviso. Esto es correcto.

---

### F3 — Doctor: servicio que no es de enfermería

**Objetivo:** un servicio médico/auxiliar se prescribe en la receta pero no genera orden, sin avisos.

**Pasos:**

1. Crear una consulta normal con signos vitales válidos.
2. Agregar `Rayos X` (o cualquier servicio que no sea de enfermería) con una solicitud.
3. Imprimir la receta.
4. Revisar el listado de órdenes de enfermería.

**Esperado:**

- La receta incluye el servicio.
- **No** se crea orden para esa consulta.
- No aparece ningún aviso adicional.
- La consulta puede quedar `completada` (sin pasar a `enfermeria`).

---

### F4 — Doctor: imprimir dos veces / reintentar

**Objetivo:** no se duplican órdenes y, si la orden falló en el primer intento, se repara al reimprimir.

**Pasos:**

1. Repetir F1.
2. Volver a presionar **Imprimir Receta Médica**.
3. Si la implementación lo permite, simular un fallo de red en la primera creación de la orden y reimprimir.
4. Revisar la base y el listado.

**Esperado:**

- Sigue existiendo **una** orden activa.
- El segundo intento actualiza la orden o la repara; no crea otra.
- El PDF se descarga correctamente.

**Verificación SQL:**

```sql
SELECT COUNT(*) FROM ordenes_clinicas
WHERE consulta_id = @consulta_id AND estado IN ('pendiente','en_proceso');
-- Esperado: 1
```

---

### F5 — Enfermera: emergencia, servicios de enfermería y guardar

**Objetivo:** en emergencia la orden se genera/actualiza al guardar, aunque no exista “Imprimir Receta”.

**Pasos:**

1. Entrar como enfermera.
2. Ir a **Consultas** → **Emergencia**.
3. Buscar y seleccionar el paciente del fixture.
4. Elegir el doctor y confirmar la creación de la emergencia.
5. En el asistente, capturar signos vitales válidos (paso 1).
6. En el paso 3, agregar:
   - `Curaciones` (enfermería).
   - `Toma de Tension Arterial` (enfermería).
   - `Rayos X` (no enfermería).
7. En el paso 4, agregar el consumible del fixture con cantidad 1.
8. Regresar al paso 2 y presionar **Guardar Datos de Consulta**.
9. Abrir **Órdenes Clínicas** y revisar la orden.

**Esperado:**

- Se crea **una** orden para la emergencia.
- La orden contiene **solo** `Curaciones` y `Toma de Tension Arterial`.
- El consumible queda asociado a la orden (`ordenes_clinicas_consumos`).
- No se crean órdenes duplicadas por el paso 3 y el paso 4.
- La orden aparece en el listado de enfermería.

**Verificación SQL:**

```sql
SELECT id, folio_orden, estado, servicios_solicitados
FROM ordenes_clinicas
WHERE consulta_id = @consulta_id;

SELECT COUNT(*) FROM ordenes_clinicas_consumos
WHERE orden_clinica_id = @orden_id;
```

---

### F6 — Enfermera: emergencia solo con servicios que no son de enfermería

**Objetivo:** no se crea orden y no se muestra aviso.

**Pasos:**

1. Crear una emergencia nueva.
2. Capturar signos vitales válidos.
3. Agregar solo `Rayos X` (no enfermería).
4. Guardar.

**Esperado:**

- **No** se crea orden.
- La emergencia se guarda correctamente con el servicio en `servicios_medicos`.
- No aparece ningún aviso de “no se genera orden”.

---

### F7 — Consulta sin receta: no debe aparecer el aviso falso

**Objetivo:** abrir una consulta que aún no tiene receta no muestra “Error al obtener la receta”.

**Pasos:**

1. Crear una consulta nueva (o abrir una en borrador).
2. No imprimir la receta.
3. Observar la pantalla y la consola.

**Esperado:**

- **No** aparece el aviso rojo “Error al obtener la receta. Por favor, intente nuevamente.”
- La consola puede registrar un mensaje informativo de “no existe receta todavía”.
- El botón **Imprimir Receta Médica** sigue disponible si hay servicios.
- `GET /api/receta-medica/consulta/{id}` responde `404`, pero el frontend lo trata como estado normal.

**Antes de la corrección:** el aviso aparece siempre. La prueba debe fallar antes y pasar después.

---

### F8 — Error real de receta: mensaje de validación claro

**Objetivo:** un `422` de receta muestra la causa real, no “Error al actualizar la consulta”.

**Preparación:** dejar al doctor sin `telefono` o dejar el diagnóstico vacío (según el escenario).

**Pasos:**

1. Crear una consulta con servicios y signos vitales.
2. Presionar **Imprimir Receta Médica**.
3. Observar el mensaje.

**Esperado:**

- El mensaje indica el campo faltante (por ejemplo, “Falta el teléfono del doctor” o “Falta el diagnóstico”).
- No se muestra un error genérico de “actualizar la consulta”.
- La consulta no queda marcada como terminada si la receta/orden falló.

---

### F9 — Paciente sin historial médico

**Objetivo:** la consulta carga completa aunque el paciente no tenga historial.

**Pasos:**

1. Crear una consulta para `paciente_sin_historial_id`.
2. Abrir la consulta.
3. Verificar motivo, diagnóstico, indicaciones y signos vitales.

**Esperado:**

- La página no lanza `TypeError`.
- Los campos se cargan completos.
- Se pueden agregar servicios y guardar.
- No aparece `PUT /api/consultas/undefined` en la red.

---

### F10 — Selector de doctor

**Objetivo:** se preselecciona el doctor logueado; se puede elegir otro.

**Pasos:**

1. Entrar como doctor (`doctor_info` existente) y abrir **Nueva Consulta**.
2. En el modal de confirmación, revisar el selector **Doctor asignado**.
3. Repetir con un usuario sin `doctor_info` (por ejemplo, Admon).

**Esperado:**

- Doctor: el selector muestra seleccionado al doctor logueado.
- Sin `doctor_info`: el selector muestra el primer doctor por defecto.
- El usuario puede cambiar la selección y la consulta se crea con el doctor elegido.
- El listado de órdenes muestra el doctor correcto.

---

## 3. Verificación de red y consola

En cada escenario revisar la pestaña **Network**:

| Petición | Esperado |
| --- | --- |
| `GET /api/consultas/{id}` | 200, con `servicios_medicos` y `tipo_consulta_origen`. |
| `PUT /api/consultas/{id}` | 200; nunca `/consultas/undefined`. |
| `GET /api/receta-medica/consulta/{id}` | 404 esperado si no hay receta; sin alerta visual. |
| `POST /api/receta-medica` | 200/201; si falla, 422 con `errors` y mensaje claro. |
| `POST /api/ordenes-clinicas` | 201 la primera vez; 200/201 la segunda, misma orden. |
| `GET /api/ordenes-clinicas?consulta_id=...` | 200, una sola orden activa. |
| `POST /api/ordenes-clinicas-consumos` | 200/201, asociado a la orden de la emergencia. |

En consola:

- Sin errores `TypeError` por `historial_medico`.
- Sin mensajes de “Error al actualizar la consulta” cuando el problema sea de receta/orden.
- Sin `GET /api/consultas/undefined`.

---

## 4. Automatización futura (opcional)

Cuando el equipo decida automatizar, se recomienda Playwright con un archivo por escenario:

```text
tests/e2e/
  doctor-orden-normal.spec.js
  doctor-servicio-manual.spec.js
  doctor-servicio-no-enfermeria.spec.js
  emergencia-guardar.spec.js
  receta-sin-receta.spec.js
  receta-validacion.spec.js
```

Lineamientos:

- Un `browserContext` aislado por rol (evita compartir cookies PHP).
- `page.addInitScript` para limpiar `sessionStorage` al inicio.
- Usar `data-testid` cuando se agregue; mientras tanto, los IDs existentes (`#frm_servicio_nombre`, `#frm_servicio_solicitud`, `#btn_imprimir_receta`, `#offcanvasRightEmergencia`, `#doctor_select`, `#step3-tab`).
- Interceptar `POST /api/ordenes-clinicas` para contar llamadas y validar el cuerpo.
- Limpiar la base o usar IDs de consulta únicos por ejecución.
- No incluir credenciales en el código; usar variables de entorno.

---

## 5. Resultado

Registrar en [`README.md`](README.md) la tabla de aceptación con:

- Escenario (F1-F10).
- Resultado (`PASS` / `FAIL` / `N/A`).
- Evidencia (captura, consola, red, SQL).
- Persona que ejecutó y fecha.
- Si falla: pasos para reproducir, comportamiento observado y esperado.
