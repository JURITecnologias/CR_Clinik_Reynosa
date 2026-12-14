# Manual de usuario — Inventario de medicamento donado

Manual HTML para Caja y administración. Se abre desde el menú lateral, sección **Manuales**.

## Archivos

| Archivo | Uso |
| --- | --- |
| `../../front/manual/manual-donativos.html` | Manual final, autocontenido (imágenes embebidas). Es el archivo que se despliega. |
| `template.html` | Fuente editable. Usa marcadores `{{archivo.jpg}}` para las imágenes. |
| `img/` | Capturas de pantalla en JPEG (1296×886). |
| `build.ps1` | Regenera `manual-donativos.html` a partir del template y las imágenes. |

## Cómo actualizar

1. Reemplaza o agrega capturas en `img/` conservando el nombre del archivo.
2. Edita el texto en `template.html`.
3. Ejecuta desde esta carpeta:

```powershell
powershell -ExecutionPolicy Bypass -File .\build.ps1
```

El script incrusta las imágenes en base64, escribe `front/manual/manual-donativos.html` y falla si queda algún marcador sin reemplazar. El despliegue FTP sube `front/` completo, por lo que el manual queda en `/manual/manual-donativos.html`.

## Alcance

- Conceptos (piezas, lote y caducidad, valor de referencia, nada se borra) y roles.
- Catálogo: piezas por presentación, costo de referencia, controlado, códigos de barras.
- Donantes.
- Entrada de donativo, incluida la captura de datos faltantes y la asociación de códigos nuevos.
- Existencias por lote y kardex.
- Salida con receta (equivalentes, ya entregado) y sin receta (beneficiario, controlados).
- Códigos de barras por pantalla.
- Movimientos y cancelación.
- Reporte mensual.

## Seguridad

Las capturas se tomaron en un entorno de demostración con pacientes, donantes y medicamentos ficticios. No agregar capturas con datos reales, credenciales, tokens ni llaves.
