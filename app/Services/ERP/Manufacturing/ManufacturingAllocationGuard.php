<?php
declare(strict_types=1);
namespace App\Services\ERP\Manufacturing;

use App\Models\Company;
use App\Services\ERP\Accounting\AccountingMappingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** All callers hold the company lock. Cancelled / fully reversed reclassifications release their original debit. */
final class ManufacturingAllocationGuard
{
    public static function active(int $company)
    {
        return DB::table('manufacturing_cost_allocations as a')
            ->join('journal_entries as j',function($q){$q->on('j.id','=','a.journal_id')->on('j.company_id','=','a.company_id');})
            ->where('a.company_id',$company)->where('j.status','!=','cancelled')
            ->whereNotExists(function($q){$q->selectRaw('1')->from('journal_entries as r')->whereColumn('r.reverses_journal_id','a.journal_id')->whereColumn('r.company_id','a.company_id')->where('r.status','posted');});
    }
    public static function blockEdit(int $company,int $journal): void
    {
        if (Schema::hasTable('manufacturing_cost_allocations') && DB::table('manufacturing_cost_allocations')->where('company_id',$company)->where('journal_id',$journal)->exists()) self::fail('This costing journal is locked to its source evidence. Cancel the draft and create a replacement instead.');
    }
    public static function blockSourceReversal(int $company,int $journal): void
    {
        if (Schema::hasTable('manufacturing_cost_allocations') && self::active($company)->where('a.source_journal_id',$journal)->exists()) self::fail('Cancel or reverse the linked manufacturing cost allocation before reversing this source journal.');
    }
    public static function reversal(int $company,int $journal,?string $date=null): void
    {
        if (!Schema::hasTable('manufacturing_cost_allocations')) return;
        self::blockSourceReversal($company,$journal);
        $a=DB::table('manufacturing_cost_allocations')->where('company_id',$company)->where('journal_id',$journal)->first();
        if (!$a) return;
        // Conservative safety: no WIP correction after any finished receipt on/after the allocated accounting date.
        if (DB::table('production_receipts')->where('company_id',$company)->where('status','posted')->where('document_date','>=',$a->accounting_date)->exists()) self::fail('Finished production may have consumed this WIP. Request a controlled inventory/accounting correction; do not reverse the allocation directly.');
        $totals=DB::table('journal_entry_lines as l')->join('journal_entries as j',function($q){$q->on('j.id','=','l.journal_entry_id')->on('j.company_id','=','l.company_id');})->where('l.company_id',$company)->where('l.account_id',$a->wip_account_id)->where('j.status','posted')->when($date!==null,fn($q)=>$q->whereDate('j.accounting_date','<=',$date))->selectRaw('COALESCE(SUM(l.debit),0) AS d, COALESCE(SUM(l.credit),0) AS c')->first();
        if (bccomp(bcsub((string)$totals->d,(string)$totals->c,2),(string)$a->amount,2)<0) self::fail('Available WIP is insufficient to reverse this allocation.');
    }
    public static function beforePost(Company $company,$journal): void
    {
        if (!Schema::hasTable('manufacturing_cost_allocations')) return;
        if ($journal->getAttribute('entry_kind')==='reversal') {
            self::reversal((int)$company->getKey(),(int)$journal->getAttribute('reverses_journal_id'),$journal->getAttribute('accounting_date')->format('Y-m-d'));
            return;
        }
        $a=DB::table('manufacturing_cost_allocations')->where('company_id',$company->getKey())->where('journal_id',$journal->getKey())->first();
        if (!$a) return;
        $m=app(AccountingMappingService::class)->resolveForSource($company,$a->accounting_date,['production_wip']);
        if ($m['accounts']['production_wip']!==(int)$a->wip_account_id) self::fail('WIP posting profile changed. Cancel this allocation and recreate it.');
    }
    private static function fail(string $message): never { throw ValidationException::withMessages(['journal'=>$message]); }
}
