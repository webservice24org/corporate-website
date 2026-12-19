<?php

declare(strict_types=1);

namespace App\Services\Leave;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

final class LeaveCompanyAccess
{
    /** @return Builder<Company> */
    public function companies(User $actor, string $permission): Builder
    {
        if (! $actor->exists || ! $actor->can($permission)) {
            throw new AuthorizationException('Leave permission required.');
        }
        $query = Company::query();
        if (! $actor->hasRole('super-admin')) {
            $query->whereIn('id', Employee::query()->where('user_id', $actor->getKey())->where('employment_status', 'active')->select('company_id'));
        }

        return $query;
    }

    public function authorize(User $actor, int $companyId, string $permission, bool $writing = false): Company
    {
        $company = $this->companies($actor, $permission)->whereKey($companyId)->first();
        if ($company === null || ($writing && $company->getAttribute('status') !== 'active')) {
            throw new AuthorizationException('Leave company access denied.');
        }

        return $company;
    }
}
