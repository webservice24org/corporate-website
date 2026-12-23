<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('employee_attendance_policies') || !Schema::hasTable('employee_self_attendance_punches') || !Schema::hasTable('attendance_raw_punches') || !Schema::hasTable('notifications')) {
            throw new RuntimeException('Install Phase 7 and the existing ERP notifications module first.');
        }
        if (!Schema::hasTable('attendance_bell_settings')) {
            Schema::create('attendance_bell_settings', function(Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();
                $t->unsignedBigInteger('minimum_self_id');
                $t->unsignedBigInteger('minimum_raw_id');
                $t->dateTime('installed_at');
            });
        }
        if (!Schema::hasTable('attendance_bell_events')) {
            Schema::create('attendance_bell_events', function(Blueprint $t) {
                $t->id();
                $t->string('source',12);
                $t->unsignedBigInteger('source_id');
                $t->unsignedBigInteger('company_id')->index();
                $t->unsignedBigInteger('employee_id');
                $t->unsignedInteger('recipient_count')->default(0);
                $t->dateTime('created_at');
                $t->unique(['source','source_id'],'attendance_bell_source_uq');
            });
        }
        // No historical alert flood and no reset of a previously installed checkpoint.
        if (!DB::table('attendance_bell_settings')->where('id',1)->exists()) {
            DB::table('attendance_bell_settings')->insert([
                'id'=>1,'minimum_self_id'=>(int)DB::table('employee_self_attendance_punches')->max('id'),
                'minimum_raw_id'=>(int)DB::table('attendance_raw_punches')->max('id'),
                'installed_at'=>now('UTC')->format('Y-m-d H:i:s'),
            ]);
        }
    }
    public function down(): void { throw new RuntimeException('Attendance alert history and installation checkpoint must be retained.'); }
};
