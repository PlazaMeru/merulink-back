<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Audit trail of manual punch changes: who, when, why, and the values before/after.
     */
    public function up(): void
    {
        Schema::create('attendance_punch_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_punch_id')->constrained()->restrictOnDelete();
            // created | corrected | voided
            $table->string('action');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 255);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();

            $table->index(['attendance_punch_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_punch_audits');
    }
};
