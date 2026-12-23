<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\HRM;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Attendance\EmployeeSelfAttendance;
use App\Services\Attendance\SelfAttendanceEvidence;
use App\Services\Attendance\SelfAttendanceWorkList;
use App\Services\Attendance\SelfAttendanceReview;
use App\Services\Attendance\AttendanceProcessor;
use App\Services\Attendance\SelfAttendancePhotoCleanup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class SelfAttendanceEvidenceController extends Controller
{
    public function index(Request $request, EmployeeSelfAttendance $attendance)
    {
        abort_unless($request->user()->hasRole('super-admin'), 403);
        $input = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'month' => ['nullable', 'date_format:Y-m'],
            'employee_number' => ['nullable', 'string', 'max:50'],
            'record_filter' => ['nullable', 'in:all,with_work,checkout_without_work,pending_review,reviewed'],
        ]);
        $month = $input['month'] ?? now('Asia/Dhaka')->format('Y-m');
        $recordFilter = $input['record_filter'] ?? 'all';
        $start = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $month)->startOfMonth();
        $rows = DB::table('employee_self_attendance_punches as p')
            ->join('employees as e', 'e.id', '=', 'p.employee_id')
            ->join('companies as c', 'c.id', '=', 'p.company_id')
            ->leftJoin(SelfAttendanceReview::TABLE.' as r', 'r.checkout_punch_id', '=', 'p.id')
            ->whereBetween('p.attendance_date', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->when(!empty($input['company_id']), fn ($q) => $q->where('p.company_id', $input['company_id']))
            ->when(!empty($input['employee_number']), fn ($q) => $q->where('e.employee_number', $input['employee_number']))
            ->when($recordFilter === 'with_work', fn ($q) => $q->where('p.direction', 'check_out')
                ->whereExists(fn ($sub) => $sub->selectRaw('1')->from(SelfAttendanceWorkList::TABLE.' as w')->whereColumn('w.punch_id', 'p.id')))
            ->when($recordFilter === 'checkout_without_work', fn ($q) => $q->where('p.direction', 'check_out')
                ->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from(SelfAttendanceWorkList::TABLE.' as w')->whereColumn('w.punch_id', 'p.id')))
            ->when($recordFilter === 'pending_review', fn ($q) => $q->where('p.direction', 'check_out')->whereNull('r.id'))
            ->when($recordFilter === 'reviewed', fn ($q) => $q->whereNotNull('r.id'))
            ->orderByDesc('p.punched_at')->orderByDesc('p.id')
            ->paginate(30, [
                'p.id', 'p.attendance_date', 'p.direction', 'p.punched_at', 'p.timezone', 'p.status',
                'p.latitude', 'p.longitude', 'p.accuracy_m', 'p.selfie_path', 'p.selfie_bytes',
                'e.employee_number', 'e.first_name', 'e.last_name', 'c.name as company', 'r.decision as review_decision',
            ])->withQueryString();
        $items = SelfAttendanceWorkList::forPunches($rows->getCollection()->pluck('id')->all());
        $photoStates = SelfAttendancePhotoCleanup::statusMap($rows->getCollection()->pluck('id')->all());
        $rows->through(fn ($row) => [
            'id' => $row->id, 'date' => $row->attendance_date,
            'employee_number' => $row->employee_number,
            'employee_name' => trim($row->first_name.' '.$row->last_name),
            'company' => $row->company, 'direction' => $row->direction,
            'time' => $attendance->localTime($row->punched_at, $row->timezone),
            'timezone' => $row->timezone, 'status' => $row->status,
            'latitude' => $row->latitude, 'longitude' => $row->longitude,
            'accuracy_m' => $row->accuracy_m, 'selfie_bytes' => $row->selfie_bytes,
            'selfie_status' => SelfAttendancePhotoCleanup::label($photoStates[$row->id] ?? null, $row->selfie_path),
            'selfie_url' => $row->selfie_path && ($photoStates[$row->id]->status ?? null) !== 'missing' ? route('erp.attendance.self-evidence.selfie', ['punch' => $row->id], false) : null,
            'review_decision' => $row->review_decision,
            'work_items' => SelfAttendanceWorkList::display($items, (int) $row->id),
        ]);
        $response = Inertia::render('ERP/HRM/Attendance/SelfEvidence/Index', [
            'punches' => $rows,
            'companies' => Company::query()->orderBy('name')->get(['id', 'name']),
            'filters' => ['company_id' => $input['company_id'] ?? '', 'month' => $month, 'employee_number' => $input['employee_number'] ?? '', 'record_filter' => $recordFilter],
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        return $response;
    }

    public function review(Request $request, int $punch, SelfAttendanceReview $reviews, EmployeeSelfAttendance $attendance)
    {
        abort_unless($request->user()->hasRole('super-admin'), 403);
        $ctx = $reviews->preview($request->user(), $punch);
        $photoStates = SelfAttendancePhotoCleanup::statusMap(array_values(array_filter([$ctx['out']->id, $ctx['in']?->id])));
        $punchData = fn ($row) => !$row ? null : [
            'id' => $row->id, 'direction' => $row->direction,
            'time' => $attendance->localTime($row->punched_at, $row->timezone), 'timezone' => $row->timezone,
            'latitude' => $row->latitude, 'longitude' => $row->longitude, 'accuracy_m' => $row->accuracy_m,
            'selfie_status' => SelfAttendancePhotoCleanup::label($photoStates[$row->id] ?? null, $row->selfie_path),
            'selfie_url' => $row->selfie_path && ($photoStates[$row->id]->status ?? null) !== 'missing' ? route('erp.attendance.self-evidence.selfie', ['punch' => $row->id], false) : null,
        ];
        $response = Inertia::render('ERP/HRM/Attendance/SelfEvidence/Review', [
            'checkout' => $punchData($ctx['out']), 'checkin' => $punchData($ctx['in']),
            'employee' => ['name' => trim($ctx['employee']->first_name.' '.$ctx['employee']->last_name),
                'number' => $ctx['employee']->employee_number, 'company' => $ctx['company']->name],
            'date' => $ctx['out']->attendance_date, 'work_items' => $ctx['work'],
            'shift' => $ctx['shift'] ? ['name' => $ctx['shift']->name, 'start' => $ctx['start']?->format('Y-m-d H:i:s'),
                'end' => $ctx['end']?->format('Y-m-d H:i:s'), 'timezone' => $ctx['tz']] : null,
            'official' => $ctx['record'] ? ['id' => $ctx['record']->id, 'status' => $ctx['record']->attendance_status,
                'source' => $ctx['record']->source, 'worked_minutes' => $ctx['record']->worked_minutes,
                'check_in' => $attendance->localTime($ctx['record']->getRawOriginal('check_in_at'), $ctx['tz']),
                'check_out' => $attendance->localTime($ctx['record']->getRawOriginal('check_out_at'), $ctx['tz'])] : null,
            'raw_count' => $ctx['raw']->count(), 'locked' => $ctx['locked'],
            'reasons' => $ctx['reasons'], 'can_retain' => (bool) $ctx['canRetain'],
            'token' => $ctx['token'],
            'review' => $ctx['review'] ? ['decision' => $ctx['review']->decision, 'note' => $ctx['review']->note,
                'time' => $attendance->localTime($ctx['review']->reviewed_at, $ctx['tz']),
                'official_id' => $ctx['review']->attendance_record_id] : null,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        return $response;
    }

    public function decide(Request $request, int $punch, SelfAttendanceReview $reviews, AttendanceProcessor $processor)
    {
        abort_unless($request->user()->hasRole('super-admin'), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected,existing_retained'],
            'note' => ['required', 'string', 'max:1000', 'regex:/[^\s\p{Z}\p{C}]/u'],
            'token' => ['required', 'string', 'size:64'],
        ]);
        $reviews->decide($request->user(), $punch, $data['decision'], $data['note'], $data['token'], $processor);
        return to_route('erp.attendance.self-evidence.review', ['punch' => $punch])
            ->with('success', $data['decision'] === 'approved' ? 'Self attendance approved and official record saved.' : 'Review saved. Official attendance was not changed.');
    }

    public function selfie(Request $request, int $punch, SelfAttendanceEvidence $evidence)
    {
        abort_unless($request->user()->hasRole('super-admin'), 403);
        $row = DB::table('employee_self_attendance_punches')->where('id', $punch)->first(['selfie_path']);
        abort_unless($row, 404);
        return $evidence->imageResponse($row->selfie_path);
    }
}
