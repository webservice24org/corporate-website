<?php

declare(strict_types=1);

namespace App\Services\ERP\Sales;

use App\Models\User;
use App\Models\SalesQuotation;
use App\Models\SalesOrder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SalesDocumentGuard
{
    public function __construct(
        private readonly SalesCompanyAccess $access,
        private readonly SalesDomainRegistry $registry,
    ) {}

    /** Scoped read; historical records remain readable in inactive companies. */
    public function view(User $actor, int $companyId, string $type, int $documentId): Model
    {
        $this->access->authorize($actor, $companyId, $this->registry->permission($type, 'view'));
        $model = $this->registry->model($type);

        return $model::query()->where('company_id', $companyId)->findOrFail($documentId);
    }

    /** Call before changing state, inside the SAME transaction as the change and event. */
    public function lockForAction(User $actor, int $companyId, string $type, int $documentId, string $action, ?string $reason = null): Model
    {
        if (in_array($action, ['view', 'create'], true)) {
            throw new InvalidArgumentException('Use a scoped read or the authorized creation service.');
        }
        $this->access->authorize($actor, $companyId, $this->registry->permission($type, $action), true);
        $model = $this->registry->model($type);
        $document = $model::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($documentId);
        $allowed = $this->allowedStates($type, $action);
        if (! in_array((string) $document->getAttribute('status'), $allowed, true)) {
            throw ValidationException::withMessages(['status' => 'This Sales action is not allowed in the current document state.']);
        }
        if (in_array($action, ['approve', 'credit-override'], true)) {
            $this->assertActionApprover($actor, $document, $action, $reason);
        }

        return $document;
    }

    /** Eligibility for a known quotation creator; the write guard still checks state and revision. */
    public function quotationApprovalMode(User $actor, SalesQuotation $document): ?string
    {
        $creator = $document->getAttribute('created_by');
        if ($creator === null || ! $actor->can('erp.sales-quotations.approve')) {
            return null;
        }
        if ((int) $creator !== (int) $actor->getKey()) {
            return 'independent';
        }

        return $actor->hasRole('super-admin') && config('sales-approval.quotation_super_admin_self_approval') === true
            ? 'super_admin_self' : null;
    }

    /** The optional creator exception applies only to credit authorization, never order approval. */
    public function canAuthorizeOwnOrderCredit(User $actor, SalesOrder $order): bool
    {
        $creator = $order->getAttribute('created_by');
        return $creator !== null && (int) $creator === (int) $actor->getKey()
            && $actor->hasRole('super-admin') && $actor->can('erp.sales-orders.credit-override')
            && $actor->can('erp.sales-orders.confirm')
            && config('sales-payment.super_admin_credit_authorization') === true
            && $order->getAttribute('approved_by') !== null
            && (int) $order->getAttribute('approved_by') !== (int) $creator
            && $order->getAttribute('approved_at') !== null;
    }

    /** Keep the existing maker/checker control everywhere except this narrow opt-in. */
    public function assertActionApprover(User $actor, Model $document, string $action, ?string $reason = null): void
    {
        if ($action === 'credit-override' && $document instanceof SalesOrder
            && $this->canAuthorizeOwnOrderCredit($actor, $document)) {
            $clean = trim($reason ?? '');
            if ($clean === '' || mb_strlen($clean) > 2000) {
                throw ValidationException::withMessages(['reason' => 'Super Admin credit authorization requires a reason of up to 2000 characters.']);
            }

            return;
        }
        if ($action === 'approve' && $document instanceof SalesQuotation
            && $this->quotationApprovalMode($actor, $document) === 'super_admin_self') {
            $clean = trim($reason ?? '');
            if ($clean === '' || mb_strlen($clean) > 2000) {
                throw ValidationException::withMessages(['reason' => 'Super Admin self-approval requires a reason of up to 2000 characters.']);
            }

            return;
        }

        $this->assertIndependentApprover($actor, $document);
    }

    public function assertIndependentApprover(User $actor, Model $document): void
    {
        $creator = $document->getAttribute('created_by');
        if ($creator === null || (int) $creator === (int) $actor->getKey()) {
            throw new AuthorizationException('Approval requires a different actor and an identifiable document creator.');
        }
    }

    public function assertRevision(Model $document, int $expectedRevision): void
    {
        if ($expectedRevision < 1 || (int) $document->getAttribute('revision') !== $expectedRevision) {
            throw ValidationException::withMessages(['revision' => 'This Sales document changed. Reload it before saving.']);
        }
    }

    /** @return list<string> */
    private function allowedStates(string $type, string $action): array
    {
        return match ($action) {
            'edit' => ['draft'],
            'submit' => ['draft'],
            'approve', 'reject' => ['submitted'],
            'send' => ['approved'],
            'accept', 'expire' => ['sent'],
            'confirm' => ['approved'],
            'close' => $type === 'order' ? ['delivered', 'cancelled'] : ['delivered'],
            'credit-override' => ['approved'],
            'allocate', 'reverse' => ['posted'],
            'inspect' => ['draft'],
            'post' => $type === 'return' ? ['inspected'] : ['draft'],
            'issue' => ['draft'],
            'cancel' => match ($type) {
                'quotation' => ['draft', 'submitted', 'approved', 'sent'],
                'order' => ['draft', 'submitted', 'approved', 'confirmed', 'partially_delivered'],
                default => ['draft'],
            },
            default => throw new InvalidArgumentException('Unsupported guarded Sales action.'),
        };
    }
}
