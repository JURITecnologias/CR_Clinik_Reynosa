-- Datos sintéticos para las pruebas de aceptación del módulo de inventario
-- (donativos de medicamentos + consumibles).
--
-- Requiere: migraciones y DatabaseSeeder ejecutados (roles, permisos, usuarios,
-- servicios, medicamentos base, categorías y folios).
-- Uso: base desechable / staging. NO ejecutar en producción.
-- No contiene datos reales ni credenciales.
--
-- Es idempotente: se puede ejecutar dos veces seguidas. Al final imprime los IDs
-- que las pruebas necesitan.

SET @now = NOW();

-- ---------------------------------------------------------------------------
-- 1. Usuario de Caja (rol creado por la migración 2026_12_03_000007)
-- ---------------------------------------------------------------------------
SET @caja_role_id = (SELECT id FROM roles WHERE name = 'Caja' LIMIT 1);

INSERT INTO users (name, email, password, created_at, updated_at)
SELECT 'cajaUser', 'caja@example.com', password, @now, @now
FROM users
WHERE email = 'admin@example.com'
  AND NOT EXISTS (SELECT 1 FROM users WHERE email = 'caja@example.com')
LIMIT 1;

SET @admin_password = (SELECT password FROM users WHERE email = 'admin@example.com' LIMIT 1);

UPDATE users
SET password = @admin_password
WHERE email = 'caja@example.com';

SET @caja_user_id = (SELECT id FROM users WHERE email = 'caja@example.com' LIMIT 1);

INSERT INTO role_user (user_id, role_id, created_at, updated_at)
SELECT @caja_user_id, @caja_role_id, @now, @now
WHERE @caja_user_id IS NOT NULL
  AND @caja_role_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM role_user WHERE user_id = @caja_user_id AND role_id = @caja_role_id
  );

-- ---------------------------------------------------------------------------
-- 2. Donante
-- ---------------------------------------------------------------------------
INSERT INTO donantes (uuid, tipo, nombre, rfc, telefono, contacto, notas, es_activo, created_at, updated_at)
SELECT UUID(), 'EMPRESA', 'DONANTE ACEPTACION INVENTARIO', 'DON010101XXX', '8991112233',
       'Lic. Prueba', 'Fixture de aceptación de inventario', 1, @now, @now
WHERE NOT EXISTS (SELECT 1 FROM donantes WHERE nombre = 'DONANTE ACEPTACION INVENTARIO' AND deleted_at IS NULL);

SET @donante_id = (SELECT id FROM donantes WHERE nombre = 'DONANTE ACEPTACION INVENTARIO' AND deleted_at IS NULL LIMIT 1);

-- ---------------------------------------------------------------------------
-- 3. Medicamentos del catálogo
-- ---------------------------------------------------------------------------
INSERT INTO medicamentos (nombre, nombre_generico, presentacion, unidad, piezas_por_unidad, costo_referencia, controlado, created_at, updated_at)
SELECT 'PARACETAMOL 500 MG ACEPTACION', 'Paracetamol', 'Caja con 10 tabletas', 'tableta', 10, 35.50, 0, @now, @now
WHERE NOT EXISTS (SELECT 1 FROM medicamentos WHERE nombre = 'PARACETAMOL 500 MG ACEPTACION' AND deleted_at IS NULL);

INSERT INTO medicamentos (nombre, nombre_generico, presentacion, unidad, piezas_por_unidad, costo_referencia, controlado, created_at, updated_at)
SELECT 'AMOXICILINA 500 MG ACEPTACION', 'Amoxicilina', 'Caja con 12 cápsulas', 'cápsula', 12, 96.00, 0, @now, @now
WHERE NOT EXISTS (SELECT 1 FROM medicamentos WHERE nombre = 'AMOXICILINA 500 MG ACEPTACION' AND deleted_at IS NULL);

INSERT INTO medicamentos (nombre, nombre_generico, presentacion, unidad, piezas_por_unidad, costo_referencia, controlado, created_at, updated_at)
SELECT 'CLONAZEPAM 2 MG ACEPTACION', 'Clonazepam', 'Caja con 30 tabletas', 'tableta', 30, 210.00, 1, @now, @now
WHERE NOT EXISTS (SELECT 1 FROM medicamentos WHERE nombre = 'CLONAZEPAM 2 MG ACEPTACION' AND deleted_at IS NULL);

INSERT INTO medicamentos (nombre, nombre_generico, presentacion, unidad, piezas_por_unidad, costo_referencia, controlado, created_at, updated_at)
SELECT 'SIN PIEZAS ACEPTACION', 'Prueba', 'Frasco', 'frasco', NULL, NULL, 0, @now, @now
WHERE NOT EXISTS (SELECT 1 FROM medicamentos WHERE nombre = 'SIN PIEZAS ACEPTACION' AND deleted_at IS NULL);

SET @med_paracetamol = (SELECT id FROM medicamentos WHERE nombre = 'PARACETAMOL 500 MG ACEPTACION' AND deleted_at IS NULL LIMIT 1);
SET @med_amoxicilina = (SELECT id FROM medicamentos WHERE nombre = 'AMOXICILINA 500 MG ACEPTACION' AND deleted_at IS NULL LIMIT 1);
SET @med_clonazepam  = (SELECT id FROM medicamentos WHERE nombre = 'CLONAZEPAM 2 MG ACEPTACION' AND deleted_at IS NULL LIMIT 1);
SET @med_sin_piezas  = (SELECT id FROM medicamentos WHERE nombre = 'SIN PIEZAS ACEPTACION' AND deleted_at IS NULL LIMIT 1);

-- ---------------------------------------------------------------------------
-- 4. Consumibles y kit
-- ---------------------------------------------------------------------------
INSERT INTO consumibles (codigo_interno, nombre, unidad_medida, stock_actual, stock_minimo,
                         precio_unitario_promedio, costo_unitario_promedio, uuid, created_at, updated_at)
SELECT 'ACE-GASA-01', 'GASAS 10X10 ACEPTACION', 'pieza', 100, 10, 2.50, 1.80, UUID(), @now, @now
WHERE NOT EXISTS (SELECT 1 FROM consumibles WHERE codigo_interno = 'ACE-GASA-01' AND deleted_at IS NULL);

INSERT INTO consumibles (codigo_interno, nombre, unidad_medida, stock_actual, stock_minimo,
                         precio_unitario_promedio, costo_unitario_promedio, uuid, created_at, updated_at)
SELECT 'ACE-JER-01', 'JERINGA 5ML ACEPTACION', 'pieza', 60, 10, 3.00, 2.10, UUID(), @now, @now
WHERE NOT EXISTS (SELECT 1 FROM consumibles WHERE codigo_interno = 'ACE-JER-01' AND deleted_at IS NULL);

INSERT INTO consumibles (codigo_interno, nombre, unidad_medida, stock_actual, stock_minimo,
                         precio_unitario_promedio, costo_unitario_promedio, uuid, created_at, updated_at)
SELECT 'ACE-ALC-01', 'ALCOHOL 500ML ACEPTACION', 'pieza', 25, 5, 15.00, 11.00, UUID(), @now, @now
WHERE NOT EXISTS (SELECT 1 FROM consumibles WHERE codigo_interno = 'ACE-ALC-01' AND deleted_at IS NULL);

SET @con_gasas   = (SELECT id FROM consumibles WHERE codigo_interno = 'ACE-GASA-01' AND deleted_at IS NULL LIMIT 1);
SET @con_jeringa = (SELECT id FROM consumibles WHERE codigo_interno = 'ACE-JER-01' AND deleted_at IS NULL LIMIT 1);
SET @con_alcohol = (SELECT id FROM consumibles WHERE codigo_interno = 'ACE-ALC-01' AND deleted_at IS NULL LIMIT 1);

INSERT INTO kits_predefinidos (nombre, descripcion, es_activo, uuid, created_at, updated_at)
SELECT 'KIT CURACION ACEPTACION', '3 gasas + 1 jeringa', 1, UUID(), @now, @now
WHERE NOT EXISTS (SELECT 1 FROM kits_predefinidos WHERE nombre = 'KIT CURACION ACEPTACION' AND deleted_at IS NULL);

SET @kit_id = (SELECT id FROM kits_predefinidos WHERE nombre = 'KIT CURACION ACEPTACION' AND deleted_at IS NULL LIMIT 1);

DELETE FROM kits_consumibles WHERE kit_id = @kit_id;
INSERT INTO kits_consumibles (kit_id, consumible_id, cantidad, created_at, updated_at)
VALUES (@kit_id, @con_gasas, 3, @now, @now), (@kit_id, @con_jeringa, 1, @now, @now);

-- ---------------------------------------------------------------------------
-- 5. Doctor, paciente, consulta y receta
-- ---------------------------------------------------------------------------
SET @admin_user_id = (SELECT id FROM users WHERE email = 'admin@example.com' LIMIT 1);

INSERT INTO informacion_doctor (uuid, user_id, nombre_completo, titulo, universidad,
                                cedula_profesional, telefono, telefono_personal, created_at, updated_at)
SELECT UUID(), @admin_user_id, 'Dr. Inventario Aceptación', 'Médico General', 'UAT',
       'ACE-INV-001', '8990000000', '8990000000', @now, @now
WHERE @admin_user_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM informacion_doctor WHERE user_id = @admin_user_id);

SET @doctor_id = (SELECT id FROM informacion_doctor WHERE user_id = @admin_user_id LIMIT 1);

INSERT INTO pacientes (nombre, apellido, sexo, fecha_nacimiento, telefono, curp, created_at, updated_at)
SELECT 'PACIENTE', 'INVENTARIO ACEPTACION', 'Masculino', '1990-01-01', '8990000009',
       'ACE900101HDFXXX09', @now, @now
WHERE NOT EXISTS (SELECT 1 FROM pacientes WHERE curp = 'ACE900101HDFXXX09' AND deleted_at IS NULL);

SET @paciente_id = (SELECT id FROM pacientes WHERE curp = 'ACE900101HDFXXX09' AND deleted_at IS NULL LIMIT 1);

INSERT INTO consultas (paciente_id, doctor_id, fecha_consulta, motivo_consulta, diagnostico, estatus, created_at, updated_at)
SELECT @paciente_id, @doctor_id, CURDATE(), 'Consulta de aceptación de inventario',
       'Paciente sintético para pruebas de inventario', 'completada', @now, @now
WHERE NOT EXISTS (
    SELECT 1 FROM consultas
    WHERE paciente_id = @paciente_id AND motivo_consulta = 'Consulta de aceptación de inventario'
);

SET @consulta_id = (SELECT id FROM consultas
                    WHERE paciente_id = @paciente_id AND motivo_consulta = 'Consulta de aceptación de inventario'
                    ORDER BY id LIMIT 1);

SET @receta_json = JSON_ARRAY(
    JSON_OBJECT('id', CAST(@med_paracetamol AS CHAR), 'nombre', 'PARACETAMOL 500 MG ACEPTACION',
                'dosis', '1 tableta', 'frecuencia', '8 hrs', 'duracion', '5 días'),
    JSON_OBJECT('id', 'f98f0e3c-6f4d-4400-8042-fe18023b9bd8', 'nombre', 'AMOXICILINA suspensión (texto libre)',
                'dosis', '5 ml', 'frecuencia', '8 hrs', 'duracion', '7 días'),
    JSON_OBJECT('id', CAST(@med_clonazepam AS CHAR), 'nombre', 'CLONAZEPAM 2 MG ACEPTACION',
                'dosis', '1 tableta', 'frecuencia', '24 hrs', 'duracion', '10 días')
);

INSERT INTO receta_medica (paciente_id, consulta_id, doctor_id, medicamentos, fecha_emision, fecha_consulta,
                           folio_receta, nombre_doctor, titulo_doctor, numero_cedula, telefono_doctor,
                           nombre_completo_paciente, fecha_nacimiento_paciente, edad_paciente,
                           diagnostico, uuid, created_at, updated_at)
SELECT @paciente_id, @consulta_id, @doctor_id, @receta_json, @now, @now,
       CONCAT('ACE-RX-', @consulta_id), 'Dr. Inventario Aceptación', 'Médico General', 'ACE-INV-001', '8990000000',
       'PACIENTE INVENTARIO ACEPTACION', '1990-01-01', '36',
       'Paciente sintético para pruebas de inventario', UUID(), @now, @now
WHERE NOT EXISTS (SELECT 1 FROM receta_medica WHERE consulta_id = @consulta_id);

SET @receta_id = (SELECT id FROM receta_medica WHERE consulta_id = @consulta_id ORDER BY id LIMIT 1);

-- ---------------------------------------------------------------------------
-- 6. Orden clínica con consumibles (para "Terminar orden" desde el navegador)
-- ---------------------------------------------------------------------------
INSERT INTO ordenes_clinicas (uuid, paciente_id, consulta_id, folio_orden, estado, servicios_solicitados,
                              doctor_id, fecha_orden, observaciones, user_id, created_at, updated_at)
SELECT UUID(), @paciente_id, @consulta_id, 900001, 'pendiente',
       JSON_ARRAY(JSON_OBJECT('id', 1, 'nombre', 'Curaciones', 'categoria', 'enfermeria', 'solicitud', 'Prueba de aceptación')),
       @doctor_id, CURDATE(), 'ORDEN ACEPTACION INVENTARIO', @admin_user_id, @now, @now
WHERE NOT EXISTS (SELECT 1 FROM ordenes_clinicas WHERE observaciones = 'ORDEN ACEPTACION INVENTARIO');

SET @orden_id = (SELECT id FROM ordenes_clinicas WHERE observaciones = 'ORDEN ACEPTACION INVENTARIO' ORDER BY id LIMIT 1);
SET @kit_linea_id = (SELECT id FROM kits_consumibles WHERE kit_id = @kit_id AND consumible_id = @con_gasas LIMIT 1);

DELETE FROM ordenes_clinicas_consumos WHERE orden_clinica_id = @orden_id;
INSERT INTO ordenes_clinicas_consumos (orden_clinica_id, consumible_id, kit_id, cantidad, user_id, created_at, updated_at)
VALUES
    (@orden_id, @con_gasas, NULL, 2, @admin_user_id, @now, @now),
    (@orden_id, NULL, @kit_linea_id, 1, @admin_user_id, @now, @now);

-- La orden queda pendiente y sin descuentos previos para poder repetir la prueba
UPDATE ordenes_clinicas SET estado = 'pendiente', updated_at = @now WHERE id = @orden_id;
DELETE FROM movimientos_consumos WHERE referencia_tipo = 'orden_clinica' AND referencia_id = @orden_id;

-- ---------------------------------------------------------------------------
-- 7. IDs para las pruebas
-- ---------------------------------------------------------------------------
SELECT
    @caja_user_id      AS caja_user_id,
    @admin_user_id     AS admin_user_id,
    @donante_id        AS donante_id,
    @med_paracetamol   AS med_paracetamol,
    @med_amoxicilina   AS med_amoxicilina,
    @med_clonazepam    AS med_clonazepam,
    @med_sin_piezas    AS med_sin_piezas,
    @con_gasas         AS con_gasas,
    @con_jeringa       AS con_jeringa,
    @con_alcohol       AS con_alcohol,
    @kit_id            AS kit_id,
    @paciente_id       AS paciente_id,
    @consulta_id       AS consulta_id,
    @receta_id         AS receta_id,
    @orden_id          AS orden_id;
