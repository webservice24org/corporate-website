<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use LogicException;

final class ApprovalAdapterRegistry
{
    /** @var array<string, ApprovalSourceAdapter> */
    private array $adapters = [];

    /** @param list<ApprovalSourceAdapter> $adapters */
    public function __construct(array $adapters = [])
    {
        foreach ($adapters as $adapter) {
            $key = $adapter->key();
            if ($key !== ApprovalWorkflowPolicy::SOURCE || isset($this->adapters[$key])) {
                throw new LogicException('Unsupported or duplicate approval adapter registration.');
            }
            $this->adapters[$key] = $adapter;
        }
    }

    public function get(string $key): ApprovalSourceAdapter
    {
        return $this->adapters[$key] ?? throw new LogicException('No live adapter is registered for this approval source.');
    }
}
