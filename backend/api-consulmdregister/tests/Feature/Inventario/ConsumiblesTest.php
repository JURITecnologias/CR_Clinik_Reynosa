<?php

namespace Tests\Feature\Inventario;

use App\Models\Consumible;
use App\Models\Permissions;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

// Movimientos de consumibles (módulo de Marco) tras integrarlo con el inventario de donativos
class ConsumiblesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $enfermera;
    private Consumible $gasas;
    private Consumible $jeringas;

    protected function setUp(): void
    {
        parent::setUp();

        $permisos = collect(['ver', 'escribir', 'modificar', 'borrar'])
            ->mapWithKeys(fn ($nombre) => [$nombre => Permissions::create(['name' => $nombre])]);

        $this->admin = $this->usuarioConRol('Admon', $permisos->pluck('id')->all());
        $this->enfermera = $this->usuarioConRol('Enfermera', [$permisos['ver']->id]);

        $this->gasas = $this->consumible('GASAS 10X10', 50);
        $this->jeringas = $this->consumible('JERINGA 5ML', 20);
    }

    public function test_movimiento_registra_al_usuario_autenticado_y_valida_en_json(): void
    {
        $this->postJson("/api/consumibles/{$this->gasas->uuid}/movimientos", ['tipo_movimiento' => 'entrada', 'cantidad' => 10], $this->como($this->admin))
            ->assertCreated()
            ->assertJsonPath('user_id', $this->admin->id)
            ->assertJsonPath('cantidad_anterior', 50)
            ->assertJsonPath('cantidad_nueva', 60);

        $this->postJson("/api/consumibles/{$this->gasas->uuid}/movimientos", ['tipo_movimiento' => 'robo', 'cantidad' => 0], $this->como($this->admin))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tipo_movimiento', 'cantidad'], 'errors');
    }

    public function test_salida_mayor_al_stock_se_rechaza_sin_cambiar_el_stock(): void
    {
        $this->postJson("/api/consumibles/{$this->jeringas->uuid}/movimientos", ['tipo_movimiento' => 'salida', 'cantidad' => 21], $this->como($this->admin))
            ->assertStatus(422);

        $this->assertSame(20, (int) $this->jeringas->fresh()->stock_actual);
        $this->assertDatabaseCount('movimientos_consumos', 0);
    }

    public function test_aplicar_consumibles_de_una_orden_descuenta_una_sola_vez_incluyendo_kits(): void
    {
        $ordenId = $this->ordenConConsumos(gasasSueltas: 4, kits: 2);

        $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('ya_aplicada', false);

        // Gasas: 4 sueltas + 2 kits x 3 = 10; jeringas: 2 kits x 1 = 2
        $this->assertSame(40, (int) $this->gasas->fresh()->stock_actual);
        $this->assertSame(18, (int) $this->jeringas->fresh()->stock_actual);
        $this->assertDatabaseHas('movimientos_consumos', ['consumible_id' => $this->gasas->id, 'cantidad' => 10, 'user_id' => $this->enfermera->id, 'referencia_tipo' => 'orden_clinica', 'referencia_id' => $ordenId]);

        $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('ya_aplicada', true);

        $this->assertSame(40, (int) $this->gasas->fresh()->stock_actual);
        $this->assertDatabaseCount('movimientos_consumos', 2);
    }

    public function test_si_falta_stock_de_un_consumible_no_se_aplica_ninguno(): void
    {
        $ordenId = $this->ordenConConsumos(gasasSueltas: 4, kits: 25);

        $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
            ->assertStatus(422);

        $this->assertSame(50, (int) $this->gasas->fresh()->stock_actual);
        $this->assertSame(20, (int) $this->jeringas->fresh()->stock_actual);
        $this->assertDatabaseCount('movimientos_consumos', 0);
    }

    private function usuarioConRol(string $rol, array $permisos): User
    {
        $role = Role::firstOrCreate(['name' => $rol]);
        $role->permissions()->syncWithoutDetaching($permisos);
        $usuario = User::factory()->create(['name' => Str::lower($rol) . '_prueba']);
        $usuario->roles()->attach($role->id);

        return $usuario;
    }

    private function como(User $usuario): array
    {
        return ['Authorization' => 'Basic ' . base64_encode($usuario->name . ':password')];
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

    // Orden con gasas sueltas y kits que traen 3 gasas + 1 jeringa cada uno
    private function ordenConConsumos(int $gasasSueltas, int $kits): int
    {
        $pacienteId = DB::table('pacientes')->insertGetId(['nombre' => 'Ana', 'apellido' => 'López', 'created_at' => now()]);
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

        $kitId = DB::table('kits_predefinidos')->insertGetId(['nombre' => 'KIT CURACIÓN ' . Str::random(4), 'uuid' => (string) Str::uuid(), 'created_at' => now()]);
        $lineaKit = DB::table('kits_consumibles')->insertGetId(['kit_id' => $kitId, 'consumible_id' => $this->gasas->id, 'cantidad' => 3, 'created_at' => now()]);
        DB::table('kits_consumibles')->insert(['kit_id' => $kitId, 'consumible_id' => $this->jeringas->id, 'cantidad' => 1, 'created_at' => now()]);

        DB::table('ordenes_clinicas_consumos')->insert([
            ['orden_clinica_id' => $ordenId, 'consumible_id' => $this->gasas->id, 'kit_id' => null, 'cantidad' => $gasasSueltas, 'user_id' => $this->admin->id, 'created_at' => now()],
            ['orden_clinica_id' => $ordenId, 'consumible_id' => null, 'kit_id' => $lineaKit, 'cantidad' => $kits, 'user_id' => $this->admin->id, 'created_at' => now()],
        ]);

        return $ordenId;
    }
}
