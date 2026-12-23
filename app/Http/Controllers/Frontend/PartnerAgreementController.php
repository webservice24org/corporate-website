<?php

declare(strict_types=1);

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\{Company, MasterProfileActivity, PartnerAgreement, PartnerAgreementTemplate};
use App\Services\ERP\MasterProfileActivityLogger;
use App\Services\Storefront\{AgreementPdfRenderer, PartnerAgreements};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class PartnerAgreementController extends Controller
{
    public function __construct(private readonly PartnerAgreements $service) {}

    private function admin(Request $r): void { abort_unless($r->user()?->hasRole('super-admin'),403); }
    private function buyer(Request $r): void { abort_unless($r->user()?->hasAnyRole(['depot','dealer']),403); }

    private function erp(string $screen,array $data=[])
    {
        return Inertia::render('ERP/CRM/PartnerAgreements/Index',['screen'=>$screen]+$data)
            ->toResponse(request())->header('Cache-Control','private, no-store, max-age=0')->header('X-Content-Type-Options','nosniff');
    }

    private function page(string $view,array $data)
    {
        return response()->view('partner-agreements.'.$view,$data)
            ->header('Cache-Control','private, no-store, max-age=0')->header('X-Content-Type-Options','nosniff');
    }

    private function selection(Request $r): array
    {
        $filter=$r->validate(['company_id'=>'nullable|integer|min:1','type'=>'nullable|in:depot,dealer','q'=>'nullable|string|max:120']);
        $companies=Company::active()->orderBy('name')->get(['id','name','timezone']);
        $company=isset($filter['company_id'])?$companies->firstWhere('id',(int)$filter['company_id']):$companies->first();
        abort_if(isset($filter['company_id'])&&!$company,404);
        return ['companies'=>$companies,'company'=>$company,'type'=>$filter['type']??'depot','q'=>$filter['q']??''];
    }

    private function dates(Request $r): array
    {
        $dates=$r->validate(['effective_from'=>'required|date_format:Y-m-d','effective_until'=>'nullable|date_format:Y-m-d|after_or_equal:effective_from']);
        return ['effective_from'=>$dates['effective_from'],'effective_until'=>$dates['effective_until']??null];
    }

    private function summary(PartnerAgreement $a): array
    {
        return ['id'=>$a->id,'number'=>$a->number,'company_name'=>$a->company_name,'recipient_name'=>$a->recipient_name,
            'partner_type'=>$a->partner_type,'status'=>$a->status,'title'=>$a->content['title'],
            'effective_from'=>$a->effective_from->toDateString(),'effective_until'=>$a->effective_until?->toDateString(),
            'revision'=>$a->revision,'published_at'=>$a->published_at?->copy()->timezone($a->company?->timezone?:config('app.timezone'))->format('d M Y, h:i a')];
    }

    private function draft(int $id,int $revision): PartnerAgreement
    {
        $a=PartnerAgreement::lockForUpdate()->findOrFail($id);
        abort_unless($a->status==='draft'&&$a->revision===$revision,409,'Draft changed or already published. Reload.');
        return $a;
    }

    public function index(Request $r)
    {
        $this->admin($r);
        $filters=$r->validate(['q'=>'nullable|string|max:120','type'=>'nullable|in:depot,dealer','status'=>'nullable|in:draft,published,inactive,deleted']);
        $rows=PartnerAgreement::query()->with('company')
            ->when($filters['status']??null,fn($q,$v)=>$q->where('status',$v),fn($q)=>$q->where('status','!=','deleted'))
            ->when($filters['type']??null,fn($q,$v)=>$q->where('partner_type',$v))
            ->when($filters['q']??null,fn($q,$v)=>$q->where(fn($s)=>$s->where('number','like','%'.$v.'%')->orWhere('recipient_name','like','%'.$v.'%')->orWhere('company_name','like','%'.$v.'%')))
            ->latest('id')->paginate(20)->withQueryString()->through(fn($a)=>$this->summary($a));
        return $this->erp('index',compact('rows','filters'));
    }

    public function create(Request $r)
    {
        $this->admin($r);
        $selection=$this->selection($r);$company=$selection['company'];$type=$selection['type'];
        $partners=collect();$more=false;$hasTemplate=false;
        if($company){
            $field=$type==='depot'?'name':'business_name';$code=$type.'_code';
            $partners=$this->service->partners->eligible($company,$type)
                ->when($selection['q'],fn($q,$v)=>$q->where(fn($s)=>$s->where($field,'like','%'.$v.'%')->orWhere($code,'like','%'.$v.'%')))
                ->with('manager.roles')->orderBy($field)->limit(151)->get();
            $more=$partners->count()>150;
            $partners=$partners->take(150)->map(fn($p)=>['id'=>$p->id,'name'=>$this->service->partners->name($p),'code'=>$p->{$code},
                'portal_ready'=>$this->service->partners->portalReady($p,$type)])->values();
            $hasTemplate=(bool)$this->service->template($company->id,$type);
        }
        $today=now($company?->timezone?:config('app.timezone'));
        return $this->erp('create',$selection+compact('partners','more','hasTemplate')+['defaultFrom'=>$today->toDateString(),'defaultUntil'=>$today->copy()->addYear()->toDateString()]);
    }

    public function store(Request $r)
    {
        $this->admin($r);
        $data=$r->validate(['company_id'=>'required|integer|min:1','type'=>'required|in:depot,dealer','partner_id'=>'required|integer|min:1'])+$this->dates($r);
        $a=DB::transaction(function()use($r,$data){
            $company=Company::active()->lockForUpdate()->findOrFail($data['company_id']);
            $p=$this->service->partners->recipient($company,$data['type'],(int)$data['partner_id'],true);
            $template=$this->service->template($company->id,$data['type']);
            $a=PartnerAgreement::create([
                'company_id'=>$company->id,'partner_type'=>$data['type'],'depot_id'=>$data['type']==='depot'?$p->id:null,'dealer_id'=>$data['type']==='dealer'?$p->id:null,
                'company_name'=>$company->name,'recipient_name'=>$this->service->partners->name($p),'parties'=>$this->service->parties($company,$p),
                'effective_from'=>$data['effective_from'],'effective_until'=>$data['effective_until'],
                'content'=>$template?->content??$this->service->defaults($data['type']),'status'=>'draft','revision'=>1,'created_by'=>$r->user()->id,
            ]);
            $a->update(['number'=>'AGR-'.substr($this->service->partners->today($company),0,4).'-'.str_pad((string)$a->id,6,'0',STR_PAD_LEFT)]);
            return $a;
        },3);
        return redirect()->route('erp.partner-agreements.edit',$a->id)->with('success','Draft created. Customize the agreement and print settings before publishing.');
    }

    public function template(Request $r)
    {
        $this->admin($r);
        $s=$this->selection($r);$company=$s['company'];$type=$s['type'];
        $t=$company?$this->service->template($company->id,$type):null;
        $context=$this->templateContext($company,$type);
        return $this->erp('editor',$s+['agreement'=>null,'template'=>$t ? ['revision'=>$t->revision] : null,'content'=>$this->service->editorContent($t?->content??$this->service->defaults($type)),'context'=>$context]);
    }

    private function templateContext(?Company $company,string $type): array
    {
        $today=now($company?->timezone?:config('app.timezone'));
        return ['company'=>$company?->name??'Your company','partner'=>'Example approved business','company_address'=>'Company address','partner_address'=>'Partner address','proprietor'=>'Partner representative','type'=>ucfirst($type),
            'effective_from'=>$today->format('d M Y'),'effective_until'=>$today->copy()->addYear()->format('d M Y'),'agreement_no'=>'PREVIEW','status'=>'draft'];
    }

    public function templatePrint(Request $r)
    {
        $this->admin($r);
        $s=$this->selection($r);
        abort_unless($s['company'],404);
        $t=$this->service->template($s['company']->id,$s['type']);
        abort_unless($t,404);
        $context=$this->templateContext($s['company'],$s['type']);
        return $this->page('print',['context'=>$context,'content'=>$this->service->expand($t->content,$context),
            'back'=>route('erp.partner-agreements.template',['company_id'=>$s['company']->id,'type'=>$s['type']]),'autoPreview'=>$r->boolean('preview')]);
    }

    public function saveTemplate(Request $r)
    {
        $this->admin($r);
        $data=$r->validate(['company_id'=>'required|integer|min:1','type'=>'required|in:depot,dealer','revision'=>'required|integer|min:0']);
        $content=$this->service->content($r);
        DB::transaction(function()use($r,$data,$content){
            $company=Company::active()->lockForUpdate()->findOrFail($data['company_id']);
            $t=$this->service->template($company->id,$data['type']);
            abort_unless((int)$data['revision']===($t?->revision??0),409,'Template changed. Reload.');
            PartnerAgreementTemplate::updateOrCreate(['company_id'=>$company->id,'partner_type'=>$data['type']],['content'=>$content,'revision'=>($t?->revision??0)+1,'updated_by'=>$r->user()->id]);
        },3);
        return redirect()->route('erp.partner-agreements.template',['company_id'=>$data['company_id'],'type'=>$data['type']])->with('success','Reusable agreement template saved.');
    }

    public function edit(Request $r,int $id)
    {
        $this->admin($r);
        $a=PartnerAgreement::with('company')->findOrFail($id);
        abort_unless($a->status==='draft',409,'Only drafts can be edited.');
        return $this->erp('editor',['agreement'=>$this->summary($a),'template'=>null,'company'=>$a->company,'type'=>$a->partner_type,'content'=>$this->service->editorContent($a->content),'context'=>$this->service->context($a)]);
    }

    public function update(Request $r,int $id)
    {
        $this->admin($r);
        $revision=(int)$r->validate(['revision'=>'required|integer|min:1'])['revision'];
        $dates=$this->dates($r);$content=$this->service->content($r);
        DB::transaction(function()use($id,$revision,$dates,$content){
            $a=$this->draft($id,$revision);
            $a->update($dates+['content'=>$content,'revision'=>$a->revision+1]);
        },3);
        return redirect()->route('erp.partner-agreements.edit',$id)->with('success','Draft saved. Preview the stamp-paper print before publishing.');
    }

    public function show(Request $r,int $id)
    {
        $this->admin($r);
        $a=PartnerAgreement::with('company')->findOrFail($id);
        $context=$this->service->context($a);
        $history=MasterProfileActivity::query()->where('subject_type',$a->getMorphClass())->where('subject_id',$a->id)
            ->whereIn('action',['agreement.published','agreement.deactivated','agreement.activated','agreement.deleted'])
            ->with('actor:id,name')->latest('id')->limit(30)->get()->map(fn($e)=>['id'=>$e->id,'actor'=>$e->actor?->name??'Removed user','from'=>$e->changes['status']['old']??null,'to'=>$e->changes['status']['new']??null,'reason'=>$e->meta['reason']??null,'at'=>$e->created_at?->copy()->timezone($a->company?->timezone?:config('app.timezone'))->format('d M Y, h:i a')]);
        $partner=$a->company ? $this->service->partners->eligible($a->company,$a->partner_type)->with('manager.roles')->find($a->partnerId()):null;
        return $this->erp('show',['agreement'=>$this->summary($a),'context'=>$context,'content'=>$this->service->expand($a->content,$context),'history'=>$history,'portalReady'=>$partner!==null&&$a->company->status==='active'&&$this->service->partners->portalReady($partner,$a->partner_type)]);
    }

    public function lifecycle(Request $r,int $id)
    {
        $this->admin($r);
        $data=$r->validate(['action'=>'required|in:publish,deactivate,activate,delete','revision'=>'required|integer|min:1','reason'=>'required|string|max:1000','reviewed'=>'required|accepted']);
        DB::transaction(function()use($r,$id,$data){
            $a=PartnerAgreement::lockForUpdate()->findOrFail($id);
            abort_unless($a->revision===(int)$data['revision'],409,'Agreement changed. Reload.');
            $old=$a->status;
            $next=match($data['action']){
                'publish'=>$old==='draft'?'published':null,
                'activate'=>$old==='inactive'?'published':null,
                'deactivate'=>$old==='published'?'inactive':null,
                'delete'=>in_array($old,['draft','published','inactive'],true)?'deleted':null,
            };
            abort_unless($next!==null,409,'Action not permitted for this status.');
            if($next==='published'){
                $company=Company::active()->lockForUpdate()->findOrFail($a->company_id);
                $p=$this->service->partners->recipient($company,$a->partner_type,$a->partnerId(),true);
                if($company->name!==$a->company_name||$this->service->partners->name($p)!==$a->recipient_name) throw ValidationException::withMessages(['action'=>'The recipient or company name changed; create a new draft.']);
                $this->service->ready($a);
            }
            $changes=['status'=>$next,'revision'=>$a->revision+1];
            if($data['action']==='publish') $changes+=['published_at'=>now(),'published_by'=>$r->user()->id];
            $a->update($changes);
            app(MasterProfileActivityLogger::class)->record(subject:$a,actorId:$r->user()->id,
                action:match($data['action']){'publish'=>'agreement.published','activate'=>'agreement.activated','deactivate'=>'agreement.deactivated','delete'=>'agreement.deleted'},
                source:'admin',description:'Partner agreement visibility changed.',changes:['status'=>['old'=>$old,'new'=>$next]],
                meta:['reason'=>$data['reason'],'number'=>$a->number,'company_id'=>$a->company_id],request:$r);
        },3);
        return $data['action']==='delete'?redirect()->route('erp.partner-agreements.index')->with('success','Agreement deleted from normal and partner views; audit retained.'):
            back()->with('success',$data['action']==='deactivate'?'Agreement hidden from partner accounts.':'Agreement published for the eligible linked partner. No signing or acceptance is recorded.');
    }

    private function printable(PartnerAgreement $a,string $back,bool $autoPreview=false,?string $downloadUrl=null)
    {
        $context=$this->service->context($a);
        return $this->page('print',['agreement'=>$a,'context'=>$context,'content'=>$this->service->expand($a->content,$context),'back'=>$back,'autoPreview'=>$autoPreview,'downloadUrl'=>$downloadUrl]);
    }
    public function adminPrint(Request $r,int $id)
    {
        $this->admin($r);
        $a=PartnerAgreement::findOrFail($id);
        abort_if($a->status==='deleted',404);
        return $this->printable($a,route('erp.partner-agreements.show',$id),$r->boolean('preview'),route('erp.partner-agreements.download',$id));
    }
    public function mine(Request $r)
    {
        $this->buyer($r);
        $rows=$this->service->buyerQuery($r->user())->latest('id')->paginate(20);
        return $this->page('mine',compact('rows'));
    }
    public function buyerPrint(Request $r,int $id)
    {
        $this->buyer($r);
        $a=$this->service->buyerQuery($r->user())->findOrFail($id);
        return $this->printable($a,route('buyer.partner-agreements.index'),false,route('buyer.partner-agreements.download',$id));
    }

    public function adminDownload(Request $r,int $id,AgreementPdfRenderer $renderer)
    {
        $this->admin($r);
        $a=PartnerAgreement::query()->where('status','!=','deleted')->findOrFail($id);
        return $this->download($r,$a,$renderer,true);
    }

    public function buyerDownload(Request $r,int $id,AgreementPdfRenderer $renderer)
    {
        $this->buyer($r);
        $a=$this->service->buyerQuery($r->user())->findOrFail($id);
        return $this->download($r,$a,$renderer,false);
    }

    private function download(Request $r,PartnerAgreement $a,AgreementPdfRenderer $renderer,bool $admin)
    {
        // Use precisely the saved print document, not browser-submitted HTML or a remote URL.
        $context=$this->service->context($a);
        $html=view('partner-agreements.print',[
            'agreement'=>$a,'context'=>$context,'content'=>$this->service->expand($a->content,$context),
            'back'=>'','autoPreview'=>false,'pdfMode'=>true,
        ])->render();

        try {
            $pdf=$renderer->render($html,storage_path('app/private/partner-agreement-pdf'),config('partner-agreement-pdf.browser'));
        } catch (\Throwable $e) {
            Log::warning('Agreement PDF generation failed',['agreement_id'=>$a->id,'error_type'=>get_class($e->getPrevious()??$e)]);
            abort(503,$admin?'PDF generation unavailable. Check the configured browser and run verify.cmd.':'The agreement PDF is temporarily unavailable. Please contact your administrator.');
        }

        // A render may take seconds. Recheck status, ownership/role and revision
        // after generation, so a revoked agreement cannot be sent from a stale snapshot.
        $user=$r->user()->fresh();
        abort_unless($user,403);
        if ($admin) {
            abort_unless($user->hasRole('super-admin'),403);
            $current=PartnerAgreement::query()->where('status','!=','deleted')->findOrFail($a->id);
        } else {
            abort_unless($user->hasAnyRole(['depot','dealer']),403);
            $current=$this->service->buyerQuery($user)->findOrFail($a->id);
        }
        abort_unless($current->revision===$a->revision && $current->status===$a->status,409,'Agreement changed. Please reload and download again.');

        $number=substr(preg_replace('/[^A-Za-z0-9_-]+/','-',(string)$a->number)??'',0,100);
        $name=($number?:'AGR-'.$a->id).($a->status==='published'?'':'-'.$a->status).'.pdf';
        return response($pdf,200,[
            'Content-Type'=>'application/pdf',
            'Content-Disposition'=>'attachment; filename="'.$name.'"',
            'Cache-Control'=>'private, no-store, max-age=0',
            'Pragma'=>'no-cache',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }

}
