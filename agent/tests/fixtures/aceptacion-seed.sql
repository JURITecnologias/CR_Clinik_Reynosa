-- Datos sintéticos para las pruebas de aceptación de órdenes clínicas.
-- Requiere: migraciones y DatabaseSeeder ejecutados (usuarios, roles, servicios y categorías).
-- Uso: base desechable / staging. NO ejecutar en producción.
-- No contiene datos reales de pacientes ni credenciales.

SET @now = NOW();

-- ---------------------------------------------------------------------------
-- 1. Doctor principal (usuario doctor@example.com)
-- ---------------------------------------------------------------------------
SET @doctor_user_id = (SELECT id FROM users WHERE email = 'doctor@example.com' LIMIT 1);

INSERT INTO informacion_doctor
    (user_id, uuid, nombre_completo, titulo, universidad, cedula_profesional,
     telefono, telefono_personal, created_at, updated_at)
SELECT
    @doctor_user_id, UUID(), 'Dr. Aceptación', 'Médico General', 'UAT', 'ACE-DOC-001',
    '8990000000', '8990000000', @now, @now
FROM DUAL
WHERE @doctor_user_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM informacion_doctor WHERE user_id = @doctor_user_id);

UPDATE informacion_doctor
SET telefono = COALESCE(NULLIF(telefono, ''), '8990000000'),
    telefono_personal = COALESCE(NULLIF(telefono_personal, ''), '8990000000')
WHERE user_id = @doctor_user_id;

SET @doctor_id = (SELECT id FROM informacion_doctor WHERE user_id = @doctor_user_id LIMIT 1);

-- ---------------------------------------------------------------------------
-- 2. Segundo doctor (para el selector de doctor)
-- ---------------------------------------------------------------------------
SET @admin_user_id = (SELECT id FROM users WHERE email = 'admin@example.com' LIMIT 1);

INSERT INTO informacion_doctor
    (user_id, uuid, nombre_completo, titulo, universidad, cedula_profesional,
     telefono, telefono_personal, created_at, updated_at)
SELECT
    @admin_user_id, UUID(), 'Dra. Alterna', 'Médico General', 'UAT', 'ACE-DOC-002',
    '8990000001', '8990000001', @now, @now
FROM DUAL
WHERE @admin_user_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM informacion_doctor WHERE user_id = @admin_user_id);

UPDATE informacion_doctor
SET telefono = COALESCE(NULLIF(telefono, ''), '8990000001'),
    telefono_personal = COALESCE(NULLIF(telefono_personal, ''), '8990000001')
WHERE user_id = @admin_user_id;

SET @doctor2_id = (SELECT id FROM informacion_doctor WHERE user_id = @admin_user_id LIMIT 1);

-- ---------------------------------------------------------------------------
-- 3. Paciente con historial médico
-- ---------------------------------------------------------------------------
INSERT INTO pacientes
    (nombre, apellido, sexo, fecha_nacimiento, telefono, curp, created_at, updated_at)
SELECT
    'Paciente', 'Aceptación', 'Masculino', '1990-05-10', '8990000000', 'ACE900510HDFXXX01', @now, @now
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM pacientes WHERE curp = 'ACE900510HDFXXX01');

SET @paciente_id = (SELECT id FROM pacientes WHERE curp = 'ACE900510HDFXXX01' LIMIT 1);

INSERT INTO pacientes_historial_medico
    (nombre_completo, fecha_nacimiento, sexo, paciente_id, created_at, updated_at)
SELECT
    'Paciente Aceptación', '1990-05-10', 'M', @paciente_id, @now, @now
FROM DUAL
WHERE @paciente_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM pacientes_historial_medico WHERE paciente_id = @paciente_id);

-- ---------------------------------------------------------------------------
-- 4. Paciente sin historial (regresión de renderConsultaPaciente)
-- ---------------------------------------------------------------------------
INSERT INTO pacientes
    (nombre, apellido, sexo, fecha_nacimiento, telefono, curp, created_at, updated_at)
SELECT
    'Paciente', 'Sin Historial', 'Femenino', '1985-03-15', '8990000001', 'ACE850315MDFXXX02', @now, @now
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM pacientes WHERE curp = 'ACE850315MDFXXX02');

SET @paciente_sin_historial_id = (SELECT id FROM pacientes WHERE curp = 'ACE850315MDFXXX02' LIMIT 1);

-- ---------------------------------------------------------------------------
-- 5. Horarios activos para ambos doctores (todos los días)
-- ---------------------------------------------------------------------------
CREATE TEMPORARY TABLE IF NOT EXISTS tmp_dias_aceptacion (
    dia VARCHAR(10) COLLATE utf8mb4_unicode_ci NOT NULL
);
DELETE FROM tmp_dias_aceptacion;
INSERT INTO tmp_dias_aceptacion (dia) VALUES
    ('lunes'), ('martes'), ('miercoles'), ('jueves'), ('viernes'), ('sabado'), ('domingo');

INSERT INTO horarios_doctores
    (doctor_id, dia_semana, hora_inicio, hora_fin, activo, created_at, updated_at)
SELECT
    d.id, t.dia, '00:00:00', '23:59:59', 1, @now, @now
FROM (SELECT @doctor_id AS id UNION ALL SELECT @doctor2_id AS id) d
CROSS JOIN tmp_dias_aceptacion t
WHERE d.id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM horarios_doctores h
      WHERE h.doctor_id = d.id AND h.dia_semana = t.dia
  );

-- ---------------------------------------------------------------------------
-- 6. Consumible de prueba (paso 4 de emergencia)
-- ---------------------------------------------------------------------------
SET @categoria_consumible_id = (
    SELECT id FROM categoria_consumibles WHERE nombre = 'Material de Curación' LIMIT 1
);

INSERT INTO consumibles
    (categoria_id, codigo_interno, nombre, descripcion, unidad_medida,
     stock_actual, stock_minimo, precio_unitario_promedio, costo_unitario_promedio,
     es_activo, uuid, created_at, updated_at)
SELECT
    @categoria_consumible_id, 'ACE-CONS-001', 'Gasas estériles de aceptación',
    'Consumible sintético para pruebas de aceptación', 'pieza',
    100, 10, 5.00, 3.00,
    1, UUID(), @now, @now
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM consumibles WHERE codigo_interno = 'ACE-CONS-001');

-- ---------------------------------------------------------------------------
-- 7. IDs para las pruebas
-- ---------------------------------------------------------------------------
SELECT
    @doctor_id                  AS doctor_id,
    @doctor2_id                 AS doctor2_id,
    @paciente_id                AS paciente_id,
    @paciente_sin_historial_id  AS paciente_sin_historial_id,
    (SELECT id FROM consumibles WHERE codigo_interno = 'ACE-CONS-001' LIMIT 1) AS consumible_id,
    @doctor_user_id             AS doctor_user_id;

-- IDs de servicios del catálogo (usar estos en las pruebas, no IDs fijos)
SELECT id, nombre, categoria
FROM servicios_medicos
WHERE nombre IN ('Curaciones', 'Toma de Tension Arterial', 'Rayos X')
ORDER BY nombre;
