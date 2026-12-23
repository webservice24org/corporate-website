<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('employee_self_attendance_reviews') || !Schema::hasTable('self_attendance_monthly_reports')
            || !Schema::hasTable('business_notification_deliveries')) {
            throw new RuntimeException('Phase 6 and existing business notifications are required.');
        }
        if (!Schema::hasTable('employee_attendance_policies')) {
            Schema::create('employee_attendance_policies', function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained()->restrictOnDelete();
                $t->foreignId('employee_id')->constrained()->restrictOnDelete();
                $t->date('effective_from');
                $t->string('mode', 16);
                $t->string('location_mode', 16);
                $t->decimal('latitude', 10, 7)->nullable();
                $t->decimal('longitude', 11, 7)->nullable();
                $t->unsignedInteger('radius_m')->nullable();
                $t->boolean('notifications_enabled')->default(false);
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->string('note', 1000);
                $t->dateTime('created_at');
                $t->unique(['company_id','employee_id','effective_from'], 'emp_att_policy_date_uq');
            });
        }
        if (!Schema::hasTable('employee_attendance_notification_events')) {
            Schema::create('employee_attendance_notification_events', function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained()->restrictOnDelete();
                $t->foreignId('employee_id')->constrained()->restrictOnDelete();
                $t->foreignId('policy_id')->constrained('employee_attendance_policies')->restrictOnDelete();
                $t->date('attendance_date');
                $t->string('event', 80);
                $t->dateTime('created_at');
                $t->unique(['company_id','employee_id','attendance_date','event'], 'emp_att_event_day_uq');
            });
        }
    }
    public function down(): void { throw new RuntimeException('Production policy and notification audit history must be retained.'); }
};
