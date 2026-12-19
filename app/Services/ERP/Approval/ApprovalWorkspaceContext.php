<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final class ApprovalWorkspaceContext
{
    public function __construct(private readonly ApprovalWorkflowAccess $access) {}

    /** @return array{companies: list<array{id: int, name: string, code: string}>, company: array{id: int, name: string, code: string}|null} */
    public function resolve(User $actor, string $permission, ?int $companyId): array
    {
        if (! $actor->can($permission)) {
            throw new AuthorizationException;
        }
        $query = Company::query()->where('status', 'active');
        if (! $actor->hasRole('super-admin')) {
            $query->whereIn('id', Employee::query()->where('user_id', $actor->getKey())->where('employment_status', 'active')->select('company_id'));
        }
        $rows = $query->orderBy('id')->limit(200)->get();
        if ($companyId === null && ! $actor->hasRole('super-admin')) {
            $first = $rows->first();
            $companyId = $first === null ? null : (int) $first->getKey();
        }
        $company = null;
        if ($companyId !== null) {
            $this->access->authorize($actor, $companyId, $permission);
            $company = Company::query()->findOrFail($companyId);
            if (! $rows->contains('id', $companyId)) {
                $rows->push($company);
            }
        }
        $companies = [];
        foreach ($rows as $row) {
            $companies[] = ['id' => (int) $row->getKey(), 'name' => (string) $row->getAttribute('name'), 'code' => (string) $row->getAttribute('code')];
        }

        return ['companies' => $companies, 'company' => $company === null ? null : ['id' => (int) $company->getKey(), 'name' => (string) $company->getAttribute('name'), 'code' => (string) $company->getAttribute('code')]];
    }
}
