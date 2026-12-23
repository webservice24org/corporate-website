<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('employee_self_attendance_punches')
            || !Schema::hasColumn('employee_self_attendance_punches', 'selfie_path')) {
            throw new RuntimeException('Install Phase 3 before Phase 4.');
        }

        if (!Schema::hasTable('employee_self_attendance_work_items')) {
            Schema::create('employee_self_attendance_work_items', function (Blueprint $table) {
                $table->id();
                // The checkout already owns employee, company, work date, shift and server time.
                $table->unsignedBigInteger('punch_id');
                $table->foreign('punch_id', 'self_attendance_work_punch_fk')
                    ->references('id')->on('employee_self_attendance_punches')->restrictOnDelete();
                $table->unsignedSmallInteger('position');
                $table->text('description');
                $table->string('status', 16);
                $table->unique(['punch_id', 'position'], 'self_attendance_work_position_unique');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Daily work history is retained. Use source rollback, not a destructive schema rollback.');
    }
};
