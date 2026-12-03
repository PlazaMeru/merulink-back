<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds manual corrections to attendance punches.
     *
     * Punches are never deleted or updated in place: a correction voids the original
     * (voided_*) and creates a manual replacement that points to it (replaces_punch_id).
     * Manual punches have no device, so the device columns become nullable. The unique
     * index (device, device user, punched_at) does not block them because NULLs are
     * distinct in unique indexes (PostgreSQL and SQLite).
     */
    public function up(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->unsignedBigInteger('biometric_device_id')->nullable()->change();
            $table->string('device_user_id')->nullable()->change();

            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->foreignId('replaces_punch_id')->nullable()->constrained('attendance_punches')->nullOnDelete();
            // User who loaded a manual punch (null for biometric punches)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Drops the correction columns. The device columns stay nullable: manual punches
     * may already exist and are audit data that must not be deleted.
     */
    public function down(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('replaces_punch_id');
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason']);
        });
    }
};
