<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds on-demand sync tracking to biometric devices.
     *
     * The server never connects to the sync worker: the web sets sync_requested_at and the
     * worker picks it up on its next heartbeat. last_seen_at is the last contact from the
     * worker (heartbeat or punch batch); last_sync_at stays "a full download finished".
     */
    public function up(): void
    {
        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->timestamp('sync_requested_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('biometric_devices', function (Blueprint $table) {
            $table->dropColumn(['sync_requested_at', 'last_seen_at']);
        });
    }
};
