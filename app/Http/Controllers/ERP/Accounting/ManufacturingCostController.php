<?php
declare(strict_types=1);

namespace App\Http\Controllers\ERP\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSalaryStructure;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalEntryLine;
use App\Models\Accounting\AccountingExpenseFinancePlan;
use App\Services\ERP\Accounting\AccountingBusinessDate;
use App\Services\ERP\Accounting\AccountingCompanyAccess;
use App\Services\ERP\Accounting\AccountingDecimal;
use App\Services\ERP\Accounting\AccountingJournalDraftService;
use App\Services\ERP\Accounting\AccountingJournalEvidence;
use App\Services\ERP\Accounting\AccountingMappingService;
use App\Services\ERP\Accounting\Expenses\AccountingExpenseFinanceEvidence;
use App\Services\ERP\Accounting\Expenses\AccountingExpenseWorkflow;
use App\Services\ERP\Accounting\Reports\AccountingLedgerReader;
use App\Services\ERP\Accounting\Reports\AccountingProfitLossContract;
use App\Services\ERP\Manufacturing\ManufacturingAllocationGuard as Guard;
use App\Services\ERP\Manufacturing\ManufacturingCostBuckets as Buckets;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class ManufacturingCostController extends Controller
{
    private function actor(Request $r) {
        $actor=$r->user();
        abort_unless($actor && $actor->hasRole('super-admin') && $actor->can('erp.manufacturing-costs.manage') && $actor->can('erp.profit-loss.view'),403);
        return $actor;
    }
    private function owner(Request $r,int $id,bool $write=false): Company {
        return app(AccountingCompanyAccess::class)->authorize($this->actor($r),$id,'erp.accounts.view',$write);
    }
    private function fail(string $message): never { throw ValidationException::withMessages(['costing'=>$message]); }
    private function accounts(int $id) {
        return DB::table('accounts as a')->join('account_groups as g',function($j){$j->on('g.id','=','a.account_group_id')->on('g.company_id','=','a.company_id');})
            ->where('a.company_id',$id)->where('a.is_postable',true)->whereIn('g.category',['expense','liability'])
            ->whereNull('a.control_role')->select('a.id','a.code','a.name','a.status','a.statement_role','a.normal_side','g.category');
    }
    private function sources(int $id,string $from,string $to) {
        return DB::table('journal_entry_lines as l')->join('journal_entries as j',function($q){$q->on('j.id','=','l.journal_entry_id')->on('j.company_id','=','l.company_id');})
            ->join('manufacturing_cost_accounts as c',function($q){$q->on('c.account_id','=','l.account_id')->on('c.company_id','=','l.company_id');})
            ->where('l.company_id',$id)->where('j.status','posted')->whereBetween('j.accounting_date',[$from,$to])->where('l.debit','>',0)
            ->where('c.bucket','like','factory_%')->where(function($q){$q->where('j.entry_kind','manual')->orWhere(function($q){$q->where('j.entry_kind','automatic')->where('l.source_line_type','expense_finance');});})
            ->whereNotExists(function($q){$q->selectRaw('1')->from('journal_entries as r')->whereColumn('r.company_id','j.company_id')->whereColumn('r.reverses_journal_id','j.id')->where('r.status','!=','cancelled');})
            ->whereNotExists(function($q){$q->selectRaw('1')->from('manufacturing_cost_allocations as a')->whereColumn('a.journal_id','j.id');})
            ->whereNotExists(function($q){$q->selectRaw('1')->from('manufacturing_cost_allocations as a')->join('journal_entries as aj','aj.id','=','a.journal_id')->whereColumn('a.source_line_id','l.id')->where('aj.status','!=','cancelled');})
            ->select('l.id','l.debit','l.account_id','l.source_line_id','l.source_line_type','j.number','j.accounting_date','j.description','j.entry_kind','c.bucket');
    }
    public function index(Request $r) {
        $actor=$this->actor($r);
        $d=$r->validate(['company_id'=>'nullable|integer|min:1','month'=>'nullable|date_format:Y-m']);
        $companies=Company::query()->orderBy('name')->get(['id','name']);
        $id=(int)($d['company_id']??0);
        $base=['companies'=>$companies,'company_id'=>$id,'month'=>$d['month']??'','labels'=>Buckets::LABELS,'data'=>null];
        if (!$id) return Inertia::render('ERP/Accounting/ManufacturingCosts/Index',$base);
        $owner=$this->owner($r,$id);
        $today=app(AccountingBusinessDate::class)->today($owner);
        $month=$d['month']??substr($today,0,7);
        $from=$month.'-01'; $end=CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        if ($from<'1900-01-01' || $from>$today) $this->fail('Choose a current or historical month.');
        $to=min($today,$end);
        $data=DB::transaction(function() use($actor,$id,$owner,$from,$to,$end,$today){
            // Keep the cost dimensions, native report and journal selections on one company-locked snapshot.
            Company::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $source=app(AccountingLedgerReader::class)->profitSource($actor,$id,['from'=>$from,'to'=>$to]);
            $profit=app(AccountingProfitLossContract::class)->project($source['accounts'],$source['period_opening_movements']);
            $wipIds=DB::table('accounting_account_mappings as m')->join('accounting_mapping_versions as v',function($q){$q->on('v.id','=','m.mapping_version_id')->on('v.company_id','=','m.company_id');})->where('m.company_id',$id)->where('m.role','production_wip')->whereIn('v.state',['published','retired'])->whereDate('v.effective_from','<=',$to)->distinct()->pluck('m.account_id')->map(fn($x)=>(int)$x)->all();
            $wip=['account_count'=>count($wipIds),'opening'=>'0.00','debit'=>'0.00','credit'=>'0.00','closing'=>'0.00'];
            foreach($source['accounts'] as $acc) {
                if(!in_array((int)$acc['id'],$wipIds,true))continue;
                $opening=$source['period_opening_movements'][$acc['id']]??['debit'=>'0','credit'=>'0'];
                $wip['opening']=bcadd($wip['opening'],bcadd(bcsub($acc['opening_debit'],$acc['opening_credit'],2),bcsub($opening['debit'],$opening['credit'],2),2),2);
                $wip['debit']=bcadd($wip['debit'],bcsub($acc['period_debit'],$opening['debit'],2),2);
                $wip['credit']=bcadd($wip['credit'],bcsub($acc['period_credit'],$opening['credit'],2),2);
                $wip['closing']=bcadd($wip['closing'],bcsub($acc['closing_debit'],$acc['closing_credit'],2),2);
            }
            $tags=DB::table('manufacturing_cost_accounts')->where('company_id',$id)->get()->keyBy('account_id');
            $allocs=DB::table('manufacturing_cost_allocations as a')->join('journal_entries as j','j.id','=','a.journal_id')
                ->join('journal_entry_lines as sl','sl.id','=','a.source_line_id')
                ->leftJoin('journal_entries as rev',function($q){$q->on('rev.reverses_journal_id','=','a.journal_id')->where('rev.status','posted');})
                ->where('a.company_id',$id)->where(function($q)use($from,$to){$q->whereBetween('a.accounting_date',[$from,$to])->orWhereBetween('rev.accounting_date',[$from,$to]);})
                ->select('a.*','j.number','j.status','sl.debit as source_debit','rev.accounting_date as reversed_date')->orderByDesc('a.id')->get();
            $totals=[];
            foreach(Buckets::LABELS as $k=>$label) $totals[$k]=['label'=>$label,'net'=>'0.00','capitalized'=>'0.00','incurred'=>'0.00','account_count'=>0,'closing'=>'0.00','debit'=>'0.00','credit'=>'0.00'];
            foreach($source['accounts'] as $acc){
                $tag=$tags->get($acc['id']); if(!$tag) continue;
                $k=$tag->bucket;
                $opening=$source['period_opening_movements'][$acc['id']]??['debit'=>'0','credit'=>'0'];
                $debit=bcsub($acc['period_debit'],$opening['debit'],2);$credit=bcsub($acc['period_credit'],$opening['credit'],2);
                $t=&$totals[$k]; $t['account_count']++; $t['debit']=bcadd($t['debit'],$debit,2); $t['credit']=bcadd($t['credit'],$credit,2);
                $t['net']=bcadd($t['net'],bcsub($debit,$credit,2),2);
                if($k==='loan_principal')$t['closing']=bcadd($t['closing'],bcsub($acc['closing_credit'],$acc['closing_debit'],2),2);
                unset($t);
            }
            foreach($allocs as $a){
                if($a->status!=='posted')continue;
                $v='0.00';
                if($a->accounting_date >= $from && $a->accounting_date <=$to)$v=bcadd($v,(string)$a->amount,2);
                if($a->reversed_date && $a->reversed_date >=$from && $a->reversed_date <=$to)$v=bcsub($v,(string)$a->amount,2);
                $totals[$a->bucket]['capitalized']=bcadd($totals[$a->bucket]['capitalized'],$v,2);
            }
            foreach($totals as &$t)$t['incurred']=bcadd($t['net'],$t['capitalized'],2); unset($t);
            $employees=Employee::query()->where('company_id',$id)->orderBy('employee_number')->get();
            $centres=DB::table('manufacturing_labour_employees')->where('company_id',$id)->pluck('cost_centre','employee_id');
            $structures=EmployeeSalaryStructure::query()->where('company_id',$id)->where('status','active')->whereDate('effective_from','<=',$end)->where(function($q)use($from){$q->whereNull('effective_to')->orWhereDate('effective_to','>=',$from);})->get()->groupBy('employee_id');
            $est=['production'=>'0.00','office'=>'0.00'];
            $staff=[];
            foreach($employees as $employee){
                $group=$centres[$employee->id]??'unassigned';$ss=$structures->get($employee->id,collect());$s=$ss->count()===1?$ss->first():null;
                $valid=$s && $s->effective_from->toDateString()<=$from && (!$s->effective_to || $s->effective_to->toDateString()>=$end) && $s->currency===$source['currency'] && $employee->joining_date && $employee->joining_date->toDateString()<=$from && (!$employee->termination_date||$employee->termination_date->toDateString()>=$end);
                $amount=$valid?(string)$s->total_earnings:null;
                if($amount!==null && isset($est[$group]))$est[$group]=bcadd($est[$group],$amount,2);
                $staff[]=['id'=>$employee->id,'number'=>$employee->employee_number,'name'=>$employee->full_name,'centre'=>$group,'estimate'=>$amount];
            }
            $receipt=DB::table('production_receipts')->where('company_id',$id)->where('status','posted')->whereBetween('document_date',[$from,$to])->selectRaw('COUNT(*) AS count, COALESCE(SUM(gl_amount),0) AS value')->first();
            $candidates=$this->sources($id,$from,$to)->orderByDesc('j.accounting_date')->orderByDesc('l.id')->limit(251)->get();
            $expenseCats=DB::table('accounting_expense_categories as e')->join('manufacturing_cost_accounts as a',function($q){$q->on('a.account_id','=','e.account_id')->on('a.company_id','=','e.company_id');})->where('e.company_id',$id)->where('e.status','active')->where('a.bucket','factory_daily_labour')->get(['e.id','e.code','e.name']);
            return ['currency'=>$source['currency'],'from'=>$from,'to'=>$to,'today'=>$today,'profit'=>$profit,'wip'=>$wip,'coverage_note'=>$source['coverage_note'],'totals'=>$totals,'accounts'=>$this->accounts($id)->orderBy('a.code')->get()->map(fn($a)=>[...(array)$a,'bucket'=>$tags->get($a->id)?->bucket]),'staff'=>$staff,'estimates'=>$est,'receipt'=>$receipt,'allocations'=>$allocs->take(250)->values(),'allocations_truncated'=>$allocs->count()>250,'sources'=>$candidates->take(250)->values(),'sources_truncated'=>$candidates->count()>250,'daily_categories'=>$expenseCats];
        });
        return Inertia::render('ERP/Accounting/ManufacturingCosts/Index',[...$base,'month'=>$month,'data'=>$data]);
    }
    public function classify(Request $r) {
        $this->actor($r);
        $d=$r->validate(['company_id'=>'required|integer','account_id'=>'required|integer','bucket'=>['required',Rule::in(array_keys(Buckets::LABELS))]]);
        DB::transaction(function()use($r,$d){
            $id=(int)$d['company_id'];$this->owner($r,$id,true);
            $a=$this->accounts($id)->where('a.id',$d['account_id'])->first();
            $loan=$d['bucket']==='loan_principal';
            if(!$a || $a->status!=='active' || ($loan?($a->category!=='liability'||$a->normal_side!=='credit'||!in_array($a->statement_role,['current_liability','non_current_liability'],true)):($a->category!=='expense'||$a->normal_side!=='debit'||!in_array($a->statement_role,['operating_expense','other_expense'],true))))$this->fail('Select a dedicated active expense account (or credit-normal liability for loan principal). Do not classify COGS or a control account.');
            $old=DB::table('manufacturing_cost_accounts')->where('company_id',$id)->where('account_id',$d['account_id'])->first();
            if($old){if($old->bucket!==$d['bucket'])$this->fail('A classification is immutable to preserve historical reports. Use a new dedicated account.');return;}
            DB::table('manufacturing_cost_accounts')->insert([...$d,'created_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);
        });
        return back()->with('success','Cost account classified.');
    }
    public function provision(Request $r) {
        $actor=$this->actor($r);
        $d=$r->validate(['company_id'=>'required|integer','confirm'=>'accepted']);
        DB::transaction(function()use($r,$d,$actor){
            $id=(int)$d['company_id'];$this->owner($r,$id,true);
            $group=\App\Models\Accounting\AccountGroup::query()->where('company_id',$id)->where('category','expense')->first();
            if(!$group)$this->fail('Initialize your accounting chart and expense account group first.');
            foreach(Buckets::LABELS as $bucket=>$label){
                if($bucket==='loan_principal')continue; // Actual term/current split must be selected by finance.
                $code='MC-'.strtoupper(str_replace('_','-',$bucket));
                $tag=DB::table('manufacturing_cost_accounts')->where('company_id',$id)->where('bucket',$bucket)->exists();
                if($tag)continue; // Never replace or duplicate a reviewed existing classification.
                if(DB::table('accounts')->where('company_id',$id)->where('code',$code)->exists()||DB::table('accounting_expense_categories')->where('company_id',$id)->where('code',$code)->exists())$this->fail("Code $code already exists. Classify the reviewed existing GL account or resolve the code conflict.");
                $account=app(\App\Services\ERP\Accounting\AccountingAccountService::class)->save($actor,['company_id'=>$id,'account_group_id'=>(int)$group->id,'code'=>$code,'name'=>$label,'normal_side'=>'debit','is_postable'=>true,'statement_role'=>$bucket==='loan_interest'?'other_expense':'operating_expense','cash_flow_role'=>'operating','reason'=>'Approved manufacturing cost account setup']);
                app(AccountingExpenseWorkflow::class)->saveCategory($actor,['company_id'=>$id,'account_id'=>(int)$account->id,'code'=>$code,'name'=>$label,'status'=>'active','reason'=>'Approved manufacturing cost category setup','key'=>(string)\Illuminate\Support\Str::uuid()]);
                DB::table('manufacturing_cost_accounts')->insert(['company_id'=>$id,'account_id'=>$account->id,'bucket'=>$bucket,'created_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
            }
        });
        return back()->with('success','Missing dedicated expense accounts and categories created. Existing classifications were preserved.');
    }
    public function employee(Request $r) {
        $this->actor($r);$d=$r->validate(['company_id'=>'required|integer','employee_id'=>'required|integer','cost_centre'=>'required|in:production,office,unassigned']);
        DB::transaction(function()use($r,$d){$id=(int)$d['company_id'];$this->owner($r,$id,true);Employee::query()->where('company_id',$id)->findOrFail($d['employee_id']);DB::table('manufacturing_labour_employees')->updateOrInsert(['company_id'=>$id,'employee_id'=>$d['employee_id']],['cost_centre'=>$d['cost_centre'],'updated_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);});
        return back()->with('success','Salary estimate cost centre updated.');
    }
    public function daily(Request $r) {
        $actor=$this->actor($r);$d=$r->validate(['company_id'=>'required|integer','category_id'=>'required|integer','worker'=>'required|string|max:160','work_date'=>'required|date_format:Y-m-d','days'=>'required|integer|min:1|max:31','rate'=>'required|regex:/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/','reference'=>'required|string|max:100','key'=>'required|string|max:64']);
        $expense=DB::transaction(function()use($r,$d,$actor){
            $id=(int)$d['company_id'];$o=$this->owner($r,$id,true);if($d['work_date']>app(AccountingBusinessDate::class)->today($o))$this->fail('Work date cannot be in the future.');
            $c=DB::table('accounting_expense_categories as e')->join('manufacturing_cost_accounts as a',function($q){$q->on('a.company_id','=','e.company_id')->on('a.account_id','=','e.account_id');})->where('e.company_id',$id)->where('e.id',$d['category_id'])->where('e.status','active')->where('a.bucket','factory_daily_labour')->exists();
            if(!$c)$this->fail('Select a daily labour expense category linked to its classified GL account.');
            $rate=app(AccountingDecimal::class)->money($d['rate']);$amount=app(AccountingDecimal::class)->money(bcmul($rate,(string)$d['days'],2));if(bccomp($amount,'0',2)<=0)$this->fail('Daily labour amount must be positive.');
            return app(AccountingExpenseWorkflow::class)->save($actor,['company_id'=>$id,'category_id'=>(int)$d['category_id'],'document_date'=>$d['work_date'],'accounting_date'=>$d['work_date'],'document_reference'=>$d['reference'],'payee_type'=>'other','payee_label'=>$d['worker'],'settlement_mode'=>'unpaid','net_amount'=>$amount,'tax_amount'=>'0.00','tax_treatment'=>'none','description'=>'Daily production labour: '.$d['days'].' day(s) × '.$rate.' per day; '.$d['worker'],'key'=>$d['key']]);
        });
        return redirect('/erp/accounting/expense-workspace/'.$expense->getKey())->with('success','Daily labour expense draft created. Submit and recognize once using the native workflow.');
    }
    public function allocate(Request $r) {
        $actor=$this->actor($r);
        $d=$r->validate(['company_id'=>'required|integer','source_line_id'=>'required|integer','employee_id'=>'nullable|integer','amount'=>'required|regex:/\A[0-9]{1,16}(?:\.[0-9]{1,2})?\z/','reason'=>'required|string|max:1800']);
        $journal=DB::transaction(function()use($r,$actor,$d){
            $id=(int)$d['company_id'];$o=$this->owner($r,$id,true);$today=app(AccountingBusinessDate::class)->today($o);
            $line=JournalEntryLine::query()->where('company_id',$id)->findOrFail($d['source_line_id']);
            $original=JournalEntry::query()->where('company_id',$id)->findOrFail($line->journal_entry_id);
            $date=$original->accounting_date->format('Y-m-d');
            $candidate=$this->sources($id,$date,$date)->where('l.id',$line->id)->first();
            if(!$candidate||$date>$today||!$original->posted_at||!$original->posted_by)$this->fail('This posted factory debit is unavailable, reversed or already claimed.');
            $expenseAccount=$this->accounts($id)->where('a.id',$line->account_id)->first();
            if(!$expenseAccount || $expenseAccount->category!=='expense' || $expenseAccount->normal_side!=='debit' || !in_array($expenseAccount->statement_role,['operating_expense','other_expense'],true)) $this->fail('The classified source account is no longer an ordinary expense account.');
            $employee=null;$bucket=$candidate->bucket;
            if($bucket==='factory_fixed_labour'){
                if(empty($d['employee_id']))$this->fail('Select the employee whose actual approved salary this debit represents.');
                $employee=Employee::query()->where('company_id',$id)->findOrFail($d['employee_id']);
                if(!DB::table('manufacturing_labour_employees')->where('company_id',$id)->where('employee_id',$employee->id)->where('cost_centre','production')->exists())$this->fail('Assign this employee to production labour first.');
            } elseif(!empty($d['employee_id']))$this->fail('Employee linking here is only for fixed production salary.');
            if($original->entry_kind==='manual'){
                app(AccountingJournalEvidence::class)->verify($original);
                if(JournalEntryLine::query()->where('company_id',$id)->where('journal_entry_id',$original->id)->where('account_id',$line->account_id)->where('credit','>',0)->exists()) $this->fail('A source debit cannot be allocated from a journal that also credits the same expense account.');
                $oldWip=DB::table('accounting_account_mappings')->where('company_id',$id)->where('role','production_wip')->pluck('account_id');
                if(JournalEntryLine::query()->where('company_id',$id)->where('journal_entry_id',$original->id)->whereIn('account_id',$oldWip)->exists()) $this->fail('This source already touches production WIP. Do not reallocate it.');
            }
            else{
                $plan=AccountingExpenseFinancePlan::query()->where('company_id',$id)->findOrFail($line->source_line_id);
                $proof=app(AccountingExpenseFinanceEvidence::class)->verify($id,(int)$plan->id);$s=$plan->snapshot;
                if($plan->kind!=='recognition'||(int)$proof['journal']->id!==(int)$original->id||(int)$s['expense_account']['id']!==(int)$line->account_id||AccountingExpenseFinancePlan::query()->where('company_id',$id)->where('active_reversal_id',$plan->id)->exists())$this->fail('Only unreversed expense recognition debits are eligible.');
                if($employee && ($s['payee_type']!=='employee'||(int)$s['payee_id']!==(int)$employee->id))$this->fail('The selected employee must match the original expense payee.');
            }
            $amount=app(AccountingDecimal::class)->money($d['amount']);if(bccomp($amount,'0',2)<=0||bccomp($amount,(string)$line->debit,2)>0)$this->fail('Allocation must be positive and no larger than the original debit. One active allocation per debit.');
            $m=app(AccountingMappingService::class)->resolveForSource($o,$date,['production_wip']);$wip=$m['accounts']['production_wip'];
            $common=['branch_id'=>$line->branch_id,'department_id'=>$line->department_id,'description'=>'Source '.$original->number.' / line '.$line->id];
            $draft=app(AccountingJournalDraftService::class)->save($actor,['company_id'=>$id,'accounting_date'=>$date,'document_date'=>$date,'currency_code'=>$original->currency_code,'description'=>'Manufacturing allocation / '.$original->number.' / '.$bucket,'reason'=>$d['reason'],'lines'=>[['account_id'=>$wip,'debit'=>$amount,'credit'=>'0.00',...$common],['account_id'=>(int)$line->account_id,'debit'=>'0.00','credit'=>$amount,...$common]]]);
            DB::table('manufacturing_cost_allocations')->insert(['company_id'=>$id,'source_line_id'=>$line->id,'source_journal_id'=>$original->id,'journal_id'=>$draft->id,'expense_account_id'=>$line->account_id,'wip_account_id'=>$wip,'employee_id'=>$employee?->id,'bucket'=>$bucket,'amount'=>$amount,'accounting_date'=>$date,'currency_code'=>$original->currency_code,'reason'=>$d['reason'],'created_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
            return $draft;
        });
        return redirect('/erp/accounting/journals/'.$journal->id)->with('success','WIP draft created. Independent approval and posting are required.');
    }
}
