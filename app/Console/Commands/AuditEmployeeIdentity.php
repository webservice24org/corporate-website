<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\HRM\EmployeeIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditEmployeeIdentity extends Command
{
    protected $signature = 'employees:identity-audit {--apply : Clear only exact matching legacy employee IDs}';
    protected $description = 'Audit matching and conflicting user/HR employee IDs without changing HR records or photos';

    public function handle(): int
    {
        $matched = 0;
        $conflicting = 0;
        $cleared = 0;
        Employee::query()->whereNotNull('user_id')->with('user.profile')->chunkById(100, function ($employees) use (&$matched, &$conflicting, &$cleared) {
            foreach ($employees as $employee) {
                $legacy = $employee->user?->profile?->employee_id;
                if (!$legacy) {
                    continue;
                }
                if (strcasecmp(trim($legacy), trim($employee->employee_number)) !== 0) {
                    $conflicting++;
                    $this->warn("Different legacy ID: employee row #{$employee->id}; retained.");
                    continue;
                }
                $matched++;
                if ($this->option('apply')) {
                    $cleared += (int) DB::transaction(function () use ($employee) {
                        $current = Employee::query()->lockForUpdate()->find($employee->id);
                        return $current && EmployeeIdentity::clearMatchingLegacyNumber($current);
                    });
                }
            }
        });
        $this->info("Matching: {$matched}; different: {$conflicting}; cleared: {$cleared}.");
        if (!$this->option('apply')) {
            $this->info('Read-only preview. No data changed. Use --apply only after review and database backup.');
        }
        return self::SUCCESS;
    }
}
