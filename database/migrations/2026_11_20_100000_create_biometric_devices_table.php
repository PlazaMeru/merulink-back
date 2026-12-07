<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla de dispositivos biométricos (captahuellas / reconocimiento facial).
     *
     * Cada dispositivo se autentica contra la API con un token propio; solo se guarda
     * su hash SHA-256 (token_hash), nunca el token en texto plano.
     */
    public function up(): void
    {
        Schema::create('biometric_devices', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable()->unique();
            $table->string('location')->nullable();
            $table->string('token_hash', 64)->unique();
            $table->boolean('status')->default(true);
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Revierte la migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('biometric_devices');
    }
};
