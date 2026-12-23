<?php
namespace App\Http\Controllers\Frontend;
use App\Http\Controllers\Controller;
use App\Models\{Depot,Dealer,WebsiteOrder,SalesInvoice};
use App\Services\Storefront\BuyerAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Storage};
class BuyerPortalController extends Controller {
 private function buyer(Request $r): void {abort_unless($r->user()->hasAnyRole(['depot','dealer','general-customer']),403);}
 private function admin(Request $r): void {abort_unless($r->user()->hasRole('super-admin'),403);}
 private function partner(Request $r,string $type,int $id) { $this->buyer($r); $m=($type==='depot'?Depot::query():Dealer::query())->where('manager_user_id',$r->user()->id)->findOrFail($id); $options=app(BuyerAccount::class)->options($r->user(),$m->company_id); abort_unless(collect($options)->contains('key',$type.'-'.$id),403); return $m; }
 private function invoices(Request $r) {return SalesInvoice::query()->where('status','issued')->whereExists(function($q)use($r){$q->selectRaw('1')->from('sales_orders as s')->join('website_orders as w',function($j){$j->on('w.sales_quotation_id','=','s.sales_quotation_id')->on('w.company_id','=','s.company_id');})->whereColumn('s.id','sales_invoices.sales_order_id')->whereColumn('s.company_id','sales_invoices.company_id')->where('w.user_id',$r->user()->id);});}
 public function index(Request $r){$this->buyer($r);$partners=[];foreach(['depot'=>Depot::class,'dealer'=>Dealer::class] as $type=>$model){foreach($model::where('manager_user_id',$r->user()->id)->get() as $m){if(collect(app(BuyerAccount::class)->options($r->user(),$m->company_id))->contains('key',$type.'-'.$m->id))$partners[]=[$type,$m];}}return view('buyer.portal',['user'=>$r->user(),'partners'=>$partners,'orders'=>WebsiteOrder::where('user_id',$r->user()->id)->latest()->paginate(15),'invoices'=>$this->invoices($r)->latest()->paginate(15,['*'],'invoice_page'),'requests'=>DB::table('buyer_change_requests')->where('user_id',$r->user()->id)->latest()->paginate(15,['*'],'request_page')]);}
 public function profile(Request $r){$this->buyer($r);abort_unless($r->user()->hasRole('general-customer')&&!$r->user()->hasAnyRole(['depot','dealer']),403);$d=$r->validate(['name'=>'required|string|max:255','phone'=>'nullable|string|max:30','address'=>'nullable|string|max:500']);DB::transaction(function()use($r,$d){$r->user()->update(['name'=>$d['name']]);$r->user()->profile()->updateOrCreate([],['phone'=>$d['phone']??null,'address'=>$d['address']??null]);});return back()->with('success','Profile updated.');}
 public static function editableFields(string $type): array {
 return [($type==='depot'?'name':'business_name')=>'required|string|max:255','proprietor_name'=>'required|string|max:255','phone'=>'required|string|max:30','alternate_phone'=>'nullable|string|max:30','email'=>'required|email|max:255','address'=>'required|string|max:500','postal_code'=>'nullable|string|max:20','trade_license_number'=>'nullable|string|max:100','nid_number'=>'nullable|string|max:100','tin_number'=>'nullable|string|max:100','vat_number'=>'nullable|string|max:100'];
 }
 public function buyerDocument(Request $r,string $type,int $id,int $document) {
 $partner=$this->partner($r,$type,$id);
 $doc=$partner->documents()->findOrFail($document);
 abort_unless(in_array($doc->disk,['local','public'],true),404);
 $disk=Storage::disk($doc->disk); abort_unless($disk->exists($doc->file_path),404);
 return $disk->download($doc->file_path,$doc->original_name ?: basename($doc->file_path),['Cache-Control'=>'private, no-store']);
 }
 public const DOCUMENT_TYPES = [
    'bank_check' => 'Bank Cheque', 'trade_license' => 'Trade License',
    'nid' => 'NID / ID Card', 'tin' => 'TIN Certificate', 'vat' => 'VAT / BIN',
    'bank_statement' => 'Bank Statement', 'other' => 'Other',
 ];

 public function requestChange(Request $r, string $type, int $id) {
    $m = $this->partner($r, $type, $id);
    $d = $r->validate(array_map(fn($rule) => 'sometimes|'.$rule, self::editableFields($type)));
    $d = array_filter($d, fn($v,$k) => (string)$v !== (string)$m->$k, ARRAY_FILTER_USE_BOTH);
    if (!$d) return back()->withErrors(['profile'=>'No changes to submit.']);
    $this->saveRequest($r, $type, $id, ['before'=>$m->only(array_keys($d)), 'after'=>$d], null);
    return back()->with('success','Profile changes submitted for approval.');
 }

 public function requestDocument(Request $r, string $type, int $id) {
    $m = $this->partner($r,$type,$id);
    $data = $r->validate([
        'document_type'=>['required', \Illuminate\Validation\Rule::in(array_keys(self::DOCUMENT_TYPES))],
        'title'=>'nullable|string|max:255', 'notes'=>'nullable|string|max:5000',
        'file'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:5120',
    ]);
    $file = $r->file('file');
    $path = $file->store('buyer-private','local');
    abort_unless(is_string($path) && $path !== '',500,'Document storage failed.');
    $doc = [
        'disk'=>'local','file_path'=>$path,'original_name'=>$file->getClientOriginalName(),
        'mime_type'=>$file->getMimeType(),'file_size'=>$file->getSize(),
        'document_type'=>$data['document_type'],'title'=>$data['title']??null,'notes'=>$data['notes']??null,
        'base_version'=>(int)$m->documents()->where('document_type',$data['document_type'])->max('version'),
    ];
    try {
        $this->saveRequest($r,$type,$id,['before'=>[], 'after'=>[]],$doc);
    } catch (\Throwable $e) {
        Storage::disk('local')->delete($path);
        throw $e;
    }
    return back()->with('success','Document submitted. The approved document remains current until Super Admin approves this request.');
 }

 private function saveRequest(Request $r,string $type,int $id,array $changes,?array $doc): void {
    DB::table('buyer_change_requests')->insert([
        'user_id'=>$r->user()->id,'type'=>$type,'target_id'=>$id,
        'changes'=>json_encode($changes,JSON_THROW_ON_ERROR),
        'document'=>$doc ? json_encode($doc,JSON_THROW_ON_ERROR) : null,
        'created_at'=>now(),'updated_at'=>now(),
    ]);
 }

 public function approvals(Request $r) {
    $this->admin($r);
    $filter=$r->validate(['type'=>'required_with:target_id|in:depot,dealer','target_id'=>'required_with:type|integer|min:1']);
    $q=DB::table('buyer_change_requests');
    if(isset($filter['type'],$filter['target_id'])) $q->where('type',$filter['type'])->where('target_id',$filter['target_id']);
    $rows=$q->latest()->paginate(30)->withQueryString()->through(function($row){
        $row->profile_changes=json_decode($row->changes,true,512,JSON_THROW_ON_ERROR);
        $row->requested_document=$row->document ? json_decode($row->document,true,512,JSON_THROW_ON_ERROR) : null;
        return $row;
    });
    return view('buyer.approvals',['rows'=>$rows,'notices'=>DB::table('invoice_change_notices')->latest()->paginate(30,['*'],'notice_page')->withQueryString(),'filter'=>$filter]);
 }

 public function document(Request $r,int $id) {
    $this->admin($r);
    $row=DB::table('buyer_change_requests')->find($id);
    abort_unless($row && $row->document,404);
    $d=json_decode($row->document,true,512,JSON_THROW_ON_ERROR);
    return Storage::disk('local')->download($d['file_path'],$d['original_name'],['Cache-Control'=>'private, no-store']);
 }

 public function review(Request $r,int $id) {
    $this->admin($r);
    $data=$r->validate(['decision'=>'required|in:approved,rejected','note'=>'required|string|max:1000']);
    DB::transaction(function() use($r,$id,$data){
        $row=DB::table('buyer_change_requests')->lockForUpdate()->find($id);
        abort_unless($row && $row->status==='pending',409);
        if($data['decision']==='approved'){
            abort_unless(in_array($row->type,['depot','dealer'],true),409);
            $m=($row->type==='depot'?Depot::query():Dealer::query())->where('manager_user_id',$row->user_id)->lockForUpdate()->findOrFail($row->target_id);
            $owner=\App\Models\User::findOrFail($row->user_id);
            abort_unless(collect(app(BuyerAccount::class)->options($owner,$m->company_id))->contains('key',$row->type.'-'.$m->id),409,'Buyer access has changed.');
            $changes=json_decode($row->changes,true,512,JSON_THROW_ON_ERROR);
            $after=array_intersect_key($changes['after'],self::editableFields($row->type));
            abort_unless($m->only(array_keys($changes['before'])) == $changes['before'],409,'Profile changed since submission. Reject and request a fresh submission.');
            if($after) $m->update($after);
            if($row->document){
                $doc=json_decode($row->document,true,512,JSON_THROW_ON_ERROR);
                $type=$doc['document_type']??'other';
                abort_unless(isset(self::DOCUMENT_TYPES[$type]),409,'Unknown document type.');
                abort_unless(Storage::disk('local')->exists($doc['file_path']),409,'Uploaded file not found.');
                $versions=$m->documents()->where('document_type',$type);
                $latest=(int)(clone $versions)->max('version');
                if(isset($doc['base_version']) && $latest !== (int)$doc['base_version']){
                    throw \Illuminate\Validation\ValidationException::withMessages(['document'=>'A newer version already exists. Reject this request and ask the buyer to resubmit.']);
                }
                (clone $versions)->where('is_current',true)->update(['is_current'=>false]);
                $m->documents()->create([
                    'document_type'=>$type,'title'=>$doc['title']??null,'notes'=>$doc['notes']??null,
                    'disk'=>'local','file_path'=>$doc['file_path'],'original_name'=>$doc['original_name'],
                    'mime_type'=>$doc['mime_type'],'file_size'=>$doc['file_size'],
                    'version'=>$latest+1,'is_current'=>true,'uploaded_by'=>$row->user_id,
                    'verified_by'=>$r->user()->id,'verified_at'=>now(),
                ]);
            }
        }
        DB::table('buyer_change_requests')->where('id',$id)->update(['status'=>$data['decision'],'review_note'=>$data['note'],'reviewed_by'=>$r->user()->id,'updated_at'=>now()]);
    },3);
    return back()->with('success','Review saved.');
 }
 public function invoice(Request $r,int $id){$this->buyer($r);return view('buyer.invoice',['invoice'=>$this->invoices($r)->with('items')->findOrFail($id)]);}
}
