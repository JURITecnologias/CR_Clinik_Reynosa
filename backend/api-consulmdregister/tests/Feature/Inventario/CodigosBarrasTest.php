<?php

namespace Tests\Feature\Inventario;

use App\Models\Donante;
use App\Models\Medicamento;
use App\Models\Permissions;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CodigosBarrasTest extends TestCase
{
    use RefreshDatabase;

    private User $caja;
    private User $admin;
    private User $enfermera;
    private Medicamento $paracetamol;
    private Medicamento $ibuprofeno;

    protected function setUp(): void
    {
        parent::setUp();

        $permisos = collect(['ver', 'escribir', 'modificar', 'borrar'])
            ->mapWithKeys(fn ($nombre) => [$nombre => Permissions::create(['name' => $nombre])]);

        $this->caja = $this->usuarioConRol('Caja', [$permisos['ver']->id, $permisos['escribir']->id]);
        $this->admin = $this->usuarioConRol('Admon', $permisos->pluck('id')->all());
        $this->enfermera = $this->usuarioConRol('Enfermera', [$permisos['ver']->id]);

        $this->paracetamol = Medicamento::create(['nombre' => 'PARACETAMOL 500 MG C/10', 'piezas_por_unidad' => 10]);
        $this->ibuprofeno = Medicamento::create(['nombre' => 'IBUPROFENO 400 MG C/20', 'piezas_por_unidad' => 20]);
    }

    public function test_caja_asocia_varios_codigos_y_el_escaneo_encuentra_el_medicamento(): void
    {
        $url = "/api/inventario/medicamentos/{$this->paracetamol->id}/codigos";

        $this->postJson($url, ['codigo' => " 7501234567890\n"], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('codigo', '7501234567890')
            ->assertJsonPath('user_id', $this->caja->id);
        // Otro laboratorio, mismo medicamento
        $this->postJson($url, ['codigo' => '7509876543210'], $this->como($this->caja))->assertCreated();
        // Repetir el mismo código no duplica
        $this->postJson($url, ['codigo' => '7501234567890'], $this->como($this->caja))->assertOk();

        $this->getJson('/api/inventario/codigos/7509876543210', $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('id', $this->paracetamol->id)
            ->assertJsonCount(2, 'codigos_barras');

        $this->getJson('/api/inventario/codigos/0000000000000', $this->como($this->caja))->assertNotFound();
    }

    public function test_un_codigo_no_puede_pertenecer_a_dos_medicamentos(): void
    {
        $this->postJson("/api/inventario/medicamentos/{$this->paracetamol->id}/codigos", ['codigo' => '7501234567890'], $this->como($this->caja))->assertCreated();

        $this->postJson("/api/inventario/medicamentos/{$this->ibuprofeno->id}/codigos", ['codigo' => '7501234567890'], $this->como($this->caja))
            ->assertStatus(409)
            ->assertJsonPath('medicamento_id', $this->paracetamol->id);

        $this->postJson("/api/inventario/medicamentos/{$this->ibuprofeno->id}/codigos", ['codigo' => '75 01'], $this->como($this->caja))
            ->assertStatus(422);
    }

    public function test_permisos_para_asociar_y_quitar_codigos(): void
    {
        $this->postJson("/api/inventario/medicamentos/{$this->paracetamol->id}/codigos", ['codigo' => '7501234567890'], $this->como($this->enfermera))->assertForbidden();

        $id = $this->postJson("/api/inventario/medicamentos/{$this->paracetamol->id}/codigos", ['codigo' => '7501234567890'], $this->como($this->caja))->json('id');

        $this->deleteJson("/api/inventario/codigos/{$id}", [], $this->como($this->caja))->assertForbidden();
        $this->deleteJson("/api/inventario/codigos/{$id}", [], $this->como($this->admin))->assertOk();
        $this->getJson('/api/inventario/codigos/7501234567890', $this->como($this->caja))->assertNotFound();
    }

    public function test_las_busquedas_existentes_aceptan_el_codigo(): void
    {
        $this->postJson("/api/inventario/medicamentos/{$this->ibuprofeno->id}/codigos", ['codigo' => '7501112223334'], $this->como($this->caja))->assertCreated();

        $this->getJson('/api/medicamentos/buscar?query=7501112223334', $this->como($this->caja))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $this->ibuprofeno->id);

        $this->getJson('/api/medicamentos?nombre=7501112223334', $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->ibuprofeno->id);

        $this->getJson("/api/medicamentos/{$this->ibuprofeno->id}", $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('codigos_barras.0.codigo', '7501112223334');

        // Existencias de donativos por código
        $donante = Donante::create(['uuid' => (string) Str::uuid(), 'tipo' => 'PERSONA', 'nombre' => 'Donante']);
        $this->postJson('/api/inventario/donativos/entradas', [
            'donante_id' => $donante->id,
            'renglones' => [['medicamento_id' => $this->ibuprofeno->id, 'unidad_captura' => 'UOM', 'cantidad' => 1, 'lote' => 'L1', 'fecha_caducidad' => now()->addYear()->toDateString()]],
        ], $this->como($this->caja))->assertCreated();

        $this->getJson('/api/inventario/existencias?buscar=7501112223334', $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.medicamento_id', $this->ibuprofeno->id);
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
}
