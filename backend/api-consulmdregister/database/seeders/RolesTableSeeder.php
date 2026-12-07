<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Role;


class RolesTableSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $roles = ['Admon', 'Main Admin', 'Doctor', 'Enfermera', 'Caja'];

        // firstOrCreate: la migración del rol Caja ya puede haberlo creado
        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role]);
        }

    }
}
