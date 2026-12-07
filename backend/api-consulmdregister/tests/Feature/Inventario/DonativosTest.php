<?php

namespace Tests\Feature\Inventario;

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

class DonativosTest extends TestCase
{
    use RefreshDatabase;

    private const ENTRADAS = '/api/inventario/donativos/entradas';
    private const SALIDAS = '/api/inventario/donativos/salidas';

    private User $caja;
    private User $admin;
    private User $enfermera;
    private Medicamento $paracetamol;
    private Medicamento $amoxicilina;

    protected function setUp(): void
    {
        parent::setUp();

        $permisos = collect(['ver', 'escribir', 'modificar', 'borrar'])
            ->mapWithKeys(fn ($nombre) => [$nombre => Permissions::create(['name' => $nombre])]);

        $this->caja = $this->usuarioConRol('Caja', $permisos->only(['ver', 'escribir'])->values());
        $this->admin = $this->usuarioConRol('Admon', $permisos->values());
        $this->enfermera = $this->usuarioConRol('Enfermera', $permisos->only(['ver'])->values());

        $this->paracetamol = Medicamento::create(['nombre' => 'PARACETAMOL 500 MG C/10', 'piezas_por_unidad' => 10, 'costo_referencia' => 35.50]);
        $this->amoxicilina = Medicamento::create(['nombre' => 'AMOXICILINA 500 MG C/12', 'piezas_por_unidad' => 12]);
    }

    public function test_entrada_en_uom_se_guarda_en_piezas_con_el_usuario_autenticado_como_responsable(): void
    {
        $otroUsuario = User::factory()->create();

        $this->postJson(self::ENTRADAS, [
            'user_id' => $otroUsuario->id,
            'renglones' => [
                ['medicamento_id' => $this->paracetamol->id, 'unidad_captura' => 'UOM', 'cantidad' => 3],
                ['medicamento_id' => $this->paracetamol->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 4],
            ],
        ], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('folio', 'ED-000001')
            ->assertJsonPath('origen', 'DONADO')
            ->assertJsonPath('user_id', $this->caja->id);

        $this->assertSame(34, $this->existencia($this->paracetamol, 'DONADO'));
        $this->assertDatabaseHas('inventario_movimientos', [
            'medicamento_id' => $this->paracetamol->id,
            'unidad_captura' => 'UOM',
            'cantidad_capturada' => 3,
            'cantidad_piezas' => 30,
            'existencia_anterior' => 0,
            'existencia_nueva' => 30,
            'valor_referencia' => 106.50,
            'user_id' => $this->caja->id,
        ]);
        $this->assertDatabaseHas('inventario_movimientos', [
            'unidad_captura' => 'PIEZA',
            'cantidad_piezas' => 4,
            'existencia_anterior' => 30,
            'existencia_nueva' => 34,
        ]);
    }

    public function test_salida_sin_existencia_responde_409_y_no_deja_rastro(): void
    {
        $this->postJson(self::SALIDAS, [
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 1]],
        ], $this->como($this->caja))
            ->assertStatus(409)
            ->assertJsonPath('disponible_piezas', 0)
            ->assertJsonPath('solicitado_piezas', 1);

        $this->assertDatabaseCount('inventario_operaciones', 0);
        $this->assertDatabaseCount('inventario_movimientos', 0);

        // El folio no se consumió: la siguiente salida válida es SD-000001
        $this->entrada($this->amoxicilina, 'PIEZA', 5);
        $this->postJson(self::SALIDAS, [
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 1]],
        ], $this->como($this->caja))->assertCreated()->assertJsonPath('folio', 'SD-000001');
    }

    public function test_salida_donativo_no_toma_existencia_comprada(): void
    {
        InventarioExistencia::create(['medicamento_id' => $this->amoxicilina->id, 'origen' => 'COMPRADO', 'cantidad_piezas' => 100]);

        $this->postJson(self::SALIDAS, [
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 1]],
        ], $this->como($this->caja))->assertStatus(409);

        $this->assertSame(100, $this->existencia($this->amoxicilina, 'COMPRADO'));
    }

    public function test_salida_con_consulta_descuenta_y_toma_el_paciente_de_la_consulta(): void
    {
        [$consultaId, $pacienteId] = $this->crearConsulta();
        $this->entrada($this->amoxicilina, 'UOM', 2);

        $this->postJson(self::SALIDAS, [
            'consulta_id' => $consultaId,
            'renglones' => [
                ['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'UOM', 'cantidad' => 1],
                ['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 3],
            ],
        ], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('consulta_id', $consultaId)
            ->assertJsonPath('paciente_id', $pacienteId);

        $this->assertSame(24 - 15, $this->existencia($this->amoxicilina, 'DONADO'));
    }

    public function test_salida_rechaza_paciente_que_no_corresponde_a_la_consulta(): void
    {
        [$consultaId] = $this->crearConsulta();
        $otroPaciente = DB::table('pacientes')->insertGetId(['nombre' => 'Otra', 'apellido' => 'Persona', 'created_at' => now()]);
        $this->entrada($this->amoxicilina, 'PIEZA', 5);

        $this->postJson(self::SALIDAS, [
            'consulta_id' => $consultaId,
            'paciente_id' => $otroPaciente,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 1]],
        ], $this->como($this->caja))->assertStatus(422);

        $this->assertSame(5, $this->existencia($this->amoxicilina, 'DONADO'));
    }

    public function test_cancelar_entrada_revierte_existencia_una_sola_vez(): void
    {
        $operacionId = $this->entrada($this->paracetamol, 'UOM', 2);

        $this->postJson("/api/inventario/operaciones/{$operacionId}/cancelar", ['motivo' => 'Se capturó dos veces'], $this->como($this->caja))
            ->assertForbidden();

        $this->postJson("/api/inventario/operaciones/{$operacionId}/cancelar", ['motivo' => 'Se capturó dos veces'], $this->como($this->admin))
            ->assertCreated()
            ->assertJsonPath('folio', 'CA-000001')
            ->assertJsonPath('operacion_cancelada_id', $operacionId)
            ->assertJsonPath('movimientos.0.cantidad_piezas', -20);

        $this->assertSame(0, $this->existencia($this->paracetamol, 'DONADO'));
        $this->assertDatabaseHas('inventario_operaciones', ['id' => $operacionId, 'estatus' => 'CANCELADA']);

        $this->postJson("/api/inventario/operaciones/{$operacionId}/cancelar", ['motivo' => 'Otra vez'], $this->como($this->admin))
            ->assertStatus(422);
        $this->assertSame(0, $this->existencia($this->paracetamol, 'DONADO'));
    }

    public function test_no_se_cancela_una_entrada_cuyas_piezas_ya_salieron(): void
    {
        $entradaId = $this->entrada($this->amoxicilina, 'PIEZA', 10);
        $this->postJson(self::SALIDAS, [
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 8]],
        ], $this->como($this->caja))->assertCreated();

        $this->postJson("/api/inventario/operaciones/{$entradaId}/cancelar", ['motivo' => 'Prueba de reversa'], $this->como($this->admin))
            ->assertStatus(409);

        $this->assertSame(2, $this->existencia($this->amoxicilina, 'DONADO'));
        $this->assertDatabaseHas('inventario_operaciones', ['id' => $entradaId, 'estatus' => 'APLICADA']);
    }

    public function test_enfermera_consulta_pero_no_registra(): void
    {
        $this->postJson(self::ENTRADAS, [
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 1]],
        ], $this->como($this->enfermera))->assertForbidden();

        $this->entrada($this->paracetamol, 'PIEZA', 34);

        $this->getJson('/api/inventario/existencias', $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('data.0.cantidad_piezas', 34)
            ->assertJsonPath('data.0.unidades_completas', 3)
            ->assertJsonPath('data.0.piezas_sueltas', 4);
    }

    public function test_reporte_mensual_solo_cuenta_operaciones_aplicadas(): void
    {
        $this->travelTo(Carbon::parse('2026-11-15 18:00:00', 'UTC'));

        $this->entrada($this->paracetamol, 'UOM', 2);
        $cancelada = $this->entrada($this->paracetamol, 'UOM', 5);
        $this->postJson("/api/inventario/operaciones/{$cancelada}/cancelar", ['motivo' => 'Captura duplicada'], $this->como($this->admin))->assertCreated();
        $this->postJson(self::SALIDAS, [
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 5]],
        ], $this->como($this->caja))->assertCreated();

        $this->getJson('/api/reports/donativos/mensual?anio=2026&mes=11', $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('totales.entradas_piezas', 20)
            ->assertJsonPath('totales.salidas_piezas', 5)
            ->assertJsonPath('totales.entradas_valor_referencia', 71)
            ->assertJsonPath('medicamentos.0.medicamento_id', $this->paracetamol->id);

        $this->getJson('/api/reports/donativos/mensual?anio=2026&mes=10', $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('totales.entradas_piezas', 0);
    }

    public function test_conciliar_detecta_existencia_modificada_fuera_del_servicio(): void
    {
        $this->entrada($this->paracetamol, 'UOM', 1);
        $this->artisan('inventario:conciliar')->assertExitCode(0);

        DB::table('inventario_existencias')->where('medicamento_id', $this->paracetamol->id)->update(['cantidad_piezas' => 999]);

        $this->artisan('inventario:conciliar')->assertExitCode(1);
    }

    private function usuarioConRol(string $rol, Collection $permisos): User
    {
        $role = Role::create(['name' => $rol]);
        $role->permissions()->attach($permisos->pluck('id'));

        $usuario = User::factory()->create(['name' => Str::lower($rol) . '_prueba']);
        $usuario->roles()->attach($role->id);

        return $usuario;
    }

    private function como(User $usuario): array
    {
        return ['Authorization' => 'Basic ' . base64_encode($usuario->name . ':password')];
    }

    private function entrada(Medicamento $medicamento, string $unidad, int $cantidad): int
    {
        return $this->postJson(self::ENTRADAS, [
            'renglones' => [['medicamento_id' => $medicamento->id, 'unidad_captura' => $unidad, 'cantidad' => $cantidad]],
        ], $this->como($this->caja))->assertCreated()->json('id');
    }

    private function existencia(Medicamento $medicamento, string $origen): int
    {
        return (int) InventarioExistencia::where('medicamento_id', $medicamento->id)->where('origen', $origen)->value('cantidad_piezas');
    }

    /** @return array{0: int, 1: int} [consulta_id, paciente_id] */
    private function crearConsulta(): array
    {
        $pacienteId = DB::table('pacientes')->insertGetId(['nombre' => 'Ana', 'apellido' => 'López', 'created_at' => now()]);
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
}
