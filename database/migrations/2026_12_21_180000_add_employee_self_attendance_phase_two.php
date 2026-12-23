<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('employees', 'self_attendance_enabled')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->boolean('self_attendance_enabled')->default(false);
            });
        }
        if (!Schema::hasTable('employee_self_attendance_punches')) {
            Schema::create('employee_self_attendance_punches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->restrictOnDelete();
                $table->foreignId('employee_id')->constrained()->restrictOnDelete();
                $table->foreignId('shift_id')->constrained('attendance_shifts')->restrictOnDelete();
                $table->date('attendance_date');
                $table->string('direction', 12);
                $table->dateTime('punched_at');
                $table->string('timezone', 64);
                $table->string('status', 30)->default('phase2_trial');
                $table->unique(['employee_id', 'attendance_date', 'direction'], 'self_attendance_day_direction_unique');
                $table->index(['company_id', 'attendance_date']);
            });
        }
    }

    public function down(): void
    {
        // Never silently remove attendance evidence or employee configuration.
        throw new RuntimeException('Phase 2 attendance data is retained. Use the safe source rollback and an audited database restore if necessary.');
    }
};
