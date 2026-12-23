<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('employee_self_attendance_work_items')) {
            throw new RuntimeException('Install Phase 4 first.');
        }
        if (!Schema::hasTable('employee_self_attendance_reviews')) {
            Schema::create('employee_self_attendance_reviews', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('checkout_punch_id')->unique();
                $table->foreign('checkout_punch_id', 'self_review_out_fk')->references('id')->on('employee_self_attendance_punches')->restrictOnDelete();
                $table->unsignedBigInteger('checkin_punch_id')->nullable()->unique();
                $table->foreign('checkin_punch_id', 'self_review_in_fk')->references('id')->on('employee_self_attendance_punches')->restrictOnDelete();
                $table->foreignId('attendance_record_id')->nullable()->unique()->constrained('attendance_records')->restrictOnDelete();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('decision', 24);
                $table->text('note');
                $table->dateTime('reviewed_at');
                // Freeze the actual processor search window so later device logs cannot leak into adjacent days.
                $table->dateTime('window_start_utc')->nullable();
                $table->dateTime('window_end_utc')->nullable();
                $table->index(['decision', 'window_start_utc', 'window_end_utc'], 'self_review_windows_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Official attendance review history must be retained. Do not roll back the schema.');
    }
};
