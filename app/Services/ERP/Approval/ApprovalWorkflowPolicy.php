<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Department;
use Illuminate\Validation\ValidationException;

/** Closed schema for the first adapter contract. No expressions or role-name execution. */
final class ApprovalWorkflowPolicy
{
    public const SOURCE = 'hrm.leave_request';

    public function day(string $value): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > '9999-12-31') {
            $this->fail('Use a valid ISO business date.');
        }

        return $value;
    }

    public function days(mixed $value): int
    {
        if (! is_string($value) || ! preg_match('/\A(?:0|[1-9][0-9]{0,3})(?:\.[0-9]{1,2})?\z/', $value)) {
            $this->fail('Leave days must be an unsigned exact decimal string with at most two decimals.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    /** @param array<string, mixed> $input
     * @return array{min_days: string, max_days: string, department_ids: list<int>}
     */
    public function conditions(array $input, int $companyId): array
    {
        if (array_diff(array_keys($input), ['min_days', 'max_days', 'department_ids']) !== []) {
            $this->fail('Unsupported workflow condition.');
        }
        $min = $this->days($input['min_days'] ?? '0.00');
        $max = $this->days($input['max_days'] ?? '9999.99');
        if ($min > $max) {
            $this->fail('Minimum days cannot exceed maximum days.');
        }
        $ids = $this->ids($input['department_ids'] ?? [], true);
        if ($ids !== [] && Department::query()->where('company_id', $companyId)->whereIn('id', $ids)->count() !== count($ids)) {
            $this->fail('Workflow departments must belong to the company.');
        }

        return ['min_days' => $this->decimal($min), 'max_days' => $this->decimal($max), 'department_ids' => $ids];
    }

    /** @return list<int> */
    public function ids(mixed $input, bool $allowEmpty = false): array
    {
        if (! is_array($input) || ! array_is_list($input) || count($input) > 100 || (! $allowEmpty && $input === [])) {
            $this->fail('Use a bounded list of user or department IDs.');
        }
        $ids = [];
        foreach ($input as $id) {
            if (! is_int($id) || $id < 1 || in_array($id, $ids, true)) {
                $this->fail('IDs must be distinct positive integers.');
            }
            $ids[] = $id;
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** @param array{min_days: string, max_days: string, department_ids: list<int>} $a
     * @param  array{min_days: string, max_days: string, department_ids: list<int>}  $b
     */
    public function overlaps(array $a, array $b): bool
    {
        return $this->days($a['min_days']) <= $this->days($b['max_days']) && $this->days($b['min_days']) <= $this->days($a['max_days'])
            && ($a['department_ids'] === [] || $b['department_ids'] === [] || array_intersect($a['department_ids'], $b['department_ids']) !== []);
    }

    private function decimal(int $value): string
    {
        return intdiv($value, 100).'.'.str_pad((string) ($value % 100), 2, '0', STR_PAD_LEFT);
    }

    public function fail(string $message): never
    {
        throw ValidationException::withMessages(['workflow' => $message]);
    }
}
