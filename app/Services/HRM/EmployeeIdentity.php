<?php

declare(strict_types=1);

namespace App\Services\HRM;

use App\Models\Employee;
use App\Models\UserProfile;

final class EmployeeIdentity
{
    /** Remove only the redundant identical ID; do not erase a distinct legacy value. */
    public static function clearMatchingLegacyNumber(Employee $employee): bool
    {
        if (!$employee->user_id) {
            return false;
        }
        $profile = UserProfile::query()->where('user_id', $employee->user_id)->lockForUpdate()->first();
        if (!$profile?->employee_id || strcasecmp(trim($profile->employee_id), trim($employee->employee_number)) !== 0) {
            return false;
        }
        return (bool) $profile->update(['employee_id' => null]);
    }
}
