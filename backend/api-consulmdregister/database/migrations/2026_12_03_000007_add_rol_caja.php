<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Rol CAJA: registra entradas y salidas de donativos (ver + escribir). Se crea aquí para que
        // exista en servidores ya sembrados; RolesTableSeeder también lo crea en instalaciones nuevas.
        $rolId = DB::table('roles')->where('name', 'Caja')->value('id');
        if (!$rolId) {
            $rolId = DB::table('roles')->insertGetId([
                'name' => 'Caja',
                'description' => 'Caja / recepción: entradas y salidas de inventario',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $permisos = DB::table('permissions')->whereIn('name', ['ver', 'escribir'])->pluck('id');
        foreach ($permisos as $permisoId) {
            $existe = DB::table('permissions_role')->where('role_id', $rolId)->where('permissions_id', $permisoId)->exists();
            if (!$existe) {
                DB::table('permissions_role')->insert([
                    'role_id' => $rolId,
                    'permissions_id' => $permisoId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Solo se elimina si ningún usuario tiene el rol
        $rolId = DB::table('roles')->where('name', 'Caja')->value('id');
        if ($rolId && !DB::table('role_user')->where('role_id', $rolId)->exists()) {
            DB::table('permissions_role')->where('role_id', $rolId)->delete();
            DB::table('roles')->where('id', $rolId)->delete();
        }
    }
};
