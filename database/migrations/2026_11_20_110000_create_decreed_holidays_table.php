<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla de días no laborables decretados.
     *
     * RRHH carga manualmente los días declarados no laborables por el gobierno a
     * última hora, que no son fijos y pueden no estar en Google Calendar. Solo puede
     * haber un decreto por fecha.
     */
    public function up(): void
    {
        Schema::create('decreed_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('title');
            $table->timestamps();
        });
    }

    /**
     * Revierte la migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('decreed_holidays');
    }
};
