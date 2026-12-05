<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consultas', function (Blueprint $table) {
            $table->enum('tipo_consulta_origen', ['consulta', 'emergencia'])
                ->default('consulta')
                ->after('estatus');
            $table->index('tipo_consulta_origen');
        });
    }

    public function down(): void
    {
        Schema::table('consultas', function (Blueprint $table) {
            $table->dropIndex(['tipo_consulta_origen']);
            $table->dropColumn('tipo_consulta_origen');
        });
    }
};
