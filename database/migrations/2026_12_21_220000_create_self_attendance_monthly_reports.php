<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('employee_self_attendance_reviews')) {
            throw new RuntimeException('Install Phase 5 first.');
        }
        if (!Schema::hasTable('self_attendance_monthly_reports')) {
            Schema::create('self_attendance_monthly_reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->restrictOnDelete();
                $table->date('month_start');
                $table->unsignedInteger('revision');
                $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('finalized_at');
                $table->text('note');
                // Immutable, image-free evidence and official attendance snapshot.
                $table->longText('snapshot');
                $table->string('snapshot_sha256', 64);
                $table->unique(['company_id', 'month_start', 'revision'], 'self_month_report_version_uq');
            });
        }
        if (!Schema::hasTable('self_attendance_photo_cleanup')) {
            Schema::create('self_attendance_photo_cleanup', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('report_id');
                $table->foreign('report_id', 'self_cleanup_report_fk')->references('id')->on('self_attendance_monthly_reports')->restrictOnDelete();
                $table->unsignedBigInteger('punch_id');
                $table->foreign('punch_id', 'self_cleanup_punch_fk')->references('id')->on('employee_self_attendance_punches')->restrictOnDelete();
                $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('finished_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('expected_path', 255);
                $table->string('expected_sha256', 64);
                $table->unsignedInteger('expected_bytes');
                $table->string('status', 24); // queued, deleted, failed, missing, superseded
                $table->text('note');
                $table->text('result')->nullable();
                $table->dateTime('requested_at');
                $table->dateTime('finished_at')->nullable();
                $table->index(['punch_id','id'], 'self_cleanup_punch_attempt_idx');
                $table->index(['report_id','status'], 'self_cleanup_report_status_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Monthly report and cleanup history must be retained. Do not roll back these tables.');
    }
};
