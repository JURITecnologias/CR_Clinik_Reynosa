<?php

namespace Tests\Feature\Inventario;

use App\Models\Consumible;
use App\Models\KitPredefinido;
use App\Models\Permissions;
use App\Models\Role;
use App\Models\User;
use App\Services\InventarioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Documenta el comportamiento actual en los bordes que revisamos al integrar la rama.
 * Cada prueba describe un hueco conocido; si cambia el comportamiento esperado,
 * la prueba falla y hay que actualizarla junto con el código.
 *
 * Hallazgos abiertos (no bloquean la integración, pero conviene decidir):
 *  H-1  Kit dado de baja: sus consumibles no se descuentan y la orden puede cerrarse igual.
 *  H-2  Consumible dado de baja: aplicar la orden responde 404 y la orden no se puede cerrar.
 *  H-3  Orden sin consumibles: "aplicar" nunca queda marcada como aplicada.
 *  H-4  Salida de consumibles con modelo en memoria desactualizado: el servicio relee y bloquea
 *       el stock real (comportamiento correcto).
 */
class HallazgosInventarioTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $enfermera;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 12:00:00', 'America/Mexico_City'));

        $permisos = collect(['ver', 'escribir', 'modificar', 'borrar'])
            ->mapWithKeys(fn ($nombre) => [$nombre => Permissions::create(['name' => $nombre])]);

        $this->admin = $this->usuarioConRol('Admon', $permisos->values());
        $this->enfermera = $this->usuarioConRol('Enfermera', $permisos->only(['ver'])->values());
    }

    // H-1
    public function test_kit_dado_de_baja_no_descuenta_sus_consumibles(): void
    {
        $gasas = $this->consumible('GASAS', 50);
        $kit = KitPredefinido::create(['nombre' => 'KIT CURACIÓN', 'uuid' => (string) Str::uuid()]);
        DB::table('kits_consumibles')->insert(['kit_id' => $kit->id, 'consumible_id' => $gasas->id, 'cantidad' => 3, 'created_at' => now()]);

        $ordenId = $this->ordenConKit($kit->id, 2);
        $kit->delete(); // el kit se dio de baja después de usarse en la orden

        $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('ya_aplicada', false);

        // Hoy no se descuenta nada y la orden podría marcarse completada sin cargo al inventario
        $this->assertSame(50, (int) $gasas->fresh()->stock_actual);
        $this->assertSame(0, DB::table('movimientos_consumos')->count());
    }

    // H-2
    public function test_consumible_dado_de_baja_hace_fallar_la_salida_de_la_orden(): void
    {
        $gasas = $this->consumible('GASAS', 50);
        $ordenId = $this->ordenConConsumos([['consumible_id' => $gasas->id, 'cantidad' => 4]]);
        $gasas->delete();

        $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
            ->assertStatus(404);

        $this->assertSame(0, DB::table('movimientos_consumos')->count());
    }

    // H-3
    public function test_orden_sin_consumibles_nunca_queda_marcada_como_aplicada(): void
    {
        $ordenId = $this->ordenConConsumos([]);

        foreach ([1, 2] as $intento) {
            $this->patchJson("/api/ordenes-clinicas/{$ordenId}/consumibles/aplicar", [], $this->como($this->enfermera))
                ->assertOk()
                ->assertJsonPath('ya_aplicada', false);
        }

        $this->assertSame(0, DB::table('movimientos_consumos')->count());
    }

    // H-4: el servicio no confía en el modelo recibido
    public function test_salida_con_modelo_desactualizado_usa_el_stock_real(): void
    {
        $gasas = $this->consumible('GASAS', 20);
        $gasas->stock_actual = 999; // copia vieja en memoria

        $this->expectException(\App\Exceptions\Inventario\OperacionInvalidaException::class);

        app(InventarioService::class)->registrarMovimiento($gasas, 'salida', 50, ['user_id' => $this->admin->id]);
    }

    private function usuarioConRol(string $rol, Collection $permisos): User
    {
        $role = Role::firstOrCreate(['name' => $rol]);
        $role->permissions()->syncWithoutDetaching($permisos->pluck('id'));

        $usuario = User::factory()->create(['name' => Str::lower(str_replace(' ', '', $rol)) . '_hallazgo']);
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

    /** @param array<int, array{consumible_id: int, cantidad: int}> $renglones */
    private function ordenConConsumos(array $renglones): int
    {
        $ordenId = $this->ordenBase();

        foreach ($renglones as $renglon) {
            DB::table('ordenes_clinicas_consumos')->insert([
                'orden_clinica_id' => $ordenId, 'consumible_id' => $renglon['consumible_id'], 'kit_id' => null,
                'cantidad' => $renglon['cantidad'], 'user_id' => $this->admin->id, 'created_at' => now(),
            ]);
        }

        return $ordenId;
    }

    private function ordenConKit(int $kitId, int $cantidad): int
    {
        $ordenId = $this->ordenBase();
        $lineaKit = DB::table('kits_consumibles')->where('kit_id', $kitId)->value('id');

        DB::table('ordenes_clinicas_consumos')->insert([
            'orden_clinica_id' => $ordenId, 'consumible_id' => null, 'kit_id' => $lineaKit,
            'cantidad' => $cantidad, 'user_id' => $this->admin->id, 'created_at' => now(),
        ]);

        return $ordenId;
    }

    private function ordenBase(): int
    {
        $pacienteId = DB::table('pacientes')->insertGetId(['nombre' => 'Ana', 'apellido' => 'López', 'created_at' => now()]);
        $doctorId = DB::table('informacion_doctor')->insertGetId([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->admin->id, 'nombre_completo' => 'Dr. Prueba',
            'titulo' => 'Médico', 'universidad' => 'UAT', 'cedula_profesional' => 'CED-' . Str::random(6), 'created_at' => now(),
        ]);
        $consultaId = DB::table('consultas')->insertGetId(['paciente_id' => $pacienteId, 'doctor_id' => $doctorId, 'fecha_consulta' => now()->toDateString(), 'created_at' => now()]);

        return DB::table('ordenes_clinicas')->insertGetId([
            'uuid' => (string) Str::uuid(), 'paciente_id' => $pacienteId, 'consulta_id' => $consultaId, 'folio_orden' => random_int(1000, 9999),
            'estado' => 'pendiente', 'servicios_solicitados' => '[]', 'doctor_id' => $doctorId, 'fecha_orden' => now()->toDateString(),
            'user_id' => $this->admin->id, 'created_at' => now(),
        ]);
    }
}
