<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Approval;

use App\Http\Controllers\Controller;
use App\Models\Approval\LeaveCancellationCompensation;
use App\Models\Approval\LeaveCancellationEvent;
use App\Models\Approval\LeaveCancellationRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\User;
use App\Services\ERP\Approval\Leave\LeaveCancellationAttendanceEvidence;
use App\Services\ERP\Approval\Leave\LeaveCancellationSource;
use App\Services\ERP\Approval\Leave\LeaveCancellationWorkflow;
use App\Services\Leave\LeaveCompanyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class LeaveCancellationController extends Controller
{
    public function __construct(private readonly LeaveCompanyAccess $access, private readonly LeaveCancellationWorkflow $workflow, private readonly LeaveCancellationSource $sources) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'min:1'], 'state' => ['nullable', 'in:draft,pending,approved,rejected,withdrawn,posted']]);
        $context = $this->context($actor, empty($data['company_id']) ? null : (int) $data['company_id']);
        $rows = []; $pagination = null; $state = $data['state'] ?? null;
        if ($context['company'] !== null) {
            $query = LeaveCancellationRequest::query()->where('company_id', $context['company']['id'])->where(function ($query) use ($actor): void { $query->where('maker_id', $actor->getKey())->orWhere('reviewer_id', $actor->getKey()); });
            if ($state !== null) { $query->where('state', $state); }
            $page = $query->orderByDesc('id')->simplePaginate(20)->withQueryString();
            foreach ($page->items() as $row) {
                $rows[] = ['id' => (int) $row->getKey(), 'leave_request_id' => (int) $row->getAttribute('leave_request_id'), 'state' => (string) $row->getAttribute('state'), 'revision' => (int) $row->getAttribute('revision'), 'maker_id' => (int) $row->getAttribute('maker_id'), 'reviewer_id' => (int) $row->getAttribute('reviewer_id')];
            }
            $pagination = ['previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(), 'page' => $page->currentPage()];
        }

        return Inertia::render('ERP/Approval/LeaveCancellations/Index', [...$context, 'rows' => $rows, 'state' => $state, 'pagination' => $pagination]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->actor($request);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'leave_id' => ['required', 'integer', 'min:1']]);
        $companyId = (int) $data['company_id']; $leaveId = (int) $data['leave_id'];
        $context = $this->context($actor, $companyId);
        $this->access->authorize($actor, $companyId, 'erp.leave-cancellations.create', true);
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.cancel', true);
        $source = DB::transaction(function () use ($actor, $companyId, $leaveId): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();

            return $this->sources->capture($actor, $companyId, $leaveId);
        });
        $native = EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($leaveId);
        $employees = Employee::query()->where('company_id', $companyId)->where('employment_status', 'active')->whereNotNull('user_id')->select('user_id');
        $reviewers = [];
        foreach (User::query()->whereIn('id', $employees)->orderBy('id')->limit(200)->get(['id', 'name']) as $user) {
            try {
                $this->sources->reviewer($companyId, (int) $user->getKey(), (int) $actor->getKey(), $source);
                $reviewers[] = ['id' => (int) $user->getKey(), 'name' => (string) $user->getAttribute('name')];
            } catch (AuthorizationException|ValidationException) { /* Choices never waive domain checks. */ }
        }

        return Inertia::render('ERP/Approval/LeaveCancellations/Form', [...$context, 'source' => ['id' => $leaveId, 'native_revision' => $source['native_state_revision'], 'start_date' => $native->getAttribute('start_date')->format('Y-m-d'), 'end_date' => $native->getAttribute('end_date')->format('Y-m-d'), 'total_days' => (string) $native->getAttribute('total_days')], 'reviewers' => $reviewers]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->only($request, ['company_id', 'leave_id', 'native_revision', 'reviewer_id', 'reason', 'key']);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'leave_id' => ['required', 'integer', 'min:1'], 'native_revision' => ['required', 'integer', 'min:1'], 'reviewer_id' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:2000'], 'key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,100}\z/']]);
        $result = $this->workflow->create($this->actor($request), (int) $data['company_id'], (int) $data['leave_id'], (int) $data['native_revision'], (int) $data['reviewer_id'], $data['reason'], $data['key']);

        return redirect('/erp/leave-cancellations/'.$result['request_id'].'?company_id='.$data['company_id'])->with('success', 'Cancellation proposal recorded. Original leave remains approved.');
    }

    public function show(Request $request, int $cancellation): Response
    {
        $actor = $this->actor($request);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1']]);
        $companyId = (int) $data['company_id'];
        $context = $this->context($actor, $companyId);
        $inspection = $this->workflow->inspect($actor, $companyId, $cancellation);
        $row = $inspection['row'];
        $state = (string) $row->getAttribute('state');
        $revision = (int) $row->getAttribute('revision');
        $application = null;

        if ($state === 'posted') {
            $receipt = LeaveCancellationCompensation::query()->where('company_id', $companyId)->where('request_id', $cancellation)->firstOrFail();
            $native = EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($row->getAttribute('leave_request_id'));
            $counts = app(LeaveCancellationAttendanceEvidence::class)->verify($native, $receipt->getAttribute('attendance_evidence'));
            $post = LeaveCancellationEvent::query()->where('company_id', $companyId)->where('request_id', $cancellation)->findOrFail($receipt->getAttribute('post_event_id'));
            $application = ['receipt_id' => (int) $receipt->getKey(), 'native_event_id' => (int) $receipt->getAttribute('native_event_id'), 'released_days' => $row->getAttribute('source_snapshot')['total_days'], 'attendance_reversed' => $counts['reversed'], 'attendance_preserved' => $counts['preserved'], 'posted_by' => (int) $receipt->getAttribute('actor_id'), 'posted_at' => CarbonImmutable::parse((string) $post->getRawOriginal('occurred_at'), 'UTC')->format(DATE_ATOM)];
        }
        $events = [];
        foreach (LeaveCancellationEvent::query()->where('company_id', $companyId)->where('request_id', $cancellation)->where('revision', '<=', $revision)->orderBy('revision')->get() as $event) {
            $events[] = ['revision' => (int) $event->getAttribute('revision'), 'actor_id' => (int) $event->getAttribute('actor_id'), 'action' => (string) $event->getAttribute('action'), 'reason' => $event->getAttribute('decision_reason'), 'occurred_at' => CarbonImmutable::parse((string) $event->getRawOriginal('occurred_at'), 'UTC')->format(DATE_ATOM)];
        }

        return Inertia::render('ERP/Approval/LeaveCancellations/Show', [
            ...$context,
            'cancellation' => [
                'id' => $cancellation,
                'leave_request_id' => (int) $row->getAttribute('leave_request_id'),
                'state' => $state,
                'revision' => $revision,
                'maker_id' => (int) $row->getAttribute('maker_id'),
                'reviewer_id' => (int) $row->getAttribute('reviewer_id'),
                'reason' => (string) $row->getAttribute('reason'),
                'total_days' => $row->getAttribute('source_snapshot')['total_days'],
            ],
            'events' => $events,
            'sourceIssue' => $inspection['sourceIssue'],
            'reviewerIssue' => $inspection['reviewerIssue'],
            'canSubmit' => $inspection['canSubmit'],
            'canWithdraw' => $inspection['canWithdraw'],
            'canApprove' => $inspection['canApprove'],
            'canReject' => $inspection['canReject'],
            'canPost' => $inspection['canPost'],
            'application' => $application,
        ]);
    }

    public function act(Request $request, int $cancellation): RedirectResponse
    {
        $this->only($request, ['company_id', 'revision', 'action', 'key', 'reason']);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:1'], 'action' => ['required', 'in:submit,approve,reject,withdraw,post'], 'key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,100}\z/'], 'reason' => ['nullable', 'string', 'max:2000']]);
        $this->workflow->act($this->actor($request), (int) $data['company_id'], $cancellation, (int) $data['revision'], $data['action'], $data['key'], $data['reason'] ?? null);

        $message = match ($data['action']) {
            'post' => 'Cancellation applied with balance, attendance and compensation evidence committed together.',
            'reject', 'withdraw' => 'Cancellation proposal closed. This action did not change leave, balance or attendance.',
            default => 'Cancellation review action recorded.',
        };

        return redirect('/erp/leave-cancellations/'.$cancellation.'?company_id='.$data['company_id'])->with('success', $message);
    }

    /** @return array<string, mixed> */
    private function context(User $actor, ?int $companyId): array
    {
        $query = $this->access->companies($actor, 'erp.leave-cancellations.view');
        if (! $actor->can('erp.leave-requests.view')) { throw new AuthorizationException('Native leave view permission is required.'); }
        $rows = $query->orderBy('id')->limit(200)->get();
        if ($companyId === null && ! $actor->hasRole('super-admin')) { $first = $rows->first(); $companyId = $first === null ? null : (int) $first->getKey(); }
        $company = null;
        if ($companyId !== null) {
            $company = $this->access->authorize($actor, $companyId, 'erp.leave-cancellations.view');
            $this->access->authorize($actor, $companyId, 'erp.leave-requests.view');
            if (! $rows->contains('id', $companyId)) { $rows->push($company); }
        }
        $companies = [];
        foreach ($rows as $row) { $companies[] = ['id' => (int) $row->getKey(), 'name' => (string) $row->getAttribute('name'), 'code' => (string) $row->getAttribute('code')]; }

        return ['companies' => $companies, 'company' => $company === null ? null : ['id' => (int) $company->getKey(), 'name' => (string) $company->getAttribute('name'), 'code' => (string) $company->getAttribute('code')]];
    }

    /** @param list<string> $allowed */
    private function only(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->except('_token')), $allowed) !== []) { throw ValidationException::withMessages(['workflow' => 'Unexpected cancellation review fields.']); }
    }

    private function actor(Request $request): User
    {
        $actor = $request->user(); abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
