<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\RolePermissionController;
use App\Http\Controllers\PacienteController;
use App\Http\Controllers\InformacionDoctorController;
use App\Http\Controllers\ServicioMedicoController;
use App\Http\Controllers\MedicamentoController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\PdfRecetaController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('basic.auth','check.permission:ver')->group(function () {
    Route::get('/profile', function (Request $request) {
        $user = $request->authenticated_user;

        $roles = $user->roles()->pluck('name');
        $permissions = $user->roles()
                            ->with('permissions')
                            ->get()
                            ->pluck('permissions')
                            ->flatten()
                            ->pluck('name')
                            ->unique();

        $doctorInfo = \App\Models\InformacionDoctor::where('user_id', $user->id)->first();

        return response()->json([
            'user' => $user->only(['id', 'name', 'email']),
            'roles' => $roles,
            'permissions' => $permissions,
            'doctor_info' => $doctorInfo,
        ]);
    });
});

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

//auth routes
Route::post('/login', [AuthController::class, 'login']);

// User routes
Route::middleware('basic.auth','check.permission:ver')->group(function () {
  Route::get('/users', [UserController::class, 'index']);
  Route::get('/users/{id}', [UserController::class, 'show']);
  Route::post('/users/buscar/email', [UserController::class, 'findByEmail']);
});


Route::middleware('basic.auth', 'check.role:Main Admin|Admon|Doctor', 'check.permission:modificar|escribir|borrar')->group(function () {
    Route::post('/users', [UserController::class, 'store']);
    Route::put('/users/{id}', [UserController::class, 'update']);
    Route::delete('/users/{id}', [UserController::class, 'destroy']);
});


// role permission routes
Route::middleware(['basic.auth', 'check.role:Main Admin|Admon','check.permission:modificar|escribir|borrar'])->group(function () {
    Route::get('/roles/{id}/permissions', [RolePermissionController::class, 'showPermissions']);
    Route::post('/roles/{id}/permissions/assign', [RolePermissionController::class, 'assignPermissions']);
    Route::post('/roles/{id}/permissions/revoke', [RolePermissionController::class, 'revokePermissions']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon','check.permission:modificar|escribir|borrar'])->group(function () {
    Route::get('/roles', [RoleController::class, 'index']);
    Route::get('/roles/{id}', [RoleController::class, 'show']);
    Route::post('/roles', [RoleController::class, 'store']);
//    Route::put('/roles/{id}', [RoleController::class, 'update']); disbaled to avoid issues
    Route::delete('/roles/{id}', [RoleController::class, 'destroy']);
});

// Paciente routes with role and permission checks
Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera','check.permission:modificar|escribir'])->group(function () {

    Route::post('/pacientes', [PacienteController::class, 'store']);
    Route::put('/pacientes/{id}', [PacienteController::class, 'update']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor','check.permission:borrar'])->group(function () {
    Route::delete('/pacientes/{id}', [PacienteController::class, 'destroy']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera|Caja','check.permission:ver'])->group(function () {

    Route::get('/pacientes/buscar', [PacienteController::class, 'buscar']);
    Route::get('/pacientes', [PacienteController::class, 'index']);
    Route::get('/pacientes/{id}', [PacienteController::class, 'show']);
});

// Información Doctor routes

Route::middleware(['basic.auth', 'check.permission:ver'])->group(function () {
    Route::get('/doctores', [InformacionDoctorController::class, 'index']);
    Route::get('/doctores/buscar', [InformacionDoctorController::class, 'buscarPorNombre']);
    Route::get('/doctores/todos', [InformacionDoctorController::class, 'indexConEliminados']);
    Route::get('/doctores/{id}', [InformacionDoctorController::class, 'show']);
    Route::post('/doctores/buscar/email', [InformacionDoctorController::class, 'buscarPorEmail']);
    Route::get('/doctores/eliminados', [InformacionDoctorController::class, 'soloEliminados']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor','check.permission:modificar|escribir'])->group(function () {
    Route::post('/doctores', [InformacionDoctorController::class, 'store']);
    Route::post('/doctores/{id}/restore', [InformacionDoctorController::class, 'restore']);
    Route::post('/doctores/{id}/firma', [InformacionDoctorController::class, 'subirFirma']);
    Route::put('/doctores/{id}', [InformacionDoctorController::class, 'update']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor', 'check.permission:borrar'])->group(function () {
    Route::delete('/doctores/{id}', [InformacionDoctorController::class, 'destroy']);
});

// Servicios medicos catalogo
Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera|Ventas','check.permission:ver'])->group(function () {
    Route::get('/servicios-medicos', [ServicioMedicoController::class, 'index']);
    Route::get('/servicios-medicos/buscar', [ServicioMedicoController::class, 'searchByName']);
    Route::get('/servicios-medicos/{id}', [ServicioMedicoController::class, 'show']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor','check.permission:modificar|escribir|borrar'])->group(function () {
    Route::post('/servicios-medicos', [ServicioMedicoController::class, 'store']);
    Route::put('/servicios-medicos/{id}', [ServicioMedicoController::class, 'update']);
    Route::delete('/servicios-medicos/{id}', [ServicioMedicoController::class, 'destroy']);
    Route::post('/servicios-medicos/{id}/restore', [ServicioMedicoController::class, 'restore']);
});

// Medicamentos catalogo

Route::middleware([
    'basic.auth',
    'check.role:Main Admin|Admon|Doctor|Enfermera|Ventas|Caja',
    'check.permission:ver'
])->group(function () {
    Route::get('/medicamentos', [MedicamentoController::class, 'index']);
    Route::get('/medicamentos/buscar', [MedicamentoController::class, 'search']);
    Route::get('/medicamentos/{id}', [MedicamentoController::class, 'show']);
});

Route::middleware([
    'basic.auth',
    'check.role:Main Admin|Admon|Doctor',
    'check.permission:modificar|escribir|borrar'
])->group(function () {
    Route::post('/medicamentos', [MedicamentoController::class, 'store']);
    Route::put('/medicamentos/{id}', [MedicamentoController::class, 'update']);
    Route::delete('/medicamentos/{id}', [MedicamentoController::class, 'destroy']);
});

// Paciente Historial Medico routes
Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera'])->group(function () {
    Route::post('/historial-medico', [\App\Http\Controllers\PacienteHistorialMedicoController::class, 'store']);
    Route::put('/historial-medico/{id}', [\App\Http\Controllers\PacienteHistorialMedicoController::class, 'update']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor','check.permission:borrar'])->group(function () {
    Route::delete('/historial-medico/{id}', [\App\Http\Controllers\PacienteHistorialMedicoController::class, 'destroy']);
});

Route::middleware(['basic.auth', 'check.permission:ver'])->group(function () {
    Route::get('/historial-medico/buscar', [\App\Http\Controllers\PacienteHistorialMedicoController::class, 'buscar']);
    Route::get('/historial-medico', [\App\Http\Controllers\PacienteHistorialMedicoController::class, 'index']);
    Route::get('/historial-medico/{id}', [\App\Http\Controllers\PacienteHistorialMedicoController::class, 'show']);
});

//consultas
Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera'])->group(function () {
    Route::post('/consultas/emergencia', [\App\Http\Controllers\ConsultasController::class, 'storeEmergencia']);
    Route::post('/consultas', [\App\Http\Controllers\ConsultasController::class, 'store']); // Crear consulta + signos vitales
   Route::put('/consultas/{id}', [\App\Http\Controllers\ConsultasController::class, 'update']); // Actualizar consulta + signos vitales
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor', 'check.permission:borrar'])->group(function () {
    Route::delete('/consultas/{id}', [\App\Http\Controllers\ConsultasController::class, 'destroy']); // Soft delete
    Route::post('/consultas/{id}/restore', [\App\Http\Controllers\ConsultasController::class, 'restore']); // Restaurar
});

Route::middleware(['basic.auth', 'check.permission:ver'])->group(function () {
    Route::get('/consultas/buscar', [\App\Http\Controllers\ConsultasController::class, 'search']); // Buscar con filtros y paginación
    Route::get('/consultas', [\App\Http\Controllers\ConsultasController::class, 'index']); // Listar todas
    Route::get('/consultas/{id}', [\App\Http\Controllers\ConsultasController::class, 'show']); // Ver una consulta
   
});

//horarios doctores
Route::middleware(['basic.auth', 'check.role:Main Admin|Admon', 'check.permission:modificar|escribir'])->group(function () {
    Route::post('/horarios-doctores', [\App\Http\Controllers\HorariosDoctoresController::class, 'store']);
    Route::put('/horarios-doctores/{id}', [\App\Http\Controllers\HorariosDoctoresController::class, 'update']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon', 'check.permission:borrar'])->group(function () {
    Route::delete('/horarios-doctores/{id}', [\App\Http\Controllers\HorariosDoctoresController::class, 'destroy']);
});

Route::middleware(['basic.auth', 'check.permission:ver'])->group(function () {
    Route::get('/horarios-doctores', [\App\Http\Controllers\HorariosDoctoresController::class, 'index']);
    Route::get('/horarios-doctores/doctor/{doctorId}', [\App\Http\Controllers\HorariosDoctoresController::class, 'getHorariosByDoctorId']);
    Route::get('/horarios-doctores/{id}', [\App\Http\Controllers\HorariosDoctoresController::class, 'show']);
});

// Signos Vitales routes
Route::middleware(['basic.auth', 'check.permission:ver'])->group(function () {
    Route::get('/signos-vitales', [\App\Http\Controllers\SignosVitalesController::class, 'index']);
    Route::get('/signos-vitales/{id}', [\App\Http\Controllers\SignosVitalesController::class, 'show']);
    Route::get('/signos-vitales/paciente/{pacienteId}', [\App\Http\Controllers\SignosVitalesController::class, 'getByPacienteId']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera'])->group(function () {
    Route::post('/signos-vitales', [\App\Http\Controllers\SignosVitalesController::class, 'store']);
    Route::put('/signos-vitales/{id}', [\App\Http\Controllers\SignosVitalesController::class, 'update']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor', 'check.permission:borrar'])->group(function () {
    Route::delete('/signos-vitales/{id}', [\App\Http\Controllers\SignosVitalesController::class, 'destroy']);
});

//ciastas pacientes
Route::middleware(['basic.auth', 'check.permission:ver'])->group(function () {
    Route::get('/citas-pacientes', [\App\Http\Controllers\CitaPacienteController::class, 'index']);
    Route::get('/citas-pacientes/buscar', [\App\Http\Controllers\CitaPacienteController::class, 'buscar']);
    Route::get('/citas-pacientes/{id}', [\App\Http\Controllers\CitaPacienteController::class, 'show']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera', 'check.permission:modificar|escribir|ver'])->group(function () {
    Route::post('/citas-pacientes', [\App\Http\Controllers\CitaPacienteController::class, 'store']);
    Route::put('/citas-pacientes/{id}', [\App\Http\Controllers\CitaPacienteController::class, 'update']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor', 'check.permission:borrar'])->group(function () {
    Route::delete('/citas-pacientes/{id}', [\App\Http\Controllers\CitaPacienteController::class, 'destroy']);
});

Route::middleware(['basic.auth','check.role:Doctor', 'check.permission:escribir'])->group(function () {
    Route::get('/pdf/receta', [PdfRecetaController::class, 'generar']);
});

// Receta Medica routes
Route::middleware(['basic.auth', 'check.role:Main Admin|Admon|Doctor|Enfermera|Caja', 'check.permission:ver'])->group(function () {
    Route::get('/receta-medica/uuid/{uuid}', [\App\Http\Controllers\RecetaMedicaController::class, 'showByUuid']);
    Route::get('/receta-medica/consulta/{consultaId}', [\App\Http\Controllers\RecetaMedicaController::class, 'showByConsultaId']);
});

Route::middleware(['basic.auth', 'check.role:Doctor','check.permission:escribir'])->group(function () {
    Route::post('/receta-medica', [\App\Http\Controllers\RecetaMedicaController::class, 'store']);
});

Route::middleware(['basic.auth', 'check.role:Main Admin|Admon','check.permission:borrar'])->group(function () {
    Route::delete('/receta-medica/uuid/{uuid}', [\App\Http\Controllers\RecetaMedicaController::class, 'destroyByUuid']);
});

//notificaciones routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('notificaciones', [NotificacionController::class, 'index']);  
    Route::get('notificaciones/roles', [NotificacionController::class, 'getByRoles']);
    Route::get('notificaciones/no-leidas', [NotificacionController::class, 'getNotificacionesNoLeidas']);
    Route::get('notificaciones/globales', [NotificacionController::class, 'getGlobalNotificaciones']);
    Route::get('notificaciones/{id}', [NotificacionController::class, 'show']);
  
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon|Doctor','check.permission:escribir'])->group(function () {
    Route::post('notificaciones', [NotificacionController::class, 'store']);
    Route::put('notificaciones/{id}', [NotificacionController::class, 'update']);  // Marcar como leida
    Route::post('notificaciones/{id}/marcar-leida', [NotificacionController::class, 'marcarComoLeida']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon|Doctor','check.permission:borrar'])->group(function () {
    Route::delete('notificaciones/{id}', [NotificacionController::class, 'destroy']);
});

// consumibles routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('consumibles', [\App\Http\Controllers\ConsumibleController::class, 'index']);
    Route::get('consumibles/{id}', [\App\Http\Controllers\ConsumibleController::class, 'show']); 
});

// Movimientos de inventario (entradas, salidas, ajustes)
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('movimientos-consumos', [\App\Http\Controllers\MovimientoConsumoController::class, 'all']); // listar todos con filtros
    Route::get('movimientos-consumos/{id}', [\App\Http\Controllers\MovimientoConsumoController::class, 'show']); // detalle
    Route::get('consumibles/{consumible_uuid}/movimientos', [\App\Http\Controllers\MovimientoConsumoController::class, 'index']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:escribir,modificar'])->group(function () {
    Route::post('consumibles/{consumible_uuid}/movimientos', [\App\Http\Controllers\MovimientoConsumoController::class, 'store']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:escribir,modificar'])->group(function () {
    Route::post('consumibles', [\App\Http\Controllers\ConsumibleController::class, 'store']);
    Route::put('consumibles/{id}', [\App\Http\Controllers\ConsumibleController::class, 'update']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:borrar'])->group(function () {
    Route::delete('consumibles/{id}', [\App\Http\Controllers\ConsumibleController::class, 'destroy']);
});

// categoria consumibles routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('categoria-consumibles', [\App\Http\Controllers\CategoriaConsumibleController::class, 'index']);
    Route::get('categoria-consumibles/{id}', [\App\Http\Controllers\CategoriaConsumibleController::class, 'show']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:escribir,modificar'])->group(function () {
    Route::post('categoria-consumibles', [\App\Http\Controllers\CategoriaConsumibleController::class, 'store']);
    Route::put('categoria-consumibles/{id}', [\App\Http\Controllers\CategoriaConsumibleController::class, 'update']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:borrar'])->group(function () {
    Route::delete('categoria-consumibles/{id}', [\App\Http\Controllers\CategoriaConsumibleController::class, 'destroy']);
});


// kits predefinidos routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('kits-predefinidos', [\App\Http\Controllers\KitPredefinidoController::class, 'index']);
    Route::get('kits-predefinidos/{id}', [\App\Http\Controllers\KitPredefinidoController::class, 'show']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:escribir,modificar'])->group(function () {
    Route::post('kits-predefinidos', [\App\Http\Controllers\KitPredefinidoController::class, 'store']);
    Route::put('kits-predefinidos/{id}', [\App\Http\Controllers\KitPredefinidoController::class, 'update']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:borrar'])->group(function () {
    Route::delete('kits-predefinidos/{id}', [\App\Http\Controllers\KitPredefinidoController::class, 'destroy']);
});


// kit consumibles routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('kit-consumibles', [\App\Http\Controllers\KitConsumibleController::class, 'index']);
    Route::get('kit-consumibles/{id}', [\App\Http\Controllers\KitConsumibleController::class, 'show']);
});


Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:escribir,modificar'])->group(function () {
    Route::post('kit-consumibles', [\App\Http\Controllers\KitConsumibleController::class, 'store']);
    Route::post('kit-consumibles/multiple', [\App\Http\Controllers\KitConsumibleController::class, 'storeMultiple']);
    Route::put('kit-consumibles/{id}', [\App\Http\Controllers\KitConsumibleController::class, 'update']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:borrar'])->group(function () {
    Route::delete('kit-consumibles/{id}', [\App\Http\Controllers\KitConsumibleController::class, 'destroy']);
});

// orden clinica routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('ordenes-clinicas', [\App\Http\Controllers\OrdenClinicaController::class, 'index']);
    Route::get('ordenes-clinicas/{id}', [\App\Http\Controllers\OrdenClinicaController::class, 'show']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon|Doctor|Enfermera'])->group(function () {
    Route::post('ordenes-clinicas', [\App\Http\Controllers\OrdenClinicaController::class, 'store']);
    Route::put('ordenes-clinicas/{id}', [\App\Http\Controllers\OrdenClinicaController::class, 'update']);
    Route::patch('ordenes-clinicas/{id}/estado', [\App\Http\Controllers\OrdenClinicaController::class, 'updateEstado']);
    Route::patch('ordenes-clinicas/{id}/consumibles/aplicar', [\App\Http\Controllers\OrdenClinicaController::class, 'aplicarSalidaConsumibles']);
});

Route::middleware(['basic.auth','check.role:Main Admin|Admon|Doctor|Enfermera','check.permission:borrar'])->group(function () {
    Route::delete('ordenes-clinicas/{id}', [\App\Http\Controllers\OrdenClinicaController::class, 'destroy']);
});

// orden clinica consumo routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('ordenes-clinicas-consumos/orden-clinica/{ocid}', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'getByOrdenClinicaId']);
    Route::get('ordenes-clinicas-consumos', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'index']); 
    Route::get('ordenes-clinicas-consumos/{id}', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'show']);
   
});

# Ordenes Clinicas Consumos routes
Route::middleware(['basic.auth','check.role:Main Admin|Admon|Doctor|Enfermera'])->group(function () {
    Route::post('ordenes-clinicas-consumos', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'store']);
    Route::post('ordenes-clinicas-consumos/multiple', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'storeMultiple']);
    Route::put('ordenes-clinicas-consumos/{id}', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'update']);
    Route::delete('ordenes-clinicas-consumos/{id}', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'destroy']);
    Route::patch('ordenes-clinicas-consumos/{id}/cantidad', [\App\Http\Controllers\OrdenClinicaConsumoController::class, 'updateCantidad']);
});

# Dashboard routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('/dashboard/pacientes/total', [\App\Http\Controllers\DashboardController::class, 'getTotalPacientes']);
    Route::get('/dashboard/citas/ultimos-60-dias', [\App\Http\Controllers\DashboardController::class, 'getTotalCitasUltimos60Dias']);
    Route::get('/dashboard/citas/doctor/{doctorId}/ultimos-60-dias', [\App\Http\Controllers\DashboardController::class, 'getTotalCitasPorDoctorUltimos60Dias']);
    Route::get('/dashboard/ordenes-clinicas/ultimos-60-dias', [\App\Http\Controllers\DashboardController::class, 'getTotalOrdenesClinicasUltimos60Dias']);
    Route::get('/dashboard/consultas/fuera-horario/ultimos-60-dias', [\App\Http\Controllers\DashboardController::class, 'getTotalConsultasFueraDeHorarioUltimos60Dias']);
    Route::get('/dashboard/citas/upcoming', [\App\Http\Controllers\DashboardController::class, 'getLastCitasUpcoming']);
    Route::get('/dashboard/consultas/metricas/hombre-mujer', [\App\Http\Controllers\DashboardController::class, 'getMetrictPacientesConsultarHombreOMujer']);
    Route::get('/dashboard/citas/programadas', [\App\Http\Controllers\DashboardController::class, 'getLastCitasProgramadas']);
    Route::get('/dashboard/pacientes/ultimos-registrados', [\App\Http\Controllers\DashboardController::class, 'getLastPacientesRegistrados']);
    Route::get('/dashboard/doctores/horarios',[\App\Http\Controllers\DashboardController::class, 'getHorarioDoctores']);
    Route::get('/dashboard/consultas/ultimas-diez', [\App\Http\Controllers\DashboardController::class, 'getUltimasDiezConsultas']);
});

# Reports queue routes
Route::middleware(['basic.auth','check.role:Main Admin|Admon','check.permission:ver'])->group(function () {
    Route::get('/reports/queue/list', [\App\Http\Controllers\ReportsController::class, 'getListQueueReportsByMonthYear']);
    Route::get('/reports/queue/{uuid}', [\App\Http\Controllers\ReportsController::class, 'getQueuedReport']);
    Route::post('/reports/queue/generar-reporte-medico', [\App\Http\Controllers\ReportsController::class, 'dispatchGenerarReporteMedico']);
    Route::get('/reports/queue/download/{uuid}', [\App\Http\Controllers\ReportsController::class, 'downloadReport']);
});

# Reprotes generales routes
Route::middleware(['basic.auth','check.permission:ver'])->group(function () {
    Route::get('/reports/servicios', [\App\Http\Controllers\ReportsController::class, 'reporteServicios']);
    Route::get('/reports/servicios-enfermeria', [\App\Http\Controllers\ReportsController::class, 'reporteServiciosEnfermeria']);
    Route::get('/reports/unidad-emergencia', [\App\Http\Controllers\ReportsController::class, 'reporteUnidadDeEmergencia']);
    Route::get('/reports/consulta-ext-general-esp', [\App\Http\Controllers\ReportsController::class, 'reporteConsultaExtGeneralYEsp']);
    Route::get('/reports/pacientes/total-por-sexo', [\App\Http\Controllers\ReportsController::class, 'getTotalPacientesPorSexo']);
});

# Inventario de medicamentos (donativos). Roles en config/inventario.php
Route::middleware(['basic.auth', 'check.role:' . implode('|', config('inventario.roles.consultar')), 'check.permission:ver'])->group(function () {
    Route::get('/inventario/existencias', [\App\Http\Controllers\Inventario\InventarioController::class, 'existencias']);
    Route::get('/inventario/existencias/{medicamentoId}', [\App\Http\Controllers\Inventario\InventarioController::class, 'existenciaMedicamento']);
    Route::get('/inventario/operaciones', [\App\Http\Controllers\Inventario\InventarioController::class, 'operaciones']);
    Route::get('/inventario/operaciones/{id}', [\App\Http\Controllers\Inventario\InventarioController::class, 'operacion']);
    Route::get('/inventario/movimientos', [\App\Http\Controllers\Inventario\InventarioController::class, 'movimientos']);
    Route::get('/inventario/lotes', [\App\Http\Controllers\Inventario\InventarioController::class, 'lotes']);
    Route::get('/inventario/recetas', [\App\Http\Controllers\Inventario\InventarioController::class, 'recetasPaciente']);
    Route::get('/inventario/codigos/{codigo}', [\App\Http\Controllers\Inventario\CodigoBarrasController::class, 'buscar']);
    Route::get('/inventario/medicamentos/{medicamentoId}/codigos', [\App\Http\Controllers\Inventario\CodigoBarrasController::class, 'index']);
    Route::get('/inventario/donantes', [\App\Http\Controllers\Inventario\DonanteController::class, 'index']);
    Route::get('/inventario/donantes/{id}', [\App\Http\Controllers\Inventario\DonanteController::class, 'show']);
    Route::get('/reports/donativos/mensual', [\App\Http\Controllers\Inventario\InventarioController::class, 'reporteMensualDonativos']);
});

Route::middleware(['basic.auth', 'check.role:' . implode('|', config('inventario.roles.registrar')), 'check.permission:escribir'])->group(function () {
    Route::post('/inventario/donativos/entradas', [\App\Http\Controllers\Inventario\DonativoController::class, 'storeEntrada']);
    Route::post('/inventario/donativos/salidas', [\App\Http\Controllers\Inventario\DonativoController::class, 'storeSalida']);
    Route::post('/inventario/donantes', [\App\Http\Controllers\Inventario\DonanteController::class, 'store']);
    Route::put('/inventario/donantes/{id}', [\App\Http\Controllers\Inventario\DonanteController::class, 'update']);
    Route::patch('/inventario/medicamentos/{medicamentoId}/presentacion', [\App\Http\Controllers\Inventario\InventarioController::class, 'actualizarPresentacion']);
    Route::post('/inventario/medicamentos/{medicamentoId}/codigos', [\App\Http\Controllers\Inventario\CodigoBarrasController::class, 'store']);
});

Route::middleware(['basic.auth', 'check.role:' . implode('|', config('inventario.roles.cancelar')), 'check.permission:modificar'])->group(function () {
    Route::post('/inventario/operaciones/{id}/cancelar', [\App\Http\Controllers\Inventario\InventarioController::class, 'cancelar']);
    Route::delete('/inventario/donantes/{id}', [\App\Http\Controllers\Inventario\DonanteController::class, 'destroy']);
    Route::delete('/inventario/codigos/{id}', [\App\Http\Controllers\Inventario\CodigoBarrasController::class, 'destroy']);
});

