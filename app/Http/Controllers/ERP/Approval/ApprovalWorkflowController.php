<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Approval;

use App\Http\Controllers\Controller;
use App\Models\Approval\ApprovalConfigurationEvent;
use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalVersion;
use App\Models\Approval\ApprovalVersionStep;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalConfigurationHistory;
use App\Services\ERP\Approval\ApprovalWorkflowAdministration;
use App\Services\ERP\Approval\ApprovalWorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ApprovalWorkflowController extends Controller
{
    public function __construct(
        private readonly ApprovalWorkspaceContext $context,
        private readonly ApprovalWorkflowAdministration $admin,
        private readonly ApprovalConfigurationHistory $history,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $context = $this->context($request);
        $rows = [];
        $pagination = null;
        if ($context['company'] !== null) {
            $page = ApprovalDefinition::query()->where('company_id', $context['company']['id'])->orderBy('id')->paginate(20)->withQueryString();
            foreach ($page->items() as $row) {
                $rows[] = $this->definition($row);
            }
            $pagination = ['previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(), 'page' => $page->currentPage()];
        }

        return Inertia::render('ERP/Approval/Workflows/Index', [...$context, 'rows' => $rows, 'pagination' => $pagination, 'canManage' => $actor->can('erp.approval-workflows.manage')]);
    }

    public function create(Request $request): Response
    {
        $context = $this->context($request);
        abort_unless($this->actor($request)->can('erp.approval-workflows.manage') && $context['company'] !== null, 403);

        return Inertia::render('ERP/Approval/Workflows/Form', [...$context, ...$this->choices($context['company']['id']), 'definition' => null, 'version' => null]);
    }

    public function show(Request $request, int $definition): Response
    {
        $context = $this->context($request);
        abort_unless($context['company'] !== null, 403);
        $actor = $this->actor($request);
        $row = ApprovalDefinition::query()->where('company_id', $context['company']['id'])->findOrFail($definition);
        $problem = null;
        try {
            $this->history->verify($row);
        } catch (ValidationException $exception) {
            $problem = (string) collect($exception->errors())->flatten()->first();
        }
        $versions = [];
        foreach (ApprovalVersion::query()->where('company_id', $context['company']['id'])->where('definition_id', $definition)->orderByDesc('version_number')->limit(100)->get() as $version) {
            $versions[] = $this->version($version);
        }
        $events = [];
        $historyPage = ApprovalConfigurationEvent::query()->where('company_id', $context['company']['id'])->where('definition_id', $definition)->orderByDesc('revision')->paginate(20, ['*'], 'history_page')->withQueryString();
        foreach ($historyPage->items() as $event) {
            $events[] = ['revision' => (int) $event->getAttribute('revision'), 'action' => (string) $event->getAttribute('action'), 'actor_id' => (int) $event->getAttribute('actor_id'), 'reason' => (string) $event->getAttribute('reason'), 'occurred_at' => CarbonImmutable::parse((string) $event->getRawOriginal('occurred_at'), 'UTC')->format(DATE_ATOM)];
        }

        return Inertia::render('ERP/Approval/Workflows/Show', [...$context, 'definition' => $this->definition($row), 'versions' => $versions, 'events' => $events, 'historyPagination' => ['previous' => $historyPage->previousPageUrl(), 'next' => $historyPage->nextPageUrl(), 'page' => $historyPage->currentPage()], 'problem' => $problem, 'canManage' => $problem === null && $actor->can('erp.approval-workflows.manage'), 'canPublish' => $problem === null && $actor->can('erp.approval-workflows.publish')]);
    }

    public function edit(Request $request, int $definition): Response
    {
        $context = $this->context($request);
        abort_unless($context['company'] !== null && $this->actor($request)->can('erp.approval-workflows.manage'), 403);
        $row = ApprovalDefinition::query()->where('company_id', $context['company']['id'])->findOrFail($definition);
        $this->history->verify($row);
        $selected = $request->validate(['version_id' => ['nullable', 'integer', 'min:1']]);
        $version = empty($selected['version_id']) ? null : ApprovalVersion::query()->where('company_id', $context['company']['id'])->where('definition_id', $definition)->where('state', 'draft')->findOrFail((int) $selected['version_id']);

        return Inertia::render('ERP/Approval/Workflows/Form', [...$context, ...$this->choices($context['company']['id']), 'definition' => $this->definition($row), 'version' => $version === null ? null : $this->version($version)]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $definition): RedirectResponse
    {
        return $this->save($request, $definition);
    }

    private function save(Request $request, ?int $definition): RedirectResponse
    {
        $context = $this->context($request);
        abort_unless($context['company'] !== null, 403);
        $input = $request->except(['company_id', '_token', '_method']);
        $version = $this->admin->save($this->actor($request), $context['company']['id'], $input, $definition);

        return redirect('/erp/approval-workflows/'.$version->getAttribute('definition_id').'?company_id='.$context['company']['id'])->with('success', 'Workflow draft saved. Review the version before publishing.');
    }

    public function publish(Request $request, int $definition): RedirectResponse
    {
        $context = $this->context($request);
        abort_unless($context['company'] !== null, 403);
        $data = $request->validate(['version_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:1'], 'hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'], 'reason' => ['required', 'string', 'max:2000']]);
        $this->admin->publish($this->actor($request), $context['company']['id'], $definition, (int) $data['version_id'], (int) $data['revision'], $data['hash'], $data['reason']);

        return back()->with('success', 'Workflow version published. Live source opt-in remains separate.');
    }

    public function toggle(Request $request, int $definition): RedirectResponse
    {
        $context = $this->context($request);
        abort_unless($context['company'] !== null, 403);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'enabled' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:2000']]);
        $this->admin->toggle($this->actor($request), $context['company']['id'], $definition, (int) $data['revision'], (bool) $data['enabled'], $data['reason']);

        return back()->with('success', 'Workflow availability updated. Existing requests retain their captured policy.');
    }

    /** @return array{companies: list<array{id: int, name: string, code: string}>, company: array{id: int, name: string, code: string}|null} */
    private function context(Request $request): array
    {
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'min:1']]);

        return $this->context->resolve($this->actor($request), 'erp.approval-workflows.view', empty($data['company_id']) ? null : (int) $data['company_id']);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function definition(ApprovalDefinition $row): array
    {
        return ['id' => (int) $row->getKey(), 'code' => (string) $row->getAttribute('code'), 'name' => (string) $row->getAttribute('name'), 'enabled' => (bool) $row->getAttribute('enabled'), 'revision' => (int) $row->getAttribute('revision')];
    }

    /** @return array<string, mixed> */
    private function version(ApprovalVersion $row): array
    {
        $steps = [];
        foreach (ApprovalVersionStep::query()->where('company_id', $row->getAttribute('company_id'))->where('version_id', $row->getKey())->orderBy('sequence')->get() as $step) {
            $steps[] = ['name' => (string) $step->getAttribute('name'), 'user_ids' => $step->getAttribute('approver_policy')['user_ids'] ?? []];
        }

        return ['id' => (int) $row->getKey(), 'version_number' => (int) $row->getAttribute('version_number'), 'state' => (string) $row->getAttribute('state'), 'effective_from' => $row->getAttribute('effective_from')->format('Y-m-d'), 'effective_until' => $row->getAttribute('effective_until')?->format('Y-m-d'), 'conditions' => $row->getAttribute('conditions'), 'hash' => (string) $row->getAttribute('payload_hash'), 'steps' => $steps];
    }

    /** @return array<string, mixed> */
    private function choices(int $companyId): array
    {
        $users = [];
        $departments = [];
        $members = User::query()->whereIn('id', Employee::query()->where('company_id', $companyId)->where('employment_status', 'active')->select('user_id'))->orderBy('name')->limit(501)->get();
        abort_if($members->count() > 500, 422, 'This company needs a paginated reviewer selector.');
        foreach ($members as $user) {
            if ($user->can('erp.leave-requests.approve')) {
                $users[] = ['id' => (int) $user->getKey(), 'name' => (string) $user->getAttribute('name')];
            }
        }
        foreach (Department::query()->where('company_id', $companyId)->orderBy('name')->limit(501)->get() as $department) {
            $departments[] = ['id' => (int) $department->getKey(), 'name' => (string) $department->getAttribute('name')];
        }
        abort_if(count($users) > 500 || count($departments) > 500, 422, 'This company needs paginated reviewer/department selectors.');

        return ['reviewers' => $users, 'departments' => $departments];
    }
}
