<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // La tabla ya existe por la migración de 2025. Solo se recrea con el esquema nuevo si está vacía:
        // nunca se borran movimientos registrados.
        if (Schema::hasTable('movimientos_consumos')) {
            if (DB::table('movimientos_consumos')->exists()) {
                return;
            }
            Schema::drop('movimientos_consumos');
        }
        Schema::create('movimientos_consumos', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('consumible_id');
            $table->enum('tipo_movimiento', ['entrada', 'salida', 'ajuste']);
            $table->integer('cantidad');
            $table->integer('cantidad_anterior');
            $table->integer('cantidad_nueva');
            $table->decimal('precio_unitario', 8, 2)->nullable();
            $table->decimal('costo_unitario', 8, 2)->nullable();
            $table->string('motivo')->nullable();
            $table->string('referencia_tipo')->nullable();
            $table->unsignedBigInteger('referencia_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('consumible_id')->references('id')->on('consumibles');
            $table->foreign('user_id')->references('id')->on('users');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // Sin acción: revertir no debe borrar la bitácora de movimientos (la tabla existe desde 2025)
    }
};
