<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Request-scoped internal callback permit; never hydrated from HTTP input. */
final class LeaveCancellationExecution
{
    /** @var array{actor: int, request: int, leave: int}|null */
    private ?array $active = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(User $actor, int $requestId, int $leaveId, Closure $operation): mixed
    {
        if ($this->active !== null || DB::transactionLevel() < 1) {
            throw new AuthorizationException('Cancellation execution requires a non-reentrant company transaction.');
        }
        $this->active = ['actor' => (int) $actor->getKey(), 'request' => $requestId, 'leave' => $leaveId];
        try {
            return $operation();
        } finally {
            $this->active = null;
        }
    }

    public function assert(User $actor, int $requestId, int $leaveId): void
    {
        if ($this->active !== ['actor' => (int) $actor->getKey(), 'request' => $requestId, 'leave' => $leaveId] || DB::transactionLevel() < 1) {
            throw new AuthorizationException('Use the cancellation application coordinator instead of the native callback.');
        }
    }
}
