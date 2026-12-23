<?php

declare(strict_types=1);

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\{Company, MasterProfileActivity, PartnerCertificate, PartnerCertificateTemplate};
use App\Services\ERP\MasterProfileActivityLogger;
use App\Services\Storefront\PartnerCertificates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class PartnerCertificateController extends Controller
{
    public function __construct(private readonly PartnerCertificates $service) {}

    private function admin(Request $r): void
    {
        abort_unless($r->user()?->hasRole('super-admin'), 403);
    }

    private function buyer(Request $r): void
    {
        abort_unless($r->user()?->hasAnyRole(['depot', 'dealer']), 403);
    }

    private function page(string $view, array $data = [])
    {
        return response()->view('partner-certificates.'.$view, $data)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    /** All administrative management pages use the existing ERP Inertia shell.
     * The printable document and buyer portal remain independent Blade views.
     */
    private function erp(string $screen, array $data = [])
    {
        return Inertia::render('ERP/CRM/PartnerCertificates/Index', ['screen'=>$screen, 'sheetCss'=>asset('css/partner-certificates.css')] + $data)
            ->toResponse(request())->header('Cache-Control','private, no-store, max-age=0')
            ->header('X-Content-Type-Options','nosniff');
    }

    private function certificateSummary(PartnerCertificate $c): array
    {
        return ['id'=>$c->id,'number'=>$c->number,'recipient_name'=>$c->recipient_name,'company_name'=>$c->company_name,
            'partner_type'=>$c->partner_type,'status'=>$c->status,'display_status'=>$this->service->status($c),
            'valid_from'=>$c->valid_from->toDateString(),'valid_until'=>$c->valid_until->toDateString(),
            'revision'=>$c->revision,'revocation_reason'=>$c->revocation_reason];
    }

    private function editableDesign(array $design): array
    {
        // The client receives only editable text and authorized embedded images, not private file paths.
        return array_diff_key($design, array_flip(PartnerCertificates::ASSETS));
    }

    private function selection(Request $r): array
    {
        $filters = $r->validate(['company_id'=>'nullable|integer|min:1', 'type'=>'nullable|in:depot,dealer', 'q'=>'nullable|string|max:120']);
        $companies = Company::active()->orderBy('name')->get(['id','name','timezone']);
        $company = isset($filters['company_id']) ? $companies->firstWhere('id', (int)$filters['company_id']) : $companies->first();
        abort_if(isset($filters['company_id']) && !$company, 404);
        $type = $filters['type'] ?? 'depot';
        $q = $filters['q'] ?? '';
        return compact('companies','company','type','q');
    }

    private function dates(Request $r): array
    {
        return $r->validate(['valid_from'=>'required|date_format:Y-m-d','valid_until'=>'required|date_format:Y-m-d|after_or_equal:valid_from']);
    }

    public function index(Request $r)
    {
        $this->admin($r);
        $filters = $r->validate(['status'=>'nullable|in:draft,confirmed,inactive,revoked,deleted','q'=>'nullable|string|max:120','type'=>'nullable|in:depot,dealer']);
        $rows = PartnerCertificate::query()->with('company')
            ->when($filters['status'] ?? null, fn ($q, $v)=>$q->where('status',$v), fn ($q)=>$q->where('status','!=','deleted'))
            ->when($filters['type'] ?? null, fn ($q, $v)=>$q->where('partner_type',$v))
            ->when($filters['q'] ?? null, fn ($q, $v)=>$q->where(fn ($s)=>$s->where('recipient_name','like','%'.$v.'%')->orWhere('number','like','%'.$v.'%')->orWhere('company_name','like','%'.$v.'%')))
            ->latest('id')->paginate(20)->withQueryString()->through(fn ($c) => $this->certificateSummary($c));
        return $this->erp('index', compact('rows','filters'));
    }

    public function template(Request $r)
    {
        $this->admin($r);
        $selection = $this->selection($r);
        $company = $selection['company'];
        $type = $selection['type'];
        $template = $company ? $this->service->template($company->id,$type) : null;
        $design = $template?->design ?? $this->service->defaults($type);
        $today = $company ? now($company->timezone ?: config('app.timezone')) : now();
        $context = ['recipient'=>'Example approved business','company'=>$company?->name ?? 'Your company','type'=>$type,
            'from'=>$today->format('d M Y'),'until'=>$today->copy()->addYear()->format('d M Y'),'number'=>'PREVIEW','status'=>'draft','issued'=>null];
        return $this->erp('editor', $selection + ['template'=>$template ? ['revision'=>$template->revision] : null, 'design'=>$this->editableDesign($design), 'context'=>$context, 'certificate'=>null, 'images'=>$this->service->images($design)]);
    }

    public function saveTemplate(Request $r)
    {
        $this->admin($r);
        $data = $r->validate(['company_id'=>'required|integer|min:1','type'=>'required|in:depot,dealer','revision'=>'required|integer|min:0']);
        $newFiles = [];
        try {
            DB::transaction(function () use ($r, $data, &$newFiles) {
                $company = Company::active()->lockForUpdate()->findOrFail($data['company_id']);
                $template = $this->service->template($company->id,$data['type']);
                abort_unless((int)$data['revision'] === ($template?->revision ?? 0), 409, 'Template changed. Reload before saving.');
                $design = $this->service->design($r, $template?->design ?? $this->service->defaults($data['type']), $newFiles);
                PartnerCertificateTemplate::updateOrCreate(['company_id'=>$company->id,'partner_type'=>$data['type']], [
                    'design'=>$design, 'revision'=>($template?->revision ?? 0)+1, 'updated_by'=>$r->user()->id,
                ]);
            });
        } catch (\Throwable $e) {
            // Preserve immutable uploaded assets on an ambiguous database commit.
            if ($e instanceof ValidationException) Storage::disk('local')->delete($newFiles);
            throw $e;
        }
        return redirect()->route('erp.partner-certificates.template', ['company_id'=>$data['company_id'],'type'=>$data['type']])->with('success','Template saved. Existing certificates and drafts are unchanged.');
    }

    public function create(Request $r)
    {
        $this->admin($r);
        $selection = $this->selection($r);
        $company = $selection['company'];
        $type = $selection['type'];
        $partners = collect();
        $more = false;
        $template = null;
        if ($company) {
            $field = $type === 'depot' ? 'name' : 'business_name';
            $code = $type.'_code';
            $partners = $this->service->eligible($company,$type)
                ->when($selection['q'], fn ($q, $v)=>$q->where(fn($s)=>$s->where($field,'like','%'.$v.'%')->orWhere($code,'like','%'.$v.'%')))
                ->with('manager.roles')->orderBy($field)->limit(151)->get();
            $more = $partners->count() > 150;
            $partners = $partners->take(150)->map(fn ($p) => [
                'id'=>$p->id,'name'=>$this->service->name($p),'code'=>$p->{$type.'_code'},
                'portal_ready'=>$this->service->portalReady($p,$type),
            ])->values();
            $template = $this->service->template($company->id,$type);
        }
        $today = $company ? now($company->timezone ?: config('app.timezone')) : now();
        return $this->erp('create', $selection + compact('partners','more') + [
            'hasTemplate'=>(bool)$template,'defaultFrom'=>$today->toDateString(),'defaultUntil'=>$today->copy()->addYear()->toDateString(),
        ]);
    }

    public function store(Request $r)
    {
        $this->admin($r);
        $data = $r->validate(['company_id'=>'required|integer|min:1','type'=>'required|in:depot,dealer','partner_id'=>'required|integer|min:1']) + $this->dates($r);
        $certificate = DB::transaction(function () use ($r,$data) {
            $company = Company::active()->lockForUpdate()->findOrFail($data['company_id']);
            $partner = $this->service->recipient($company,$data['type'],(int)$data['partner_id'],true);
            $template = $this->service->template($company->id,$data['type']);
            $certificate = PartnerCertificate::create([
                'company_id'=>$company->id,'partner_type'=>$data['type'],
                'depot_id'=>$data['type']==='depot'?$partner->id:null,'dealer_id'=>$data['type']==='dealer'?$partner->id:null,
                'recipient_name'=>$this->service->name($partner),'company_name'=>$company->name,
                'valid_from'=>$data['valid_from'],'valid_until'=>$data['valid_until'],
                'status'=>'draft','design'=>$template?->design ?? $this->service->defaults($data['type']),
                'created_by'=>$r->user()->id,'revision'=>1,
            ]);
            $certificate->update(['number'=>'CERT-'.substr($this->service->today($company),0,4).'-'.str_pad((string)$certificate->id,6,'0',STR_PAD_LEFT)]);
            return $certificate;
        }, 3);
        return redirect()->route('erp.partner-certificates.show',$certificate)->with('success','Draft created. Preview and confirm when ready.');
    }

    public function show(Request $r, int $id)
    {
        $this->admin($r);
        $certificate = PartnerCertificate::with('company')->findOrFail($id);
        $rendered = $this->service->renderData($certificate->design,$this->service->context($certificate));
        $rendered['design'] = $this->editableDesign($rendered['design']);
        $history = MasterProfileActivity::query()->where('subject_type',$certificate->getMorphClass())
            ->where('subject_id',$certificate->id)->whereIn('action',['certificate.deactivated','certificate.activated','certificate.deleted'])
            ->with('actor:id,name')->latest('id')->limit(30)->get()->map(fn ($event) => [
                'id'=>$event->id,'action'=>$event->action,'actor'=>$event->actor?->name ?? 'Unknown / removed user',
                'reason'=>$event->meta['reason'] ?? null,'from'=>$event->changes['status']['old'] ?? null,
                'to'=>$event->changes['status']['new'] ?? null,
                'at'=>$event->created_at?->copy()->timezone($certificate->company?->timezone ?: config('app.timezone'))->format('d M Y, h:i a'),
            ]);
        return $this->erp('show', ['certificate'=>$this->certificateSummary($certificate),'portalReady'=>$this->service->certificatePortalReady($certificate),'history'=>$history] + $rendered);
    }

    public function edit(Request $r, int $id)
    {
        $this->admin($r);
        $certificate = PartnerCertificate::with('company')->findOrFail($id);
        abort_unless($certificate->status === 'draft',409,'Only drafts can be edited.');
        return $this->erp('editor', [
            'certificate'=>$this->certificateSummary($certificate),'template'=>null,'company'=>$certificate->company,'type'=>$certificate->partner_type,
            'design'=>$this->editableDesign($certificate->design),'context'=>$this->service->context($certificate),'images'=>$this->service->images($certificate->design),
        ]);
    }

    private function checkedDraft(int $id, int $revision): PartnerCertificate
    {
        $certificate = PartnerCertificate::query()->lockForUpdate()->findOrFail($id);
        abort_unless($certificate->status === 'draft' && $certificate->revision === $revision,409,'Draft has changed or has already been confirmed. Reload.');
        return $certificate;
    }

    public function update(Request $r, int $id)
    {
        $this->admin($r);
        $data = $r->validate(['revision'=>'required|integer|min:1']) + $this->dates($r);
        $newFiles = [];
        try {
            DB::transaction(function () use ($r,$id,$data,&$newFiles) {
                $certificate = $this->checkedDraft($id,(int)$data['revision']);
                $design = $this->service->design($r,$certificate->design,$newFiles);
                $certificate->update(['design'=>$design,'valid_from'=>$data['valid_from'],'valid_until'=>$data['valid_until'],'revision'=>$certificate->revision+1]);
            });
        } catch (\Throwable $e) {
            if ($e instanceof ValidationException) Storage::disk('local')->delete($newFiles);
            throw $e;
        }
        return redirect()->route('erp.partner-certificates.show',$id)->with('success','Draft updated. Confirm after checking the preview.');
    }

    public function confirm(Request $r, int $id)
    {
        $this->admin($r);
        $data = $r->validate(['revision'=>'required|integer|min:1','confirm'=>'accepted']);
        $ready = DB::transaction(function () use ($r,$id,$data) {
            $c = $this->checkedDraft($id,(int)$data['revision']);
            $company = Company::active()->lockForUpdate()->findOrFail($c->company_id);
            $partner = $this->service->recipient($company,$c->partner_type,$c->partnerId(),true);
            if ($this->service->name($partner) !== $c->recipient_name || $company->name !== $c->company_name) {
                throw ValidationException::withMessages(['partner_id'=>'The CRM business or company name changed. Create a new draft with the current identity.']);
            }
            if ($c->valid_until->toDateString() < $this->service->today($company)) {
                throw ValidationException::withMessages(['valid_until'=>'Validity has already ended. Edit the draft dates.']);
            }
            $this->service->ensureReady($c->design);
            $c->update(['status'=>'confirmed','confirmed_by'=>$r->user()->id,'confirmed_at'=>now(),'revision'=>$c->revision+1]);
            return $this->service->portalReady($partner,$c->partner_type);
        }, 3);
        return back()->with('success',$ready ? 'Certificate confirmed and available in the partner dashboard.' : 'Certificate confirmed. It will appear in the partner dashboard once the matching login is linked.');
    }

    public function revoke(Request $r, int $id)
    {
        $this->admin($r);
        $data = $r->validate(['reason'=>'required|string|max:1000','revision'=>'required|integer|min:1']);
        DB::transaction(function () use ($r,$id,$data) {
            $c = PartnerCertificate::lockForUpdate()->findOrFail($id);
            abort_unless(in_array($c->status,['confirmed','inactive'],true) && $c->revision===(int)$data['revision'],409,'Certificate has changed or is not issued.');
            $c->update(['status'=>'revoked','revoked_by'=>$r->user()->id,'revoked_at'=>now(),'revocation_reason'=>$data['reason'],'revision'=>$c->revision+1]);
        }, 3);
        return back()->with('success','Certificate revoked. It is no longer available in the partner dashboard.');
    }

    /** All lifecycle transitions use the same locked row and audit transaction.
     *  Only confirmed certificates are exposed by buyerQuery; inactive/deleted
     *  remain hidden even if this source update is rolled back to V2.
     */
    public function lifecycle(Request $r, int $id)
    {
        $this->admin($r);
        $data = $r->validate([
            'action'=>'required|in:activate,deactivate,delete',
            'revision'=>'required|integer|min:1','reason'=>'required|string|max:1000',
        ]);
        DB::transaction(function () use ($r,$id,$data) {
            $c = PartnerCertificate::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->revision === (int)$data['revision'],409,'Certificate changed. Reload before continuing.');
            $old = $c->status;
            $next = match ($data['action']) {
                'activate' => $old === 'inactive' ? 'confirmed' : null,
                'deactivate' => $old === 'confirmed' ? 'inactive' : null,
                'delete' => in_array($old,['draft','confirmed','inactive','revoked'],true) ? 'deleted' : null,
            };
            abort_unless($next !== null,409,'This action is not permitted for the current certificate status.');
            if ($data['action'] === 'activate') {
                $company = Company::active()->lockForUpdate()->findOrFail($c->company_id);
                $partner = $this->service->recipient($company,$c->partner_type,$c->partnerId(),true);
                if ($this->service->name($partner) !== $c->recipient_name || $company->name !== $c->company_name) {
                    throw ValidationException::withMessages(['action'=>'The company or recipient name has changed. Issue a new certificate instead.']);
                }
                if ($c->valid_until->toDateString() < $this->service->today($company)) {
                    throw ValidationException::withMessages(['action'=>'The certificate has expired. Issue a new certificate instead.']);
                }
                $this->service->ensureReady($c->design);
            }
            $c->update(['status'=>$next,'revision'=>$c->revision+1]);
            app(MasterProfileActivityLogger::class)->record(
                subject: $c, actorId: $r->user()->id,
                action: match ($data['action']) {
                    'activate'=>'certificate.activated', 'deactivate'=>'certificate.deactivated', 'delete'=>'certificate.deleted',
                },
                source: 'admin', description: 'Partner certificate status changed.',
                changes: ['status'=>['old'=>$old,'new'=>$next]],
                meta: ['reason'=>$data['reason'],'number'=>$c->number,'company_id'=>$c->company_id],
                request: $r
            );
        }, 3);
        return match ($data['action']) {
            'activate' => back()->with('success','Certificate activated. Eligible linked partners can access it again.'),
            'deactivate' => back()->with('success','Certificate is inactive and hidden from the partner dashboard.'),
            'delete' => redirect()->route('erp.partner-certificates.index')->with('success','Certificate deleted from the active list and partner dashboard. Audit record retained.'),
        };
    }

    public function adminPrint(Request $r, int $id)
    {
        $this->admin($r);
        $certificate = PartnerCertificate::with('company')->findOrFail($id);
        abort_if($certificate->status === 'deleted',404);
        return $this->page('print',['back'=>route('erp.partner-certificates.show',$id)] + $this->service->renderData($certificate->design,$this->service->context($certificate)));
    }

    public function mine(Request $r)
    {
        $this->buyer($r);
        $rows = $this->service->buyerQuery($r->user())->latest('id')->paginate(20);
        return $this->page('mine',compact('rows'));
    }

    public function buyerPrint(Request $r, int $id)
    {
        $this->buyer($r);
        $certificate = $this->service->buyerQuery($r->user())->findOrFail($id);
        return $this->page('print',['back'=>route('buyer.partner-certificates.index')] + $this->service->renderData($certificate->design,$this->service->context($certificate)));
    }
}
