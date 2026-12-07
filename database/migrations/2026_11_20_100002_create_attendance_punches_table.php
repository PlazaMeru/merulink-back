<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla de marcaciones crudas de asistencia.
     *
     * Las marcaciones son datos de auditoría: se guardan tal como las reporta el
     * dispositivo (hora local del equipo, sin conversión de zona horaria) y no se
     * eliminan al borrar el dispositivo. La combinación dispositivo + usuario del
     * dispositivo + fecha/hora es única para que reenviar un lote sea idempotente.
     */
    public function up(): void
    {
        Schema::create('attendance_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biometric_device_id')
                ->constrained()
                ->restrictOnDelete();
            // ID del usuario tal como está registrado en el dispositivo
            $table->string('device_user_id');
            // Nulo cuando el ID del dispositivo aún no está vinculado a un empleado
            $table->foreignId('employee_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();
            $table->dateTime('punched_at');
            // Método de verificación crudo reportado por el equipo (face, fingerprint, card, password...)
            $table->string('verify_method')->nullable();
            // Código crudo de estado de asistencia reportado por el equipo
            $table->unsignedSmallInteger('record_type')->nullable();
            // Origen de la marcación: 'biometric' (dispositivo) o 'manual' (edición futura)
            $table->string('source')->default('biometric');
            $table->timestamps();

            $table->unique(['biometric_device_id', 'device_user_id', 'punched_at']);
            $table->index(['employee_id', 'punched_at']);
            $table->index('punched_at');
        });
    }

    /**
     * Revierte la migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_punches');
    }
};
