<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\ERP\Approval\ApprovalAdapterRegistry;
use App\Services\ERP\Approval\Leave\LeaveApprovalAdapter;
use App\Services\ERP\Approval\Leave\LeaveCancellationExecution;
use Illuminate\Support\ServiceProvider;

final class LeaveApprovalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(LeaveCancellationExecution::class);
        $this->app->singleton(ApprovalAdapterRegistry::class, static fn ($app): ApprovalAdapterRegistry => new ApprovalAdapterRegistry([$app->make(LeaveApprovalAdapter::class)]));
    }
}
