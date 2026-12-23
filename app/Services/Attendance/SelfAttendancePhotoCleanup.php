<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class SelfAttendancePhotoCleanup
{
    public const TABLE = 'self_attendance_photo_cleanup';
    public const BATCH = 50;

    public function __construct(private readonly SelfAttendanceMonthlyReport $reports) {}

    public static function statusMap(array $ids): array
    {
        if (!$ids) return [];
        return DB::table(self::TABLE)->whereIn('id',function ($q) use ($ids) {
            $q->from(self::TABLE)->whereIn('punch_id',$ids)->selectRaw('max(id)')->groupBy('punch_id');
        })->get(['id','punch_id','status','report_id','expected_path','expected_sha256','expected_bytes'])
            ->keyBy('punch_id')->all();
    }

    public static function label(?object $attempt, ?string $path): string
    {
        if ($attempt?->status === 'deleted' && !$path) return 'deleted';
        if ($attempt?->status === 'missing') return 'missing';
        if ($attempt?->status === 'queued') return 'queued';
        if ($attempt?->status === 'failed') return 'failed';
        return $path ? 'available' : 'none';
    }

    private function candidates(array $snapshot, bool $lock = false): array
    {
        $data = $snapshot['data'];
        $q = DB::table(SelfAttendanceReview::PUNCHES)->where('company_id',$data['company_id'])
            ->whereBetween('attendance_date',[$snapshot['start'],$snapshot['end']])->orderBy('id');
        if ($lock) $q->lockForUpdate();
        $rows = $q->get(['id','selfie_path','selfie_bytes','selfie_sha256'])->keyBy('id');
        $attempts = self::statusMap($rows->keys()->all());
        $ready = $retry = [];
        $stats = ['stored'=>0,'stored_bytes'=>0,'ready'=>0,'ready_bytes'=>0,'held'=>0,'held_bytes'=>0,
            'failed_or_missing'=>0,'deleted'=>0,'deleted_bytes'=>0,'queued'=>0];
        foreach ($data['punches'] as $p) {
            $r = $rows->get($p['id']);
            if (!$r) continue;
            $attempt = $attempts[$r->id] ?? null;
            if (!$r->selfie_path) {
                if ($attempt?->status === 'deleted') {
                    $stats['deleted']++;
                    $stats['deleted_bytes'] += (int)$r->selfie_bytes;
                }
                continue;
            }
            $stats['stored']++;
            $stats['stored_bytes'] += (int)$r->selfie_bytes;
            if (!($p['review']['cleanup_review_valid'] ?? false) || !preg_match('/\Aself-attendance\/[a-f0-9]{48}\.jpg\z/',$r->selfie_path)
                || !is_string($r->selfie_sha256) || !preg_match('/\A[a-f0-9]{64}\z/',$r->selfie_sha256)
                || (int)$r->selfie_bytes < 1 || (int)$r->selfie_bytes > 524288 || !$p['evidence_received_at']) {
                $stats['held']++;
                $stats['held_bytes'] += (int)$r->selfie_bytes;
                continue;
            }
            if ($attempt?->status === 'deleted') {
                // A previously removed photo is not authorized to reappear silently.
                $stats['held']++;
                $stats['held_bytes'] += (int)$r->selfie_bytes;
                continue;
            }
            if (in_array($attempt?->status,['failed','missing'],true)) {
                $stats['failed_or_missing']++;
                $retry[] = [$r,$attempt];
                continue;
            }
            if ($attempt?->status === 'queued') $stats['queued']++;
            $stats['ready']++;
            $stats['ready_bytes'] += (int)$r->selfie_bytes;
            $ready[] = [$r,$attempt];
        }
        return compact('ready','retry','stats');
    }

    public function preview(array $snapshot): array
    {
        return $this->candidates($snapshot)['stats'];
    }

    /** Validate current snapshot and immutable report before any destructive effect. */
    private function current(User $actor, object $report): array
    {
        $company = Company::query()->whereKey($report->company_id)->lockForUpdate()->firstOrFail();
        $month = substr($report->month_start,0,7);
        $snap = $this->reports->snapshot($company,$month,true);
        $latest = $this->reports->latest((int)$company->id,$snap['start']);
        if (!$snap['past'] || !$latest || (int)$latest->id !== (int)$report->id
            || !hash_equals($report->snapshot_sha256,$snap['hash'])) {
            SelfAttendanceMonthlyReport::fail('The saved report is not the current finalized past-month revision. Refresh and finalize a new revision before cleanup.');
        }
        // Repeat integrity check while holding the company lock.
        $this->reports->archived($actor,(int)$report->id);
        return $snap;
    }

    private function utc(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    }

    public function cleanup(User $actor, int $reportId, string $confirmation, string $note, bool $backedUp, bool $retryFailed = false): array
    {
        SelfAttendanceMonthlyReport::authorize($actor);
        $report = $this->reports->archived($actor,$reportId);
        $month = substr($report->month_start,0,7);
        $note = SelfAttendanceMonthlyReport::note($note);
        if (!$backedUp || $confirmation !== 'DELETE SELFIES '.$month) SelfAttendanceMonthlyReport::fail('Download/back up the finalized report and type the exact confirmation.');
        // Phase one commits durable intents BEFORE attempting filesystem deletion.
        $attemptIds = DB::transaction(function () use ($actor,$report,$note,$retryFailed) {
            $snap = $this->current($actor,$report);
            $c = $this->candidates($snap,true);
            // Unattempted/queued photos first. Explicit retry only for failed/missing.
            $selected = array_slice($retryFailed ? array_merge($c['ready'],$c['retry']) : $c['ready'],0,self::BATCH);
            $ids = [];
            foreach ($selected as [$p,$prior]) {
                if ($prior?->status === 'queued' && (int)$prior->report_id === (int)$report->id
                    && $prior->expected_path === $p->selfie_path && $prior->expected_sha256 === $p->selfie_sha256
                    && (int)$prior->expected_bytes === (int)$p->selfie_bytes) {
                    $ids[] = (int)$prior->id;
                    continue;
                }
                if ($prior?->status === 'queued') DB::table(self::TABLE)->where('id',$prior->id)->where('status','queued')
                    ->update(['status'=>'superseded','finished_at'=>$this->utc(),'finished_by'=>$actor->id,'result'=>'Replaced by a new finalized snapshot or path review.']);
                $ids[] = (int)DB::table(self::TABLE)->insertGetId([
                    'report_id'=>$report->id,'punch_id'=>$p->id,'requested_by'=>$actor->id,'expected_path'=>$p->selfie_path,
                    'expected_sha256'=>$p->selfie_sha256,'expected_bytes'=>$p->selfie_bytes,'status'=>'queued',
                    'note'=>$note,'requested_at'=>$this->utc(),
                ]);
            }
            return $ids;
        });
        // Phase two revalidates all report data, then removes only exact, intact files.
        // If the PHP process crashes or a DB commit fails after physical deletion,
        // durable queued intents remain; a retry reports missing (not a false success).
        return DB::transaction(function () use ($actor,$report,$attemptIds) {
            $snap = $this->current($actor,$report);
            $allowed = collect($snap['data']['punches'])->filter(fn ($p) => $p['review']['cleanup_review_valid'] ?? false)->keyBy('id');
            $result = ['deleted'=>0,'deleted_bytes'=>0,'failed'=>0,'missing'=>0];
            foreach ($attemptIds as $id) {
                $attempt = DB::table(self::TABLE)->where('id',$id)->where('report_id',$report->id)->lockForUpdate()->first();
                if (!$attempt || $attempt->status !== 'queued') continue;
                $p = DB::table(SelfAttendanceReview::PUNCHES)->where('id',$attempt->punch_id)->where('company_id',$report->company_id)
                    ->whereBetween('attendance_date',[$snap['start'],$snap['end']])->lockForUpdate()->first();
                $status = 'failed';
                $message = 'The candidate no longer matches the finalized reviewed evidence.';
                if ($p && $allowed->has($p->id) && $p->selfie_path === $attempt->expected_path
                    && $p->selfie_sha256 === $attempt->expected_sha256 && (int)$p->selfie_bytes === (int)$attempt->expected_bytes) {
                    [$status,$message] = $this->removeExactFile($p);
                }
                if ($status === 'deleted') {
                    $changed = DB::table(SelfAttendanceReview::PUNCHES)->where('id',$p->id)->where('selfie_path',$attempt->expected_path)
                        ->update(['selfie_path'=>null]);
                    if ($changed !== 1) throw new \RuntimeException('Photo removed but pointer update failed. Retain the queued audit intent and request recovery.');
                    $result['deleted_bytes'] += (int)$p->selfie_bytes;
                }
                DB::table(self::TABLE)->where('id',$id)->update(['status'=>$status,'result'=>$message,'finished_by'=>$actor->id,'finished_at'=>$this->utc()]);
                $result[$status]++;
            }
            return $result;
        });
    }

    private function removeExactFile(object $p): array
    {
        $path = $p->selfie_path;
        if (!is_string($path) || !preg_match('/\Aself-attendance\/[a-f0-9]{48}\.jpg\z/',$path)) return ['failed','Unsafe or invalid evidence path.'];
        if (DB::table(SelfAttendanceReview::PUNCHES)->where('selfie_path',$path)->count() !== 1) return ['failed','Shared evidence file; no deletion performed.'];
        try {
            $disk = Storage::disk('local');
            $root = realpath($disk->path(''));
            $folder = $disk->path('self-attendance');
            $file = $disk->path($path);
            if (is_link($folder) || is_link($file)) return ['failed','Symbolic link refused.'];
            if (!$root || !is_dir($folder) || !is_file($file)) return ['missing','Original file not found; absence is not recorded as a successful deletion.'];
            $realFolder = realpath($folder);
            $realFile = realpath($file);
            if ($realFolder !== $root.DIRECTORY_SEPARATOR.'self-attendance' || !$realFile || dirname($realFile) !== $realFolder
                || basename($realFile) !== basename($path)) return ['failed','File resolves outside the private attendance folder.'];
            if (filesize($realFile) !== (int)$p->selfie_bytes || !hash_equals($p->selfie_sha256,(string)hash_file('sha256',$realFile))) {
                return ['failed','Original file hash or size differs; no deletion performed.'];
            }
            if (!$disk->delete($path)) return ['failed','Storage deletion returned an error.'];
            clearstatcache(true,$file);
            if (file_exists($file) || is_link($file)) return ['failed','File still exists after deletion attempt.'];
            return ['deleted','Original selfie deleted; evidence metadata and all attendance records retained.'];
        } catch (\Throwable $error) {
            report($error);
            return ['failed','Storage operation failed. Inspect private storage before retrying.'];
        }
    }

    public function recent(int $companyId, string $start, string $end): array
    {
        return DB::table(self::TABLE.' as c')->join(SelfAttendanceReview::PUNCHES.' as p','p.id','=','c.punch_id')
            ->join('employees as e','e.id','=','p.employee_id')->where('p.company_id',$companyId)->whereBetween('p.attendance_date',[$start,$end])
            ->orderByDesc('c.id')->limit(30)->get(['c.id','c.report_id','c.punch_id','c.status','c.note','c.result','c.requested_at','c.finished_at','c.requested_by','c.finished_by',
                'p.attendance_date','p.direction','e.employee_number','c.expected_bytes'])->map(fn ($r)=>(array)$r)->all();
    }
}
