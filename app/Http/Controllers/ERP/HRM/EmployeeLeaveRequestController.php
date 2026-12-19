<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\HRM;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\LeaveCancellationRequest;
use App\Models\Approval\ApprovalAssignment;
use App\Services\Leave\LeaveCompanyAccess;
use App\Services\Leave\NativeLeaveWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EmployeeLeaveRequestController extends Controller
{
    public function __construct(private readonly LeaveCompanyAccess $access, private readonly NativeLeaveWorkflow $workflow) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $filters = $request->validate(['company_id' => ['nullable', 'integer', 'min:1'], 'leave_type_id' => ['nullable', 'integer', 'min:1'], 'status' => ['nullable', 'in:pending,approved,rejected,cancelled'], 'search' => ['nullable', 'string', 'max:100']]);
        $companies = $this->access->companies($actor, 'erp.leave-requests.view');
        if (! empty($filters['company_id'])) { $this->access->authorize($actor, (int) $filters['company_id'], 'erp.leave-requests.view'); }
        $query = EmployeeLeaveRequest::query()->whereIn('company_id', (clone $companies)->select('id'))->select(['id', 'employee_id', 'company_id', 'leave_type_id', 'start_date', 'end_date', 'duration_type', 'half_day_period', 'total_days', 'status', 'approved_by', 'rejected_by', 'created_at', 'state_revision', 'created_by', 'last_edited_by', 'approval_activation_id'])->with(['employee:id,user_id,employee_number,first_name,middle_name,last_name', 'company:id,name', 'leaveType:id,name,code,is_paid', 'approvedBy:id,name', 'rejectedBy:id,name']);
        if (! empty($filters['company_id'])) { $query->where('company_id', (int) $filters['company_id']); }
        if (! empty($filters['leave_type_id'])) { $query->where('leave_type_id', (int) $filters['leave_type_id']); }
        if (! empty($filters['status'])) { $query->where('status', $filters['status']); }
        if (! empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->whereHas('employee', function ($q) use ($search): void { $q->where(function ($names) use ($search): void { $names->where('employee_number', 'like', $search)->orWhere('first_name', 'like', $search)->orWhere('last_name', 'like', $search); }); });
        }

        $query->whereHas('employee', fn ($q) => $q->whereColumn('employees.company_id', 'employee_leave_requests.company_id'))->whereHas('leaveType', fn ($q) => $q->whereColumn('leave_types.company_id', 'employee_leave_requests.company_id'));
        $page = $query->orderByDesc('id')->paginate(20)->withQueryString();
        foreach ($page->items() as $row) {
            $person = $row->employee;
            $excluded = array_filter([$person->getAttribute('user_id'), $row->getAttribute('created_by'), $row->getAttribute('last_edited_by')], static fn ($value): bool => $value !== null);
            $independent = ! in_array((int) $actor->getKey(), array_map('intval', $excluded), true);
            $shared = DB::table('approval_requests')->where('company_id', $row->getAttribute('company_id'))->where('source_type', 'hrm.leave_request')->where('source_id', $row->getKey())->exists();
            $row->setAttribute('can_approve', $row->getAttribute('approval_activation_id') === null && ! $shared && $independent && $row->getAttribute('created_by') !== null && $row->getAttribute('last_edited_by') !== null && $actor->can('erp.leave-requests.approve'));
            $row->setAttribute('can_reject', $row->getAttribute('approval_activation_id') === null && ! $shared && $independent && $actor->can('erp.leave-requests.reject'));
        }
        return Inertia::render('ERP/HRM/Leave/Requests/Index', ['leaveRequests' => $page, 'companies' => (clone $companies)->where('status', 'active')->orderBy('name')->get(['id', 'name']), 'leaveTypes' => LeaveType::query()->whereIn('company_id', (clone $companies)->select('id'))->where('status', 'active')->orderBy('name')->get(['id', 'company_id', 'name', 'code']), 'filters' => $filters]);
    }

    public function create(Request $request): Response
    {
        $companies = $this->access->companies($this->actor($request), 'erp.leave-requests.create')->where('status', 'active');

        return Inertia::render('ERP/HRM/Leave/Requests/Create', ['employees' => Employee::query()->whereIn('company_id', (clone $companies)->select('id'))->where('employment_status', 'active')->orderBy('first_name')->get(['id', 'company_id', 'employee_number', 'first_name', 'middle_name', 'last_name']), 'leaveTypes' => LeaveType::query()->whereIn('company_id', (clone $companies)->select('id'))->where('status', 'active')->orderBy('name')->get(['id', 'company_id', 'name', 'code', 'annual_allowance', 'is_paid', 'allow_half_day', 'requires_attachment'])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $file = $request->file('attachment');
        if ($file !== null && ! $file instanceof \Illuminate\Http\UploadedFile) { abort(422); }
        $this->workflow->create($this->actor($request), $request->except(['_token', 'attachment']), $file);

        return redirect()->route('erp.leave-requests.index')->with('success', 'Leave request submitted.');
    }

    public function show(Request $request, EmployeeLeaveRequest $leaveRequest): Response
    {
        $row = $this->visible($request, $leaveRequest);
        $companyId = (int) $row->getAttribute('company_id');
        $row->load(['employee:id,company_id,user_id,employee_number,first_name,middle_name,last_name,branch_id,department_id,designation_id', 'employee.company:id,name', 'employee.branch' => fn ($q) => $q->where('company_id', $companyId)->select('id', 'name'), 'employee.department' => fn ($q) => $q->where('company_id', $companyId)->select('id', 'name'), 'employee.designation' => fn ($q) => $q->where('company_id', $companyId)->select('id', 'name'), 'leaveType:id,company_id,name,code,is_paid,annual_allowance', 'approvedBy:id,name', 'rejectedBy:id,name', 'cancelledBy:id,name']);
        $actor = $this->actor($request);
        $employee = $row->employee;
        $excluded = array_filter([$employee->getAttribute('user_id'), $row->getAttribute('created_by'), $row->getAttribute('last_edited_by')], static fn ($v): bool => $v !== null);
        $independent = ! in_array((int) $actor->getKey(), array_map('intval', $excluded), true);
        $shared = DB::table('approval_requests')->where('company_id', $companyId)->where('source_type', 'hrm.leave_request')->where('source_id', $row->getKey())->exists();
        $payload = $row->toArray(); $payload['attachment'] = $row->getAttribute('attachment') === null ? null : 'available';
        unset($payload['attachment_disk'], $payload['attachment_hash'], $payload['approval_activation_id']);
        $approval = ApprovalRequest::query()->where('company_id', $companyId)->where('source_type', 'hrm.leave_request')->where('source_id', $row->getKey())->orderByDesc('id')->first();
        $participant = $approval !== null && ((int) $actor->getKey() === (int) $approval->getAttribute('maker_id') || ApprovalAssignment::query()->where('company_id', $companyId)->where('request_id', $approval->getKey())->where('user_id', $actor->getKey())->exists());
        $cancellationUrl = null;
        if ($approval !== null && $approval->getAttribute('state') === 'approved' && $actor->can('erp.leave-cancellations.view')) {
            $proposal = LeaveCancellationRequest::query()->where('company_id', $companyId)->where('leave_request_id', $row->getKey())->whereIn('state', ['draft', 'pending', 'approved', 'posted'])->where(function ($query) use ($actor): void { $query->where('maker_id', $actor->getKey())->orWhere('reviewer_id', $actor->getKey()); })->orderByDesc('id')->first();
            if ($proposal !== null) {
                $cancellationUrl = '/erp/leave-cancellations/'.$proposal->getKey().'?company_id='.$companyId;
            } elseif ($row->getAttribute('status') === 'approved' && $actor->can('erp.leave-cancellations.create') && $actor->can('erp.leave-requests.cancel')) {
                $cancellationUrl = '/erp/leave-cancellations/create?company_id='.$companyId.'&leave_id='.$row->getKey();
            }
        }
        $integration = ['native_state' => (string) $row->getAttribute('status'), 'required' => $row->getAttribute('approval_activation_id') !== null, 'state' => $approval === null ? 'awaiting_submission' : $approval->getAttribute('state'),
            'request_url' => $approval !== null && $participant && $actor->can('erp.approval-inbox.view') ? '/erp/approvals/'.$approval->getKey().'?company_id='.$companyId : null,
            'cancellation_url' => $cancellationUrl, 'can_submit' => $approval === null && $row->getAttribute('status') === 'pending' && $row->getAttribute('approval_activation_id') !== null && (int) $actor->getKey() === (int) $row->getAttribute('created_by') && $actor->can('erp.leave-requests.create')];

        return Inertia::render('ERP/HRM/Leave/Requests/Show', ['leaveRequest' => $payload, 'canApprove' => $row->getAttribute('approval_activation_id') === null && ! $shared && $independent && $row->getAttribute('created_by') !== null && $row->getAttribute('last_edited_by') !== null && $actor->can('erp.leave-requests.approve'), 'canReject' => $row->getAttribute('approval_activation_id') === null && ! $shared && $independent && $actor->can('erp.leave-requests.reject'), 'canCancel' => ! $shared && $actor->can('erp.leave-requests.cancel'), 'legacyMakerUnknown' => $row->getAttribute('created_by') === null, 'integration' => $integration]);
    }

    public function approve(Request $request, EmployeeLeaveRequest $leaveRequest): RedirectResponse
    {
        return $this->decide($request, $leaveRequest, 'approve');
    }

    public function reject(Request $request, EmployeeLeaveRequest $leaveRequest): RedirectResponse
    {
        return $this->decide($request, $leaveRequest, 'reject');
    }

    public function cancel(Request $request, EmployeeLeaveRequest $leaveRequest): RedirectResponse
    {
        return $this->decide($request, $leaveRequest, 'cancel');
    }

    private function decide(Request $request, EmployeeLeaveRequest $row, string $action): RedirectResponse
    {
        $data = $request->validate(['state_revision' => ['required', 'integer', 'min:1'], 'rejection_reason' => ['nullable', 'string', 'max:2000'], 'cancellation_reason' => ['nullable', 'string', 'max:2000']]);
        $reason = $action === 'reject' ? ($data['rejection_reason'] ?? null) : ($data['cancellation_reason'] ?? null);
        $this->workflow->decide($this->actor($request), (int) $row->getKey(), (int) $data['state_revision'], $action, $reason);

        return back()->with('success', 'Leave decision, balance and attendance updates committed together.');
    }

    public function download(Request $request, EmployeeLeaveRequest $leaveRequest): StreamedResponse
    {
        $row = $this->visible($request, $leaveRequest);
        abort_if($row->getAttribute('attachment') === null, 404);
        $this->workflow->attachment($row, true);
        $disk = $row->getAttribute('attachment_disk') ?? 'public'; $path = (string) $row->getAttribute('attachment');

        return Storage::disk($disk)->download($path, 'leave-attachment.'.pathinfo($path, PATHINFO_EXTENSION), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function visible(Request $request, EmployeeLeaveRequest $row): EmployeeLeaveRequest
    {
        $companyId = (int) $row->getAttribute('company_id'); $this->access->authorize($this->actor($request), $companyId, 'erp.leave-requests.view');
        Employee::query()->where('company_id', $companyId)->findOrFail($row->getAttribute('employee_id'));
        LeaveType::query()->where('company_id', $companyId)->findOrFail($row->getAttribute('leave_type_id'));

        return $row;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user(); abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
