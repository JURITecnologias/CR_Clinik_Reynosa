# Manual de usuario — Consultas, receta y órdenes clínicas

Manual HTML para personal médico y de enfermería del Sistema de Gestión Clínica.

## Archivos

| Archivo | Uso |
| --- | --- |
| `../front/manual/manual-consultas.html` | Manual final, autocontenido (imágenes embebidas). Es el archivo que se comparte y se despliega. |
| `template.html` | Fuente editable del manual. Usa marcadores `{{archivo.jpg}}` para las imágenes. |
| `img/` | Capturas de pantalla en JPEG. |
| `build.ps1` | Regenera `manual-consultas.html` a partir del template y las imágenes. |

## Cómo actualizar

1. Reemplaza o agrega capturas en `img/` conservando el nombre del archivo.
2. Edita el texto en `template.html`.
3. Ejecuta desde esta carpeta:

```powershell
powershell -ExecutionPolicy Bypass -File .\build.ps1
```

El script incrusta las imágenes en base64, escribe el resultado en `front/manual/manual-consultas.html` y falla si queda algún marcador sin reemplazar. El despliegue FTP sube `front/` completo a `public_html/`, por lo que el manual queda publicado en `/manual/manual-consultas.html` sin requerir sesión ni permisos.

## Alcance

- Acceso y roles.
- Consulta normal: paciente, historial, signos vitales, motivo, diagnóstico.
- Receta: dosis, duración y frecuencia; agregar/eliminar medicamentos.
- Servicios médicos: enfermería genera orden; otros solo van a la receta.
- Diferencia entre **Guardar Datos de Consulta** e **Imprimir Receta Médica**.
- Órdenes clínicas: listado, estados, atención, consumibles, finalizar/cancelar.
- Emergencias: asistente de 4 pasos y guardado.

## Seguridad

Las capturas se tomaron en un entorno de demostración con pacientes y doctores ficticios. No agregar capturas con datos reales de pacientes, credenciales, tokens ni llaves.
