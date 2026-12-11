<?php

namespace Tests\Feature\Inventario;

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

class DonativosTest extends TestCase
{
    use RefreshDatabase;

    private const ENTRADAS = '/api/inventario/donativos/entradas';
    private const SALIDAS = '/api/inventario/donativos/salidas';

    private User $caja;
    private User $admin;
    private User $enfermera;
    private Donante $donante;
    private Medicamento $paracetamol;
    private Medicamento $amoxicilina;
    private Medicamento $clonazepam;
    private Medicamento $sinPiezas;

    protected function setUp(): void
    {
        parent::setUp();

        // "Hoy" para las caducidades: 4 dic 2026, mediodía en la clínica
        $this->travelTo(Carbon::parse('2026-12-04 12:00:00', 'America/Mexico_City'));

        $permisos = collect(['ver', 'escribir', 'modificar', 'borrar'])
            ->mapWithKeys(fn ($nombre) => [$nombre => Permissions::create(['name' => $nombre])]);

        $this->caja = $this->usuarioConRol('Caja', $permisos->only(['ver', 'escribir'])->values());
        $this->admin = $this->usuarioConRol('Admon', $permisos->values());
        $this->enfermera = $this->usuarioConRol('Enfermera', $permisos->only(['ver'])->values());

        $this->donante = Donante::create(['uuid' => (string) Str::uuid(), 'tipo' => 'EMPRESA', 'nombre' => 'Farmacia Comunitaria del Centro']);

        $this->paracetamol = Medicamento::create(['nombre' => 'PARACETAMOL 500 MG C/10', 'piezas_por_unidad' => 10, 'costo_referencia' => 35.50]);
        $this->amoxicilina = Medicamento::create(['nombre' => 'AMOXICILINA 500 MG C/12', 'piezas_por_unidad' => 12]);
        $this->clonazepam = Medicamento::create(['nombre' => 'CLONAZEPAM 2 MG C/30', 'piezas_por_unidad' => 30, 'controlado' => true]);
        $this->sinPiezas = Medicamento::create(['nombre' => 'BRUNADOL T 10']);
    }

    // ---------- Entradas ----------

    public function test_entrada_convierte_cajas_a_piezas_con_lote_donante_y_responsable_de_sesion(): void
    {
        $otroUsuario = User::factory()->create();

        $this->postJson(self::ENTRADAS, [
            'user_id' => $otroUsuario->id,
            'donante_id' => $this->donante->id,
            'documento_referencia' => 'CD-2026-118',
            'renglones' => [
                // costo capturado: se ignora, manda el catálogo
                ['medicamento_id' => $this->paracetamol->id, 'unidad_captura' => 'UOM', 'cantidad' => 3, 'lote' => ' l2405a ', 'fecha_caducidad' => '2027-03-31', 'costo_referencia_unitario' => 999],
            ],
        ], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('folio', 'ED-000001')
            ->assertJsonPath('origen', 'DONADO')
            ->assertJsonPath('user_id', $this->caja->id)
            ->assertJsonPath('donante_id', $this->donante->id)
            ->assertJsonPath('documento_referencia', 'CD-2026-118')
            ->assertJsonPath('fecha_recepcion', '2026-12-04');

        $this->assertDatabaseHas('inventario_existencias', ['medicamento_id' => $this->paracetamol->id, 'lote' => 'L2405A', 'fecha_caducidad' => '2027-03-31', 'cantidad_piezas' => 30]);
        $this->assertDatabaseHas('inventario_movimientos', [
            'medicamento_id' => $this->paracetamol->id,
            'lote' => 'L2405A',
            'unidad_captura' => 'UOM',
            'cantidad_capturada' => 3,
            'cantidad_piezas' => 30,
            'costo_referencia_unitario' => 35.50,
            'valor_referencia' => 106.50,
            'user_id' => $this->caja->id,
        ]);
    }

    public function test_entradas_acumulan_por_lote_y_registran_existencia_total_y_del_lote(): void
    {
        $this->entrada($this->paracetamol, 'PIEZA', 10, 'A1', '2027-01-31');
        $this->entrada($this->paracetamol, 'PIEZA', 5, 'a1', '2027-01-31');
        $this->entrada($this->paracetamol, 'PIEZA', 20, 'B2', '2027-06-30');

        $this->assertSame(2, InventarioExistencia::where('medicamento_id', $this->paracetamol->id)->count());
        $this->assertSame(15, $this->existenciaLote($this->paracetamol, 'A1'));
        $this->assertDatabaseHas('inventario_movimientos', [
            'lote' => 'B2', 'cantidad_piezas' => 20,
            'existencia_anterior' => 15, 'existencia_nueva' => 35,
            'existencia_lote_anterior' => 0, 'existencia_lote_nueva' => 20,
        ]);
    }

    public function test_entrada_exige_donante_lote_y_caducidad(): void
    {
        $this->postJson(self::ENTRADAS, [
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'unidad_captura' => 'PIEZA', 'cantidad' => 1]],
        ], $this->como($this->caja))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['donante_id', 'renglones.0.lote', 'renglones.0.fecha_caducidad'], 'errors');
    }

    public function test_entrada_de_medicamento_caducado_se_rechaza_sin_dejar_rastro(): void
    {
        $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($this->paracetamol, 'PIEZA', 10, 'VIEJO', '2026-12-03'), $this->como($this->caja))
            ->assertStatus(422);

        $this->assertDatabaseCount('inventario_operaciones', 0);
        $this->assertDatabaseCount('inventario_existencias', 0);
    }

    public function test_entrada_en_cajas_exige_piezas_por_presentacion_en_catalogo(): void
    {
        $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($this->sinPiezas, 'UOM', 3), $this->como($this->caja))
            ->assertStatus(422);

        // En piezas sí se puede recibir
        $this->entrada($this->sinPiezas, 'PIEZA', 12);
        $this->assertSame(12, $this->existencia($this->sinPiezas));
    }

    // ---------- Salidas ----------

    public function test_salida_sin_lote_toma_primero_el_que_caduca_antes(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 20, 'TARDE', '2027-06-30');
        $this->entrada($this->amoxicilina, 'PIEZA', 5, 'PRONTO', '2027-01-31');
        $pacienteId = $this->crearPaciente();

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 8]],
        ], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('folio', 'SD-000001')
            ->assertJsonCount(2, 'movimientos');

        $this->assertSame(0, $this->existenciaLote($this->amoxicilina, 'PRONTO'));
        $this->assertSame(17, $this->existenciaLote($this->amoxicilina, 'TARDE'));
        $this->assertDatabaseHas('inventario_movimientos', ['lote' => 'PRONTO', 'cantidad_piezas' => -5, 'existencia_anterior' => 25, 'existencia_nueva' => 20]);
        $this->assertDatabaseHas('inventario_movimientos', ['lote' => 'TARDE', 'cantidad_piezas' => -3, 'existencia_anterior' => 20, 'existencia_nueva' => 17]);
    }

    public function test_lote_caducado_no_cuenta_ni_sale(): void
    {
        // Se recibió en octubre con caducidad de noviembre; hoy ya está caducado
        $this->travelTo(Carbon::parse('2026-10-01 12:00:00', 'America/Mexico_City'));
        $this->entrada($this->amoxicilina, 'PIEZA', 10, 'NOV26', '2026-11-30');
        $this->travelTo(Carbon::parse('2026-12-04 12:00:00', 'America/Mexico_City'));
        $pacienteId = $this->crearPaciente();
        $loteId = InventarioExistencia::where('lote', 'NOV26')->value('id');

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1]],
        ], $this->como($this->caja))
            ->assertStatus(409)
            ->assertJsonPath('disponible_piezas', 0);

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1, 'existencia_id' => $loteId]],
        ], $this->como($this->caja))->assertStatus(422);

        $this->getJson('/api/inventario/existencias', $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('data.0.disponible_piezas', 0)
            ->assertJsonPath('data.0.caducado_piezas', 10);

        $this->getJson('/api/inventario/lotes?estado=caducado', $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('data.0.lote', 'NOV26')
            ->assertJsonPath('data.0.estado', 'caducado');
    }

    public function test_salida_de_un_lote_elegido(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 5, 'PRONTO', '2027-01-31');
        $this->entrada($this->amoxicilina, 'PIEZA', 20, 'TARDE', '2027-06-30');
        $tarde = InventarioExistencia::where('lote', 'TARDE')->value('id');

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 4, 'existencia_id' => $tarde]],
        ], $this->como($this->caja))->assertCreated();

        $this->assertSame(5, $this->existenciaLote($this->amoxicilina, 'PRONTO'));
        $this->assertSame(16, $this->existenciaLote($this->amoxicilina, 'TARDE'));
    }

    public function test_salida_sin_receta_exige_paciente_o_beneficiario(): void
    {
        $this->entrada($this->paracetamol, 'PIEZA', 10);

        $this->postJson(self::SALIDAS, [
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 1]],
        ], $this->como($this->caja))->assertStatus(422);

        $pacienteId = $this->crearPaciente();
        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteId,
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 1]],
        ], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('paciente_id', $pacienteId);
    }

    public function test_salida_solo_en_piezas(): void
    {
        $this->entrada($this->paracetamol, 'UOM', 2);

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 1, 'unidad_captura' => 'UOM']],
        ], $this->como($this->caja))->assertStatus(422);

        $this->assertSame(20, $this->existencia($this->paracetamol));
    }

    public function test_controlado_solo_sale_con_receta_y_ligado_a_su_renglon(): void
    {
        $this->entrada($this->clonazepam, 'PIEZA', 30);
        [$consultaId, $pacienteId] = $this->crearConsulta();
        $recetaId = $this->crearReceta($consultaId, $pacienteId, [
            ['id' => (string) $this->clonazepam->id, 'nombre' => 'CLONAZEPAM 2 MG', 'dosis' => '1 tableta', 'frecuencia' => '24 hrs', 'duracion' => '10 días'],
        ]);

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteId,
            'renglones' => [['medicamento_id' => $this->clonazepam->id, 'cantidad' => 10]],
        ], $this->como($this->caja))->assertStatus(422);

        $this->postJson(self::SALIDAS, [
            'receta_medica_id' => $recetaId,
            'renglones' => [['medicamento_id' => $this->clonazepam->id, 'cantidad' => 10]],
        ], $this->como($this->caja))->assertStatus(422);

        $this->postJson(self::SALIDAS, [
            'receta_medica_id' => $recetaId,
            'renglones' => [['medicamento_id' => $this->clonazepam->id, 'cantidad' => 10, 'receta_item_id' => (string) $this->clonazepam->id]],
        ], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('consulta_id', $consultaId)
            ->assertJsonPath('paciente_id', $pacienteId)
            ->assertJsonPath('movimientos.0.es_equivalente', false);

        $this->assertSame(20, $this->existencia($this->clonazepam));
    }

    public function test_medicamento_recetado_fuera_de_catalogo_se_entrega_como_equivalente(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 24);
        [$consultaId, $pacienteId] = $this->crearConsulta();
        $uuid = 'f98f0e3c-6f4d-4400-8042-fe18023b9bd8';
        $recetaId = $this->crearReceta($consultaId, $pacienteId, [
            ['id' => $uuid, 'nombre' => 'Amoxicilina suspensión (texto libre)', 'dosis' => '5 ml', 'frecuencia' => '8 hrs', 'duracion' => '7 días'],
        ]);

        $this->postJson(self::SALIDAS, [
            'receta_medica_id' => $recetaId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 12, 'receta_item_id' => 'no-existe']],
        ], $this->como($this->caja))->assertStatus(422);

        $this->postJson(self::SALIDAS, [
            'receta_medica_id' => $recetaId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 12, 'receta_item_id' => $uuid]],
        ], $this->como($this->caja))
            ->assertCreated()
            ->assertJsonPath('movimientos.0.es_equivalente', true)
            ->assertJsonPath('movimientos.0.receta_item_id', $uuid)
            ->assertJsonPath('movimientos.0.receta_item_nombre', 'Amoxicilina suspensión (texto libre)');
    }

    public function test_recetas_del_paciente_muestran_lo_ya_entregado_por_renglon(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 24);
        [$consultaId, $pacienteId] = $this->crearConsulta();
        $uuid = '4cd7e6e0-9559-4230-8f09-64df15a12068';
        $recetaId = $this->crearReceta($consultaId, $pacienteId, [
            ['id' => (string) $this->amoxicilina->id, 'nombre' => 'AMOXICILINA 500 MG', 'dosis' => '1 cápsula', 'frecuencia' => '8 hrs', 'duracion' => '7 días'],
            ['id' => $uuid, 'nombre' => 'Jarabe para la tos', 'dosis' => '5 ml', 'frecuencia' => '8 hrs', 'duracion' => '5 días'],
        ]);
        $this->postJson(self::SALIDAS, [
            'receta_medica_id' => $recetaId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 7, 'receta_item_id' => (string) $this->amoxicilina->id]],
        ], $this->como($this->caja))->assertCreated();

        $this->getJson("/api/inventario/recetas?paciente_id={$pacienteId}", $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('0.id', $recetaId)
            ->assertJsonPath('0.medicamentos.0.en_catalogo', true)
            ->assertJsonPath('0.medicamentos.0.entregado_piezas', 7)
            ->assertJsonPath('0.medicamentos.1.en_catalogo', false)
            ->assertJsonPath('0.medicamentos.1.entregado_piezas', 0);
    }

    public function test_salida_sin_existencia_responde_409_y_no_consume_folio(): void
    {
        $pacienteId = $this->crearPaciente();

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1]],
        ], $this->como($this->caja))
            ->assertStatus(409)
            ->assertJsonPath('disponible_piezas', 0)
            ->assertJsonPath('solicitado_piezas', 1);

        $this->assertDatabaseCount('inventario_operaciones', 0);

        $this->entrada($this->amoxicilina, 'PIEZA', 5);
        $this->postJson(self::SALIDAS, [
            'paciente_id' => $pacienteId,
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1]],
        ], $this->como($this->caja))->assertCreated()->assertJsonPath('folio', 'SD-000001');
    }

    public function test_salida_donativo_no_toma_existencia_comprada(): void
    {
        InventarioExistencia::create(['medicamento_id' => $this->amoxicilina->id, 'origen' => 'COMPRADO', 'lote' => 'C1', 'fecha_caducidad' => '2027-12-31', 'cantidad_piezas' => 100]);

        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 1]],
        ], $this->como($this->caja))->assertStatus(409);

        $this->assertSame(100, (int) InventarioExistencia::where('origen', 'COMPRADO')->value('cantidad_piezas'));
    }

    // ---------- Cancelaciones ----------

    public function test_cancelar_entrada_revierte_el_lote_una_sola_vez_y_solo_admon(): void
    {
        $operacionId = $this->entrada($this->paracetamol, 'UOM', 2, 'L1');

        $this->postJson("/api/inventario/operaciones/{$operacionId}/cancelar", ['motivo' => 'Se capturó dos veces'], $this->como($this->caja))
            ->assertForbidden();

        $this->postJson("/api/inventario/operaciones/{$operacionId}/cancelar", ['motivo' => 'Se capturó dos veces'], $this->como($this->admin))
            ->assertCreated()
            ->assertJsonPath('folio', 'CA-000001')
            ->assertJsonPath('operacion_cancelada_id', $operacionId)
            ->assertJsonPath('movimientos.0.cantidad_piezas', -20)
            ->assertJsonPath('movimientos.0.lote', 'L1');

        $this->assertSame(0, $this->existencia($this->paracetamol));
        $this->assertDatabaseHas('inventario_operaciones', ['id' => $operacionId, 'estatus' => 'CANCELADA']);

        $this->postJson("/api/inventario/operaciones/{$operacionId}/cancelar", ['motivo' => 'Otra vez'], $this->como($this->admin))
            ->assertStatus(422);
    }

    public function test_cancelar_salida_devuelve_las_piezas_a_sus_lotes(): void
    {
        $this->entrada($this->amoxicilina, 'PIEZA', 5, 'PRONTO', '2027-01-31');
        $this->entrada($this->amoxicilina, 'PIEZA', 20, 'TARDE', '2027-06-30');
        $salidaId = $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 8]],
        ], $this->como($this->caja))->assertCreated()->json('id');

        $this->postJson("/api/inventario/operaciones/{$salidaId}/cancelar", ['motivo' => 'Paciente no recogió'], $this->como($this->admin))
            ->assertCreated();

        $this->assertSame(5, $this->existenciaLote($this->amoxicilina, 'PRONTO'));
        $this->assertSame(20, $this->existenciaLote($this->amoxicilina, 'TARDE'));
    }

    public function test_no_se_cancela_una_entrada_cuyas_piezas_ya_salieron(): void
    {
        $entradaId = $this->entrada($this->amoxicilina, 'PIEZA', 10);
        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->amoxicilina->id, 'cantidad' => 8]],
        ], $this->como($this->caja))->assertCreated();

        $this->postJson("/api/inventario/operaciones/{$entradaId}/cancelar", ['motivo' => 'Prueba de reversa'], $this->como($this->admin))
            ->assertStatus(409)
            ->assertJsonPath('mensaje', 'No se puede cancelar ED-000001: ya salieron piezas del lote L1 de AMOXICILINA 500 MG C/12 (quedan 2 de 10).');

        $this->assertSame(2, $this->existencia($this->amoxicilina));
        $this->assertDatabaseHas('inventario_operaciones', ['id' => $entradaId, 'estatus' => 'APLICADA']);
    }

    // ---------- Roles, donantes, reportes ----------

    public function test_caja_registra_donantes_y_consulta_catalogos_pero_no_elimina_donantes(): void
    {
        $donanteId = $this->postJson('/api/inventario/donantes', ['tipo' => 'INSTITUCION', 'nombre' => 'Parroquia San José'], $this->como($this->caja))
            ->assertCreated()
            ->json('id');

        $this->deleteJson("/api/inventario/donantes/{$donanteId}", [], $this->como($this->caja))->assertForbidden();
        $this->deleteJson("/api/inventario/donantes/{$donanteId}", [], $this->como($this->admin))->assertOk();

        // Lecturas que necesita la pantalla de salida
        $this->getJson('/api/pacientes', $this->como($this->caja))->assertOk();
        $this->getJson('/api/medicamentos', $this->como($this->caja))->assertOk();
    }

    public function test_enfermera_consulta_pero_no_registra(): void
    {
        $this->postJson(self::ENTRADAS, $this->cuerpoEntrada($this->paracetamol, 'PIEZA', 1), $this->como($this->enfermera))
            ->assertForbidden();

        $this->entrada($this->paracetamol, 'PIEZA', 34, 'L1', '2027-02-15');

        $this->getJson('/api/inventario/existencias', $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('data.0.disponible_piezas', 34)
            ->assertJsonPath('data.0.unidades_completas', 3)
            ->assertJsonPath('data.0.piezas_sueltas', 4)
            ->assertJsonPath('data.0.por_caducar', true);

        $this->getJson("/api/inventario/existencias/{$this->paracetamol->id}", $this->como($this->enfermera))
            ->assertOk()
            ->assertJsonPath('existencias.0.lotes.0.lote', 'L1')
            ->assertJsonPath('existencias.0.lotes.0.estado', 'por-caducar');
    }

    public function test_reporte_mensual_y_donantes_solo_cuentan_operaciones_aplicadas(): void
    {
        $this->travelTo(Carbon::parse('2026-11-15 12:00:00', 'America/Mexico_City'));

        $this->entrada($this->paracetamol, 'UOM', 2);
        $cancelada = $this->entrada($this->paracetamol, 'UOM', 5);
        $this->postJson("/api/inventario/operaciones/{$cancelada}/cancelar", ['motivo' => 'Captura duplicada'], $this->como($this->admin))->assertCreated();
        $this->postJson(self::SALIDAS, [
            'paciente_id' => $this->crearPaciente(),
            'renglones' => [['medicamento_id' => $this->paracetamol->id, 'cantidad' => 5]],
        ], $this->como($this->caja))->assertCreated();

        $this->getJson('/api/reports/donativos/mensual?anio=2026&mes=11', $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('totales.entradas_piezas', 20)
            ->assertJsonPath('totales.salidas_piezas', 5)
            ->assertJsonPath('totales.entradas_valor_referencia', 71)
            ->assertJsonPath('donantes.0.donante_id', $this->donante->id)
            ->assertJsonPath('donantes.0.entradas', 1)
            ->assertJsonPath('donantes.0.piezas', 20);

        $this->getJson('/api/reports/donativos/mensual?anio=2026&mes=10', $this->como($this->admin))
            ->assertOk()
            ->assertJsonPath('totales.entradas_piezas', 0);

        $this->getJson('/api/inventario/donantes', $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('data.0.entradas_count', 1);
    }

    public function test_conciliar_detecta_un_lote_modificado_fuera_del_servicio(): void
    {
        $this->entrada($this->paracetamol, 'UOM', 1);
        $this->artisan('inventario:conciliar')->assertExitCode(0);

        DB::table('inventario_existencias')->where('medicamento_id', $this->paracetamol->id)->update(['cantidad_piezas' => 999]);

        $this->artisan('inventario:conciliar')->assertExitCode(1);
    }

    public function test_caja_captura_piezas_vacias_desde_inventario_y_luego_recibe_en_cajas(): void
    {
        $url = "/api/inventario/medicamentos/{$this->sinPiezas->id}/presentacion";

        $this->patchJson($url, [], $this->como($this->caja))->assertStatus(422);

        $this->patchJson($url, ['piezas_por_unidad' => 10, 'costo_referencia' => 52], $this->como($this->caja))
            ->assertOk()
            ->assertJsonPath('piezas_por_unidad', 10)
            ->assertJsonPath('costo_referencia', '52.00');

        // Ya capturado: Caja no lo cambia, administración sí
        $this->patchJson($url, ['piezas_por_unidad' => 20], $this->como($this->caja))->assertForbidden();
        $this->patchJson($url, ['piezas_por_unidad' => 10], $this->como($this->caja))->assertOk();
        $this->patchJson($url, ['costo_referencia' => 60], $this->como($this->admin))->assertOk()->assertJsonPath('costo_referencia', '60.00');

        $this->entrada($this->sinPiezas, 'UOM', 2);
        $this->assertSame(20, $this->existencia($this->sinPiezas));
        $this->assertDatabaseHas('inventario_movimientos', ['medicamento_id' => $this->sinPiezas->id, 'valor_referencia' => 120.00]);

        $this->patchJson($url, ['piezas_por_unidad' => 5], $this->como($this->enfermera))->assertForbidden();
    }

    // ---------- Ayudas ----------

    private function usuarioConRol(string $rol, Collection $permisos): User
    {
        // La migración del rol Caja ya lo crea
        $role = Role::firstOrCreate(['name' => $rol]);
        $role->permissions()->syncWithoutDetaching($permisos->pluck('id'));

        $usuario = User::factory()->create(['name' => Str::lower($rol) . '_prueba']);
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
    private function crearConsulta(): array
    {
        $pacienteId = $this->crearPaciente('Carlos', 'Mendoza');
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
}
