<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $table = 'employee_self_attendance_punches';
        if (!Schema::hasTable($table)) {
            throw new RuntimeException('Install Phase 2 before Phase 3.');
        }
        // Never modify existing role assignments or strip permissions silently.
        $role = Role::findOrCreate('employee', 'web');
        if ($role->permissions()->exists()) {
            throw new RuntimeException('The existing Employee role has permissions. Review it in Roles & Permissions before installing; no permissions were changed.');
        }
        // Individually guarded for safe retry after an interrupted additive migration.
        $columns = [
            'latitude' => fn (Blueprint $t) => $t->decimal('latitude', 9, 6)->nullable(),
            'longitude' => fn (Blueprint $t) => $t->decimal('longitude', 10, 6)->nullable(),
            'accuracy_m' => fn (Blueprint $t) => $t->decimal('accuracy_m', 10, 2)->nullable(),
            'selfie_path' => fn (Blueprint $t) => $t->string('selfie_path', 255)->nullable(),
            'selfie_bytes' => fn (Blueprint $t) => $t->unsignedInteger('selfie_bytes')->nullable(),
            'selfie_sha256' => fn (Blueprint $t) => $t->string('selfie_sha256', 64)->nullable(),
            'evidence_received_at' => fn (Blueprint $t) => $t->dateTime('evidence_received_at')->nullable(),
        ];
        foreach ($columns as $name => $definition) {
            if (!Schema::hasColumn($table, $name)) {
                Schema::table($table, $definition);
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Evidence and role data are retained. Use source rollback; never drop attendance evidence automatically.');
    }
};
