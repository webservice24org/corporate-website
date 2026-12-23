<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\AttendanceSetting;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SelfAttendanceMonthlyReport
{
    public const TABLE = 'self_attendance_monthly_reports';
    public const MAX_ROWS = 20000;
    public const MAX_BYTES = 8 * 1024 * 1024;

    public static function authorize(User $actor): void
    {
        abort_unless($actor->hasRole('super-admin'), 403);
    }

    public static function fail(string $message): never
    {
        throw ValidationException::withMessages(['report' => $message]);
    }

    public static function note(string $note): string
    {
        $note = trim($note);
        if (!preg_match('/[^\s\p{Z}\p{C}]/u', $note) || mb_strlen($note) > 1000) self::fail('A meaningful note of at most 1,000 characters is required.');
        return $note;
    }

    public function timezone(Company $company): string
    {
        $tz = AttendanceSetting::query()->where('company_id', $company->id)->where('is_active', true)->value('timezone') ?: ($company->timezone ?: 'Asia/Dhaka');
        if (!in_array($tz, timezone_identifiers_list(), true) && $tz !== 'UTC') self::fail('Invalid attendance timezone.');
        return $tz;
    }

    public function bounds(string $month, string $tz): array
    {
        if (!preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month)) self::fail('Choose a valid work month.');
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, $tz)->startOfMonth();
        return [$start->toDateString(), $start->endOfMonth()->toDateString(), $start->addMonth()->lte(CarbonImmutable::now($tz))];
    }

    private function limited($query, bool $lock)
    {
        if ($lock) $query->lockForUpdate();
        $rows = $query->limit(self::MAX_ROWS + 1)->get();
        if ($rows->count() > self::MAX_ROWS) self::fail('This company/month exceeds the report row limit. Contact the administrator for a ranged export.');
        return $rows;
    }

    /** Called inside a company-locked transaction for finalization and cleanup.
     * Photo paths and cleanup states are deliberately omitted from the immutable
     * payload: only file presence changes on cleanup, not the historical evidence. */
    public function snapshot(Company $company, string $month, bool $lock = false): array
    {
        $tz = $this->timezone($company);
        [$start, $end, $past] = $this->bounds($month, $tz);
        $official = $this->limited(DB::table('attendance_records as a')->join('employees as e','e.id','=','a.employee_id')
            ->leftJoin('attendance_shifts as s','s.id','=','a.shift_id')
            ->where('a.company_id',$company->id)->whereBetween('a.attendance_date',[$start,$end])
            ->orderBy('a.id')->select([
                'a.id','a.employee_id','e.employee_number','e.first_name','e.last_name','a.attendance_date','a.shift_id','s.name as shift_name',
                'a.scheduled_start_at','a.scheduled_end_at','a.check_in_at','a.check_out_at','a.worked_minutes','a.break_minutes',
                'a.late_minutes','a.early_leave_minutes','a.overtime_minutes','a.punch_count','a.attendance_status','a.source','a.is_manual',
                'a.updated_at','a.notes',
            ]), $lock)->map(fn ($row) => (array) $row)->all();
        $officialById = collect($official)->keyBy('id');
        $punches = $this->limited(DB::table(SelfAttendanceReview::PUNCHES.' as p')->join('employees as e','e.id','=','p.employee_id')
            ->where('p.company_id',$company->id)->whereBetween('p.attendance_date',[$start,$end])->orderBy('p.id')
            ->select(['p.id','p.employee_id','e.employee_number','e.first_name','e.last_name','p.attendance_date','p.shift_id','p.direction',
                'p.punched_at','p.timezone','p.status','p.latitude','p.longitude','p.accuracy_m','p.selfie_bytes','p.selfie_sha256','p.evidence_received_at']), $lock);
        $byId = $punches->keyBy('id');
        $reviews = $this->limited(DB::table(SelfAttendanceReview::TABLE.' as r')->join(SelfAttendanceReview::PUNCHES.' as p','p.id','=','r.checkout_punch_id')
            ->where('p.company_id',$company->id)->whereBetween('p.attendance_date',[$start,$end])
            ->orderBy('r.id')->select('r.*'), $lock);
        $tasks = $this->limited(DB::table(SelfAttendanceWorkList::TABLE.' as w')->join(SelfAttendanceReview::PUNCHES.' as p','p.id','=','w.punch_id')
            ->where('p.company_id',$company->id)->whereBetween('p.attendance_date',[$start,$end])
            ->orderBy('w.punch_id')->orderBy('w.position')->select('w.punch_id','w.position','w.description','w.status'), $lock)->groupBy('punch_id');
        // Keep a final review with late device evidence out of the cleanup queue until the conflict is resolved.
        if ($lock) {
            $approved = $reviews->filter(fn ($r) => $r->decision === 'approved' && $r->window_start_utc && $r->window_end_utc);
            if ($approved->isNotEmpty()) {
                // Lock existing raw rows in the covered time range, including rows not yet mapped to an employee.
                // The company FK/lock also serializes ordinary device inserts in MariaDB/InnoDB.
                DB::table('attendance_raw_punches')->where('company_id',$company->id)
                    ->whereBetween('punched_at',[$approved->min('window_start_utc'),$approved->max('window_end_utc')])
                    ->lockForUpdate()->get(['id']);
            }
        }
        $conflictQuery = DB::table(SelfAttendanceReview::TABLE.' as r')->join(SelfAttendanceReview::PUNCHES.' as p','p.id','=','r.checkout_punch_id')
            ->join('attendance_raw_punches as raw',function ($j) {
                $j->on('raw.company_id','=','p.company_id')->on('raw.employee_id','=','p.employee_id')
                    ->on('raw.punched_at','>=','r.window_start_utc')->on('raw.punched_at','<=','r.window_end_utc');
            })->where('p.company_id',$company->id)->whereBetween('p.attendance_date',[$start,$end])
            ->where('r.decision','approved')->where('raw.source','!=','self_attendance')
            ->orderBy('raw.id')->select('r.id as review_id','raw.id as raw_id');
        $conflicts = $this->limited($conflictQuery, $lock)->groupBy('review_id')->map(fn ($rows) => $rows->count());
        $rawLinks = $this->limited(DB::table('attendance_record_punches as link')
            ->join('attendance_records as a','a.id','=','link.attendance_record_id')
            ->join('attendance_raw_punches as raw','raw.id','=','link.raw_punch_id')
            ->where('a.company_id',$company->id)->whereBetween('a.attendance_date',[$start,$end])->where('a.source','self_attendance')
            ->orderBy('link.id')->select(['a.id as record_id','raw.company_id','raw.employee_id','raw.source','raw.source_record_id','raw.punched_at','raw.punch_state']), $lock)->groupBy('record_id');
        $reviewMap = [];
        foreach ($reviews as $review) {
            $out = $byId->get($review->checkout_punch_id);
            $in = $review->checkin_punch_id ? $byId->get($review->checkin_punch_id) : null;
            $record = $review->attendance_record_id ? $officialById->get($review->attendance_record_id) : null;
            $pair = $out && $out->direction === 'check_out' && $in && $in->direction === 'check_in'
                && (int) $in->employee_id === (int) $out->employee_id && $in->attendance_date === $out->attendance_date
                && (int) $in->shift_id === (int) $out->shift_id && $in->punched_at < $out->punched_at;
            $matchingRecord = $record && $out && (int) $record['employee_id'] === (int) $out->employee_id && $record['attendance_date'] === $out->attendance_date;
            $links = $record ? $rawLinks->get($record['id'],collect()) : collect();
            $linksValid = $pair && $matchingRecord && $links->count() === 2;
            if ($linksValid) foreach ([$in,$out] as $punch) {
                if (!$links->contains(fn ($link) => $link->source === 'self_attendance' && (string)$link->source_record_id === (string)$punch->id
                    && (int)$link->company_id === (int)$company->id && (int)$link->employee_id === (int)$punch->employee_id
                    && $link->punched_at === $punch->punched_at && $link->punch_state === $punch->direction)) $linksValid = false;
            }
            $eligible = match ($review->decision) {
                'approved' => $linksValid && $matchingRecord && $record['source'] === 'self_attendance'
                    && $record['check_in_at'] === $in->punched_at && $record['check_out_at'] === $out->punched_at
                    && (int) $record['punch_count'] === 2 && (int) ($conflicts[$review->id] ?? 0) === 0,
                'existing_retained' => $matchingRecord && $record['source'] !== 'self_attendance' && ($pair || !$review->checkin_punch_id),
                'rejected' => $out && !$review->attendance_record_id && ($pair || !$review->checkin_punch_id),
                default => false,
            };
            $reviewData = [
                'id'=>(int)$review->id,'decision'=>$review->decision,'note'=>$review->note,'reviewed_by'=>$review->reviewed_by,
                'reviewed_at'=>$review->reviewed_at,'attendance_record_id'=>$review->attendance_record_id,
                'checkin_punch_id'=>$review->checkin_punch_id,'checkout_punch_id'=>$review->checkout_punch_id,
                'late_device_count'=>(int)($conflicts[$review->id] ?? 0),'cleanup_review_valid'=>(bool)$eligible,
            ];
            if ($out) $reviewMap[$out->id] = $reviewData;
            if ($pair) $reviewMap[$in->id] = $reviewData;
        }
        $punchRows = $punches->map(function ($row) use ($reviewMap,$tasks) {
            return [...(array)$row,'review'=>$reviewMap[$row->id] ?? null,
                'work_items'=>$tasks->get($row->id, collect())->map(fn ($item) => ['position'=>(int)$item->position,'description'=>$item->description,'status'=>$item->status])->values()->all()];
        })->all();
        $data = ['version'=>1,'company_id'=>(int)$company->id,'company_name'=>$company->name,'month'=>$month,'timezone'=>$tz,
            'official'=>$official,'punches'=>$punchRows];
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::MAX_BYTES) self::fail('Report exceeds the 8 MiB snapshot safety limit. Contact the administrator for a larger ranged export.');
        return ['data'=>$data,'json'=>$json,'hash'=>hash('sha256',$json),'past'=>$past,'start'=>$start,'end'=>$end];
    }

    public function latest(int $companyId, string $start): ?object
    {
        return DB::table(self::TABLE)->where('company_id',$companyId)->where('month_start',$start)->orderByDesc('revision')
            ->first(['id','company_id','month_start','revision','snapshot_sha256','finalized_by','finalized_at','note']);
    }

    public function archived(User $actor, int $id): object
    {
        self::authorize($actor);
        $row = DB::table(self::TABLE)->where('id',$id)->first();
        abort_unless($row,404);
        if (!hash_equals($row->snapshot_sha256, hash('sha256',$row->snapshot))) self::fail('Archived report integrity check failed. No cleanup is allowed.');
        return $row;
    }

    public function finalize(User $actor, int $companyId, string $month, string $token, string $note): int
    {
        self::authorize($actor);
        $note = self::note($note);
        return DB::transaction(function () use ($actor,$companyId,$month,$token,$note) {
            $company = Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $snapshot = $this->snapshot($company,$month,true);
            if (!$snapshot['past']) self::fail('Only completed past work months can be finalized.');
            if (!hash_equals($snapshot['hash'],$token)) self::fail('Source records changed. Refresh the preview before finalizing.');
            $latest = $this->latest($companyId,$snapshot['start']);
            if ($latest && hash_equals($latest->snapshot_sha256,$snapshot['hash'])) {
                $this->archived($actor,(int)$latest->id);
                return (int)$latest->id;
            }
            return (int)DB::table(self::TABLE)->insertGetId([
                'company_id'=>$companyId,'month_start'=>$snapshot['start'],'revision'=>($latest?->revision ?? 0)+1,
                'finalized_by'=>$actor->id,'finalized_at'=>CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                'note'=>$note,'snapshot'=>$snapshot['json'],'snapshot_sha256'=>$snapshot['hash'],
            ]);
        });
    }

    public function summaries(array $data): array
    {
        $employees = [];
        $init = static function ($row) {
            return ['employee_id'=>(int)$row['employee_id'],'number'=>$row['employee_number'],'name'=>trim($row['first_name'].' '.$row['last_name']),
                'official_days'=>0,'present'=>0,'half_day'=>0,'incomplete'=>0,'absent'=>0,'leave'=>0,'off_day'=>0,'off_day_work'=>0,'other'=>0,
                'worked_minutes'=>0,'late_minutes'=>0,'early_leave_minutes'=>0,'overtime_minutes'=>0,'checkouts'=>0,'approved_checkouts'=>0,
                'pending_review'=>0,'completed_tasks'=>0,'pending_tasks'=>0];
        };
        foreach ($data['official'] as $row) {
            $id = $row['employee_id'];
            $employees[$id] ??= $init($row);
            $employees[$id]['official_days']++;
            $status = in_array($row['attendance_status'], ['present','half_day','incomplete','absent','leave','off_day','off_day_work'], true) ? $row['attendance_status'] : 'other';
            $employees[$id][$status]++;
            foreach (['worked_minutes','late_minutes','early_leave_minutes','overtime_minutes'] as $k) $employees[$id][$k] += (int)$row[$k];
        }
        foreach ($data['punches'] as $row) {
            $id = $row['employee_id'];
            $employees[$id] ??= $init($row);
            if ($row['direction'] !== 'check_out') continue;
            $employees[$id]['checkouts']++;
            if ($row['review'] === null) $employees[$id]['pending_review']++;
            if (($row['review']['decision'] ?? null) === 'approved') $employees[$id]['approved_checkouts']++;
            foreach ($row['work_items'] as $task) {
                if ($task['status'] === 'completed') $employees[$id]['completed_tasks']++;
                elseif ($task['status'] === 'pending') $employees[$id]['pending_tasks']++;
            }
        }
        uasort($employees,fn ($a,$b) => strnatcasecmp($a['number'],$b['number']) ?: ($a['employee_id'] <=> $b['employee_id']));
        return array_values($employees);
    }

    /** Escape spreadsheet formulas in untrusted employee names, notes and tasks. */
    public static function csvCell(mixed $value): string
    {
        $value = (string)($value ?? '');
        return preg_match('/\A(?:[\x00-\x20\p{Z}\p{C}]*[=+\-@]|[\t\r\n])/u',$value) ? "'".$value : $value;
    }

    public function csv(array $data, string $kind): string
    {
        $rows = [];
        if ($kind === 'summary') {
            $header = ['Employee ID','Employee number','Name','Official days','Present','Half day','Incomplete','Absent','Leave','Off day','Off day work','Other','Worked min','Late min','Early leave min','Overtime min','Checkouts','Approved checkouts','Pending checkout reviews','Completed tasks','Pending tasks'];
            $rows = array_map('array_values',$this->summaries($data));
        } elseif ($kind === 'official') {
            $header = ['Record ID','Employee ID','Employee number','First name','Last name','Work date','Shift ID','Shift','Scheduled start UTC','Scheduled end UTC','Check-in UTC','Check-out UTC','Worked min','Break min','Late min','Early leave min','Overtime min','Punch count','Attendance status','Source','Manual','Updated at','Notes'];
            $rows = array_map('array_values',$data['official']);
        } elseif ($kind === 'work') {
            $header = ['Checkout ID','Employee number','Name','Work date','Checkout UTC','Timezone','Review decision','Task position','Work description','Task status'];
            foreach ($data['punches'] as $p) if ($p['direction'] === 'check_out') {
                foreach ($p['work_items'] ?: [['position'=>'','description'=>'','status'=>'']] as $task) {
                    $rows[] = [$p['id'],$p['employee_number'],trim($p['first_name'].' '.$p['last_name']),$p['attendance_date'],$p['punched_at'],$p['timezone'],$p['review']['decision'] ?? 'pending', $task['position'],$task['description'],$task['status']];
                }
            }
        } elseif ($kind === 'evidence') {
            $header = ['Punch ID','Employee number','Name','Work date','Direction','Punched UTC','Timezone','GPS latitude','GPS longitude','Accuracy m','Original selfie bytes','Original selfie SHA-256','Evidence received UTC','Review ID','Review decision','Reviewer user ID','Reviewed UTC','Review note','Official record ID','Late device logs','Review permits cleanup'];
            foreach ($data['punches'] as $p) {
                $r = $p['review'];
                $rows[] = [$p['id'],$p['employee_number'],trim($p['first_name'].' '.$p['last_name']),$p['attendance_date'],$p['direction'],$p['punched_at'],$p['timezone'],$p['latitude'],$p['longitude'],$p['accuracy_m'],$p['selfie_bytes'],$p['selfie_sha256'],$p['evidence_received_at'],$r['id'] ?? null,$r['decision'] ?? 'pending',$r['reviewed_by'] ?? null,$r['reviewed_at'] ?? null,$r['note'] ?? null,$r['attendance_record_id'] ?? null,$r['late_device_count'] ?? 0,($r['cleanup_review_valid'] ?? false) ? 'yes' : 'no'];
            }
        } else {
            abort(404);
        }
        $stream = fopen('php://temp','w+');
        fwrite($stream,"\xEF\xBB\xBF");
        fputcsv($stream,array_map([self::class,'csvCell'],['Company',$data['company_name'],'Work month',$data['month'],'Report timezone',$data['timezone']]),',','"','');
        fputcsv($stream,$header,',','"','');
        foreach ($rows as $row) fputcsv($stream,array_map([self::class,'csvCell'],$row),',','"','');
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }
}
