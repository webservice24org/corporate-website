<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\HRM;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Attendance\SelfAttendanceMonthlyReport;
use App\Services\Attendance\SelfAttendancePhotoCleanup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class SelfAttendanceMonthlyController extends Controller
{
    private function filters(Request $request, bool $required = false): array
    {
        SelfAttendanceMonthlyReport::authorize($request->user());
        return $request->validate(['company_id'=>[$required ? 'required' : 'nullable','integer','exists:companies,id'],
            'month'=>[$required ? 'required' : 'nullable','date_format:Y-m','regex:/\A\d{4}-(0[1-9]|1[0-2])\z/']]);
    }

    public function index(Request $request, SelfAttendanceMonthlyReport $reports, SelfAttendancePhotoCleanup $cleanup)
    {
        $filters = $this->filters($request);
        $companies = Company::query()->orderBy('name')->get(['id','name']);
        $companyId = $filters['company_id'] ?? $companies->first()?->id;
        $company = $companyId ? Company::query()->findOrFail($companyId) : null;
        $month = $filters['month'] ?? now($company ? $reports->timezone($company) : 'Asia/Dhaka')->format('Y-m');
        $preview = null;
        if ($company) {
            // Read-only preview. Finalize/cleanup repeat under locks and compare the digest.
            $snap = $reports->snapshot($company,$month);
            $summary = $reports->summaries($snap['data']);
            $latest = $reports->latest((int)$company->id,$snap['start']);
            $history = DB::table(SelfAttendanceMonthlyReport::TABLE)->where('company_id',$company->id)->where('month_start',$snap['start'])
                ->orderByDesc('revision')->limit(30)->get(['id','revision','finalized_at','finalized_by','note','snapshot_sha256']);
            $workDays = array_values(array_filter($snap['data']['punches'],fn ($p) => $p['direction'] === 'check_out'));
            $preview = [
                'company_name'=>$snap['data']['company_name'],'timezone'=>$snap['data']['timezone'],'hash'=>$snap['hash'],'past'=>$snap['past'],
                'employee_count'=>count($summary),'official_count'=>count($snap['data']['official']),'punch_count'=>count($snap['data']['punches']),
                'checkout_count'=>count($workDays),'summary'=>array_slice($summary,0,100),
                'totals'=>[
                    'present'=>array_sum(array_column($summary,'present')),'incomplete'=>array_sum(array_column($summary,'incomplete')),
                    'half_day'=>array_sum(array_column($summary,'half_day')),'absent'=>array_sum(array_column($summary,'absent')),
                    'worked_minutes'=>array_sum(array_column($summary,'worked_minutes')),
                    'completed_tasks'=>array_sum(array_column($summary,'completed_tasks')),'pending_tasks'=>array_sum(array_column($summary,'pending_tasks')),
                    'pending_review'=>array_sum(array_column($summary,'pending_review')),
                ],
                'work_days'=>array_map(fn ($p)=>['id'=>$p['id'],'number'=>$p['employee_number'],'name'=>trim($p['first_name'].' '.$p['last_name']),
                    'date'=>$p['attendance_date'],'time_utc'=>$p['punched_at'],'decision'=>$p['review']['decision'] ?? 'pending','work_items'=>$p['work_items']],array_slice(array_reverse($workDays),0,30)),
                'latest'=>$latest,'matches'=>$latest && hash_equals($latest->snapshot_sha256,$snap['hash']),
                'revisions'=>$history,'photos'=>$cleanup->preview($snap),'attempts'=>$cleanup->recent((int)$company->id,$snap['start'],$snap['end']),
            ];
        }
        $response = Inertia::render('ERP/HRM/Attendance/SelfMonthly/Index',[
            'companies'=>$companies,'filters'=>['company_id'=>$companyId,'month'=>$month],'preview'=>$preview,
            'batch_size'=>SelfAttendancePhotoCleanup::BATCH,
        ])->toResponse($request);
        $response->headers->set('Cache-Control','private, no-store, max-age=0');
        return $response;
    }

    public function finalize(Request $request, SelfAttendanceMonthlyReport $reports)
    {
        $filters = $this->filters($request,true);
        $input = $request->validate(['token'=>['required','string','size:64'],'note'=>['required','string','max:1000']]);
        $id = $reports->finalize($request->user(),(int)$filters['company_id'],$filters['month'],$input['token'],$input['note']);
        return to_route('erp.attendance.self-monthly.index',$filters)->with('success','Finalized monthly report #'.$id.' saved. Download its CSV exports before cleanup.');
    }

    public function cleanup(Request $request, int $report, SelfAttendancePhotoCleanup $cleanup, SelfAttendanceMonthlyReport $reports)
    {
        SelfAttendanceMonthlyReport::authorize($request->user());
        $input = $request->validate(['confirmation'=>['required','string','max:40'],'note'=>['required','string','max:1000'],
            'backed_up'=>['required','accepted'],'retry_failed'=>['sometimes','boolean']]);
        $archived = $reports->archived($request->user(),$report);
        $result = $cleanup->cleanup($request->user(),$report,$input['confirmation'],$input['note'],true,(bool)($input['retry_failed'] ?? false));
        return to_route('erp.attendance.self-monthly.index',['company_id'=>$archived->company_id,'month'=>substr($archived->month_start,0,7)])
            ->with('success',sprintf('Cleanup batch: %d photos deleted; %d failed; %d missing. Attendance, review and work records retained.',$result['deleted'],$result['failed'],$result['missing']));
    }

    public function live(Request $request, string $kind, SelfAttendanceMonthlyReport $reports)
    {
        $filters = $this->filters($request,true);
        $snap = $reports->snapshot(Company::query()->findOrFail((int)$filters['company_id']),$filters['month']);
        return $this->download($reports,$snap['data'],$kind,'preview');
    }

    public function export(Request $request, int $report, string $kind, SelfAttendanceMonthlyReport $reports)
    {
        $row = $reports->archived($request->user(),$report);
        return $this->download($reports,json_decode($row->snapshot,true,512,JSON_THROW_ON_ERROR),$kind,'r'.$row->revision);
    }

    private function download(SelfAttendanceMonthlyReport $reports, array $data, string $kind, string $version)
    {
        $filename = sprintf('attendance-%d-%s-%s-%s.csv',$data['company_id'],$data['month'],$version,$kind);
        $csv = $reports->csv($data,$kind);
        return response($csv,200,['Content-Type'=>'text/csv; charset=UTF-8','Content-Disposition'=>'attachment; filename="'.$filename.'"',
            'Cache-Control'=>'private, no-store, max-age=0','X-Content-Type-Options'=>'nosniff']);
    }
}
