<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final class ApprovalWorkflowAccess
{
    public function authorize(User $actor, int $companyId, string $permission): void
    {
        if (! $actor->exists || ! $actor->can($permission) || ! Company::query()->whereKey($companyId)->where('status', 'active')->exists()) {
            throw new AuthorizationException('Approval workflow access denied.');
        }
        // Global administrators may configure a company, but may not waive reviewer independence.
        if (! $actor->hasRole('super-admin') && ! Employee::query()->where('user_id', $actor->getKey())->where('company_id', $companyId)->where('employment_status', 'active')->exists()) {
            throw new AuthorizationException('Approval company access denied.');
        }
    }

    public function eligible(int $userId, int $companyId, string $permission): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $user->can($permission)
            && Employee::query()->where('user_id', $userId)->where('company_id', $companyId)->where('employment_status', 'active')->exists();
    }
}
