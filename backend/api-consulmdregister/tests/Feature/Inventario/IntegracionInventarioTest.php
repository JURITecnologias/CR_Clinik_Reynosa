<?php

namespace Tests\Feature\Inventario;

use App\Models\Consumible;
use App\Models\Donante;
use App\Models\InventarioExistencia;
use App\Models\Medicamento;
use App\Models\Permissions;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pruebas de integración del inventario (donativos + consumibles) que no cubren
 * DonativosTest / ConsumiblesTest: matriz de roles, zona horaria, vínculos
 * clínicos, folios, filtros y bordes del flujo de órdenes.
 *
 * Correr con:
 *   php artisan test --filter=IntegracionInventarioTest
 */
class IntegracionInventarioTest extends TestCase
{
    use RefreshDatabase;

    private const ENTRADAS = '/api/inventario/donativos/entradas';
    private const SALIDAS = '/api/inventario/donativos/salidas';

    private User $admin;
    private User $caja;
    private User $doctor;
    private User $enfermera;
    private Donante $donante;
    private Medicamento $paracetamol;
    private Medicamento $amoxicilina;

    protected function setUp(): void
    {
        parent::setUp();

        // "Hoy" en la clínica: 4 dic 2026, mediodía
        $this->travelTo(Carbon::parse('2026-12-04 12:00:00', 'America/Mexico_City'));

        $permisos = collect(['ver', 'escribir', 'modificar', 'borrar'])
            ->mapWithKeys(fn ($nombre) => [$nombre => Permissions::create(['name' => $nombre])]);

        $this->admin = $this->usuarioConRol('Admon', $permisos->values());
        $this->caja = $this->usuarioConRol('Caja', $permisos->only(['ver', 'escribir'])->values());
        $this->doctor = $this->usuarioConRol('Doctor', $permisos->values());
        $this->enfermera = $this->usuarioConRol('Enfermera', $permisos->only(['ver'])->values());

        $this->donante = Donante::create([
            'uuid' => (string) Str::uuid(),
            'tipo' => 'EMPRESA',
            'nombre' => 'Distribuidora del Norte',
        ]);

        $this->paracetamol = Medicamento::create([
            'nombre' => 'PARACETAMOL 500 MG C/10',
            'piezas_por_unidad' => 10,
            'costo_referencia' => 35.50,
        ]);
        $this->amoxicilina = Medicamento::create([
            'nombre' => 'AMOXICILINA 500 MG C/12',
            'piezas_por_unidad' => 12,
        ]);
    }

    // ---------- Autenticación y roles ----------

    public function test_sin_autenticacion_no_accede_al_inventario(): void
    {
        $this->getJson('/api/inventario/existencias')->assertStatus(401);
        $this->postJson(self::ENTRADAS, [])->assertStatus(401);
        $this->getJson('/api/movimientos-consumos')->assertStatus(401);
    }

    public function test_matriz_de_roles_del_modulo_de_donativos(): void
    {
        // Doctor y enfermera solo consultan
        foreach ([$this->doctor, $this->enfermera] as $lector) {
            $this->getJson('/api/inventario/existencias', $this->como($lector))->assertOk();
            $this->getJson('/api/inventario/operaciones', $this->como($lector))->assertOk();
            $this->getJson('/api/reports/donativos/mensual?anio=2026&mes=12', $this->como($lector))->assertOk();
            $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($this->paracetamol, 'PIEZA', 1), $this->como($lector))->assertForbidden();
        }

        // Caja registra entradas/salidas y donantes...
        $entradaId = $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($this->paracetamol, 'UOM', 2), $this->como($this->caja))
            ->assertCreated()->json('id');

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 1]],
        ], $this->como($this->caja))->assertCreated();

        $donanteId = $this->postJson('/api/inventario/donantes', ['tipo' => 'PERSONA', 'nombre' => 'Ana Donante'], $this->como($this->caja))
            ->assertCreated()->json('id');

        // Entrada independiente para probar la cancelación (la anterior ya tiene salidas)
        $porCancelar = $this->entrada($this->paracetamol, 'PIEZA', 3, 'CANCELAR', '2027-08-31');

        // ...pero no cancela ni elimina
        $this->postJson("/api/inventario/operaciones/{$porCancelar}/cancelar", ['motivo' => 'Prueba de permisos'], $this->como($this->caja))
            ->assertForbidden();
        $this->deleteJson("/api/inventario/donantes/{$donanteId}", [], $this->como($this->caja))->assertForbidden();
        $this->assertDatabaseHas('inventario_operaciones', ['id' => $entradaId, 'estatus' => 'APLICADA']);

        // Administración sí
        $this->postJson("/api/inventario/operaciones/{$porCancelar}/cancelar", ['motivo' => 'Prueba de permisos'], $this->como($this->admin))
            ->assertCreated();
        $this->deleteJson("/api/inventario/donantes/{$donanteId}", [], $this->como($this->admin))->assertOk();
    }

    public function test_caja_no_puede_capturar_movimientos_de_consumibles(): void
    {
        $gasas = $this->consumible('GASAS', 10);

        $this->postJson("/api/consumibles/{$gasas->uuid}/movimientos", ['tipo_movimiento' => 'entrada', 'cantidad' => 1], $this->como($this->caja))
            ->assertForbidden();

        $this->getJson('/api/movimientos-consumos', $this->como($this->caja))->assertOk();
    }

    public function test_actualizar_donante_no_responde_500(): void
    {
        // Regresión: 'sometimes|required' dentro de un arreglo de reglas producía
        // validateSometimes|required y un 500 en PUT /inventario/donantes/{id}.
        $donanteId = $this->postJson('/api/inventario/donantes', [
            'tipo' => 'PERSONA',
            'nombre' => 'Donante por actualizar',
        ], $this->como($this->caja))->assertCreated()->json('id');

        $this->putJson("/api/inventario/donantes/{$donanteId}", [
            'tipo' => 'INSTITUCION',
            'nombre' => 'Donante actualizado',
            'es_activo' => false,
        ], $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('tipo', 'INSTITUCION')
            ->assertJsonPath('es_activo', false);

        $this->putJson("/api/inventario/donantes/{$donanteId}", ['tipo' => 'OTRO'], $this->como($this->caja))
            ->assertStatus(422);
    }

    // ---------- Zona horaria (fix 7454411) ----------

    public function test_reporte_y_filtros_usan_la_fecha_local_de_la_clinica(): void
    {
        // 1 dic 2026 03:00 UTC = 30 nov 2026 21:00 en México: pertenece a noviembre
        $this->travelTo(Carbon::parse('2026-12-01 03:00:00', 'UTC'));

        $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($this->paracetamol, 'PIEZA', 10, 'L1', '2027-06-30'), $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('fecha_recepcion', '2026-11-30');

        $this->getJson('/api/reports/donativos/mensual?anio=2026&mes=11', $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('totales.entradas_piezas', 10);

        $this->getJson('/api/reports/donativos/mensual?anio=2026&mes=12', $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('totales.entradas_piezas', 0);

        $this->getJson('/api/inventario/operaciones?desde=2026-11-30&hasta=2026-11-30', $this->como($this->admin))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.folio', 'ED-000001');

        $this->getJson('/api/inventario/movimientos?desde=2026-11-30&hasta=2026-11-30', $this->como($this->admin))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ---------- Vínculos clínicos de la salida ----------

    public function test_salida_rechaza_receta_paciente_o_consulta_que_no_corresponden(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 20);

        [$consultaA, $pacienteA] = $this->crearConsulta('Rosa', 'Martínez');
        [$consultaB, $pacienteB] = $this->crearConsulta('Luis', 'Hernández');
        $recetaA = $this->crearReceta($consultaA, $pacienteA, [
            ['id' => (string) $this->amoxicilina->id, 'nombre' => 'AMOXICILINA 500 MG'],
        ]);

        // Paciente distinto al de la receta
        $this->postJson(self::SALIDAS, [
            'receta_medica_id' => $recetaA,
            'paciente_id' => $pacienteB,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1, 'receta_item_id' => (string) $this->amoxicilina->id]],
        ], $this->como($this->caja))->assertStatus(422);

        // Consulta distinta a la de la receta
        $this->postJson(self::SALIDAS, [
            'receta_medica_id' => $recetaA,
            'consulta_id' => $consultaB,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1, 'receta_item_id' => (string) $this->amoxicilina->id]],
        ], $this->como($this->caja))->assertStatus(422);

        // Renglón de receta en una salida sin receta
        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteA,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1, 'receta_item_id' => 'abc']],
        ], $this->como($this->caja))->assertStatus(422);

        $this->assertSame(20, $this->existencia($this->amoxicilina));
    }

    public function test_salida_no_acepta_un_lote_de_otro_medicamento(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 10);
        $this->entrada($this->paracetamol, 'PIEZA', 10);
        $loteAmoxicilina = InventarioExistencia::where('medicamento_id', $this->amoxicilina->id)->value('id');

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 1, 'existencia_id' => $loteAmoxicilina]],
        ], $this->como($this->caja))->assertStatus(422);

        $this->assertSame(10, $this->existencia($this->paracetamol));
    }

    public function test_salida_de_un_lote_elegido_sin_piezas_suficientes_no_toca_otros_lotes(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 5, 'PRONTO', '2027-01-31');
        $this->entrada($this->amoxicilina, 'PIEZA', 20, 'TARDE', '2027-06-30');
        $pronto = InventarioExistencia::where('lote', 'PRONTO')->value('id');

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 6, 'existencia_id' => $pronto]],
        ], $this->como($this->caja))
            ->assertStatus(409)
            ->assertJsonPath('disponible_piezas', 5);

        $this->assertSame(5, $this->existenciaLote($this->amoxicilina, 'PRONTO'));
        $this->assertSame(20, $this->existenciaLote($this->amoxicilina, 'TARDE'));
    }

    // ---------- Entradas y folios ----------

    public function test_entrada_es_todo_o_nada_y_no_consume_folio_si_falla(): void
    {
        $this->postJson(self::ENTRADAS, [
            'donante_id' => $this->donante->id,
            'renglones' => [
                ['medicamento_id' => $this->paracetamol->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 5, 'lote' => 'OK1', 'fecha_caducidad' => '2027-06-30'],
                ['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 5, 'lote' => 'VIEJO', 'fecha_caducidad' => '2026-12-03'],
            ],
        ], $this->como($this->caja))->assertStatus(422);

        $this->assertDatabaseCount('inventario_operaciones', 0);
        $this->assertDatabaseCount('inventario_existencias', 0);

        $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($this->paracetamol, 'PIEZA', 5), $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('folio', 'ED-000001');
    }

    public function test_folios_consecutivos_por_tipo_de_operacion(): void
    {
        $this->entrada($this->paracetamol, 'PIEZA', 5, 'A', '2027-06-30');
        $segunda = $this->entrada($this->paracetamol, 'PIEZA', 5, 'B', '2027-07-31');

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 2]],
        ], $this->como($this->caja))->assertCreated()->assertJsonPath('folio', 'SD-000001');

        $this->postJson("/api/inventario/operaciones/{$segunda}/cancelar", ['motivo' => 'Folio de prueba'], $this->como($this->admin))
            ->assertCreated()
            ->assertJsonPath('folio', 'CA-000001');
    }

    // ---------- Consumibles ----------

    public function test_ajuste_fija_el_stock_y_la_salida_exacta_deja_cero(): void
    {
        $gasas = $this->consumible('GASAS 10X10', 50);

        $this->postJson("/api/consumibles/{$gasas->uuid}/movimientos", ['tipo_movimiento' => 'ajuste', 'cantidad' => 7], $this->como($this->admin))
            ->assertCreated()
            ->assertJsonPath('cantidad_anterior', 50)
            ->assertJsonPath('cantidad_nueva', 7);

        $this->postJson("/api/consumibles/{$gasas->uuid}/movimientos", ['tipo_movimiento' => 'salida', 'cantidad' => 7], $this->como($this->admin))
            ->assertCreated()
            ->assertJsonPath('cantidad_nueva', 0);

        $this->postJson("/api/consumibles/{$gasas->uuid}/movimientos", ['tipo_movimiento' => 'salida', 'cantidad' => 1], $this->como($this->admin))
            ->assertStatus(422);

        $this->assertSame(0, (int) $gasas->fresh()->stock_actual);
    }

    public function test_movimiento_de_consumible_ignora_el_user_id_del_cuerpo(): void
    {
        $otro = User::factory()->create();
        $gasas = $this->consumible('GASAS', 10);

        $this->postJson("/api/consumibles/{$gasas->uuid}/movimientos", [
            'tipo_movimiento' => 'entrada',
            'cantidad' => 1,
            'user_id' => $otro->id,
        ], $this->como($this->admin))
            ->assertCreated()
            ->assertJsonPath('user_id', $this->admin->id);
    }

    public function test_movimiento_de_consumible_serializa_la_fecha_en_hora_de_mexico(): void
    {
        // 18:00 UTC = 12:00 en México
        $this->travelTo(Carbon::parse('2026-12-08 18:00:00', 'UTC'));
        $gasas = $this->consumible('GASAS', 10);

        $respuesta = $this->postJson("/api/consumibles/{$gasas->uuid}/movimientos", [
            'tipo_movimiento' => 'entrada',
            'cantidad' => 1,
        ], $this->como($this->admin))->assertCreated();

        $this->assertSame('2026-12-08 12:00:00', $respuesta->json('created_at'));
        $this->assertDatabaseHas('movimientos_consumos', ['id' => $respuesta->json('id'), 'created_at' => '2026-12-08 18:00:00']);
    }

    public function test_filtros_de_movimientos_de_consumibles_no_responden_500_con_fechas_invalidas(): void
    {
        $gasas = $this->consumible('GASAS', 10);
        $this->postJson("/api/consumibles/{$gasas->uuid}/movimientos", ['tipo_movimiento' => 'entrada', 'cantidad' => 1], $this->como($this->admin))
            ->assertCreated();

        $respuesta = $this->getJson('/api/movimientos-consumos?fecha_inicio=no-es-fecha&fecha_fin=zzz', $this->como($this->admin));
        $this->assertContains($respuesta->status(), [200, 422], 'Una fecha inválida debe responder 422, nunca 500.');

        $respuesta = $this->getJson("/api/consumibles/{$gasas->uuid}/movimientos?fecha_inicio=no-es-fecha", $this->como($this->admin));
        $this->assertContains($respuesta->status(), [200, 422], 'Una fecha inválida debe responder 422, nunca 500.');
    }

    public function test_aplicar_salida_de_una_orden_sin_consumibles_no_registra_movimientos(): void
    {
        $ordenId = $this->ordenConConsumos([]);

        $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('ya_aplicada', false);

        $this->assertDatabaseCount('movimientos_consumos', 0);
    }

    public function test_aplicar_salida_de_una_orden_inexistente_responde_404(): void
    {
        $this->patchJson('/api/ordenes-clinicas/999999/consumibles/aplicar', [], $this->como($this->enfermera))
            ->assertStatus(404);
    }

    public function test_aplicar_salida_agrupa_renglones_repetidos_del_mismo_consumible(): void
    {
        $gasas = $this->consumible('GASAS', 50);
        $ordenId = $this->ordenConConsumos([
            ['consumible_id' => $gasas->id, 'cantidad' => 3],
            ['consumible_id' => $gasas->id, 'cantidad' => 4],
        ]);

        $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
            ->assertOk();

        $this->assertSame(43, (int) $gasas->fresh()->stock_actual);
        $this->assertSame(1, DB::table('movimientos_consumos')->count());
        $this->assertDatabaseHas('movimientos_consumos', ['consumible_id' => $gasas->id, 'cantidad' => 7]);
    }

    // ---------- Catálogo ----------

    public function test_medicamento_dado_de_baja_conserva_existencia_y_permite_salida(): void
    {
        $this->entrada($this->paracetamol, 'PIEZA', 10);
        $this->paracetamol->delete();

        $this->getJson('/api/inventario/existencias', $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('data.0.medicamento.dado_de_baja', true);

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 4]],
        ], $this->como($this->caja))->assertCreated();

        $this->assertSame(6, $this->existencia($this->paracetamol));
    }

    // ---------- Ayudas ----------

    private function usuarioConRol(string $rol, Collection $permisos): User
    {
        $role = Role::firstOrCreate(['name' => $rol]);
        $role->permissions()->syncWithoutDetaching($permisos->pluck('id'));

        $usuario = User::factory()->create(['name' => Str::lower(str_replace(' ', '', $rol)) . '_prueba']);
        $usuario->roles()->attach($role->id);

        return $usuario;
    }

    private function como(User $usuario): array
    {
        return ['Authorization' => 'Basic ' . base64_encode($usuario->name . ':password')];
    }

    private function cuerpoEntrada(Medicamento $medicamento, string $unidad, int $cantidad, string $lote = 'L1', string $caducidad = '2027-06-30'): array
    {
        return [
            'donante_id' => $this->donante->id,
            'renglones' => [['medicamento_id' => $medicamento->id, 'unidad_captura' => $unidad, 'cantidad' => $cantidad, 'lote' => $lote, 'fecha_caducidad' => $caducidad]],
        ];
    }

    private function entrada(Medicamento $medicamento, string $unidad, int $cantidad, string $lote = 'L1', string $caducidad = '2027-06-30'): int
    {
        return $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($medicamento, $unidad, $cantidad, $lote, $caducidad), $this->como($this->caja))
            ->assertCreated()
            ->json('id');
    }

    private function existencia(Medicamento $medicamento): int
    {
        return (int) InventarioExistencia::where('medicamento_id', $medicamento->id)->where('origen', 'DONADO')->sum('cantidad_piezas');
    }

    private function existenciaLote(Medicamento $medicamento, string $lote): int
    {
        return (int) InventarioExistencia::where('medicamento_id', $medicamento->id)->where('origen', 'DONADO')->where('lote', $lote)->value('cantidad_piezas');
    }

    private function crearPaciente(string $nombre = 'Rosa', string $apellido = 'Martínez'): int
    {
        return DB::table('pacientes')->insertGetId(['nombre' => $nombre, 'apellido' => $apellido, 'created_at' => now()]);
    }

    /** @return array{0: int, 1: int} [consulta_id, paciente_id] */
    private function crearConsulta(string $nombre = 'Carlos', string $apellido = 'Mendoza'): array
    {
        $pacienteId = $this->crearPaciente($nombre, $apellido);
        $doctorId = DB::table('informacion_doctor')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->admin->id,
            'nombre_completo' => 'Dra. Prueba',
            'titulo' => 'Médico General',
            'universidad' => 'UNAM',
            'cedula_profesional' => 'CED-' . Str::random(8),
            'created_at' => now(),
        ]);
        $consultaId = DB::table('consultas')->insertGetId([
            'paciente_id' => $pacienteId,
            'doctor_id' => $doctorId,
            'fecha_consulta' => now()->toDateString(),
            'created_at' => now(),
        ]);

        return [$consultaId, $pacienteId];
    }

    private function crearReceta(int $consultaId, int $pacienteId, array $medicamentos): int
    {
        $doctorId = DB::table('consultas')->where('id', $consultaId)->value('doctor_id');

        return DB::table('receta_medica')->insertGetId([
            'paciente_id' => $pacienteId,
            'consulta_id' => $consultaId,
            'doctor_id' => $doctorId,
            'medicamentos' => json_encode($medicamentos),
            'fecha_emision' => now(),
            'fecha_consulta' => now(),
            'folio_receta' => 'RX-' . Str::random(6),
            'nombre_doctor' => 'Dra. Prueba',
            'titulo_doctor' => 'Médico General',
            'numero_cedula' => '123456',
            'telefono_doctor' => '5555555555',
            'nombre_completo_paciente' => 'Carlos Mendoza',
            'fecha_nacimiento_paciente' => '1968-05-10',
            'edad_paciente' => '58',
            'diagnostico' => 'Prueba',
            'uuid' => (string) Str::uuid(),
            'created_at' => now(),
        ]);
    }

    private function consumible(string $nombre, int $stock): Consumible
    {
        return Consumible::create([
            'codigo_interno' => Str::upper(Str::random(8)),
            'nombre' => $nombre,
            'unidad_medida' => 'pieza',
            'stock_actual' => $stock,
            'stock_minimo' => 0,
            'precio_unitario_promedio' => 0,
            'costo_unitario_promedio' => 0,
            'uuid' => (string) Str::uuid(),
        ]);
    }

    /**
     * @param  array<int, array{consumible_id: int, cantidad: int}>  $renglones
     */
    private function ordenConConsumos(array $renglones): int
    {
        $pacienteId = $this->crearPaciente('Ana', 'López');
        $doctorId = DB::table('informacion_doctor')->insertGetId([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->admin->id, 'nombre_completo' => 'Dr. Prueba',
            'titulo' => 'Médico', 'universidad' => 'UAT', 'cedula_profesional' => 'CED-' . Str::random(6), 'created_at' => now(),
        ]);
        $consultaId = DB::table('consultas')->insertGetId(['paciente_id' => $pacienteId, 'doctor_id' => $doctorId, 'fecha_consulta' => now()->toDateString(), 'created_at' => now()]);
        $ordenId = DB::table('ordenes_clinicas')->insertGetId([
            'uuid' => (string) Str::uuid(), 'paciente_id' => $pacienteId, 'consulta_id' => $consultaId, 'folio_orden' => random_int(1000, 9999),
            'estado' => 'pendiente', 'servicios_solicitados' => '[]', 'doctor_id' => $doctorId, 'fecha_orden' => now()->toDateString(),
            'user_id' => $this->admin->id, 'created_at' => now(),
        ]);

        foreach ($renglones as $renglon) {
            DB::table('ordenes_clinicas_consumos')->insert([
                'orden_clinica_id' => $ordenId,
                'consumible_id' => $renglon['consumible_id'],
                'kit_id' => null,
                'cantidad' => $renglon['cantidad'],
                'user_id' => $this->admin->id,
                'created_at' => now(),
            ]);
        }

        return $ordenId;
    }
}
