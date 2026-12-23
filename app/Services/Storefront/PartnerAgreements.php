<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Models\{Company, Dealer, Depot, PartnerAgreement, PartnerAgreementTemplate, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PartnerAgreements
{
    public function __construct(public readonly PartnerCertificates $partners) {}

    public function defaults(string $type): array
    {
        return [
            'title'=>ucfirst($type).' Agreement',
            'body'=>"This agreement is between {company}, of {company_address}, and {partner}, of {partner_address}.\n\nEffective period: {effective_from} to {effective_until}.\n\n1. Appointment and territory\n[Enter the agreed appointment, products and territory.]\n\n2. Responsibilities\n[Enter the agreed responsibilities of both parties.]\n\n3. Commercial and payment terms\n[Enter the agreed pricing, payment and credit terms.]\n\n4. Duration, renewal and termination\n[Enter the agreed duration, renewal and termination terms.]\n\n5. Other agreed terms\n[Enter any additional reviewed terms.]",
            'company_signer'=>'','company_designation'=>'Authorized representative',
            'partner_signer'=>'{proprietor}','partner_designation'=>'Authorized representative',
            'witness1'=>'Witness 1','witness2'=>'Witness 2',
            'width_mm'=>216,'height_mm'=>356,'first_top_mm'=>70,'top_mm'=>20,
            'bottom_mm'=>20,'left_mm'=>22,'right_mm'=>22,'font_pt'=>12,
        ];
    }

    public function template(int $company, string $type): ?PartnerAgreementTemplate
    {
        return PartnerAgreementTemplate::query()->where('company_id',$company)->where('partner_type',$type)->first();
    }

    public function content(Request $request): array
    {
        $data = $request->validate([
            'title'=>'required|string|max:120', 'body'=>'required|string|max:180000', 'body_format'=>'nullable|in:plain,html',
            'company_signer'=>'nullable|string|max:120','company_designation'=>'nullable|string|max:120',
            'partner_signer'=>'nullable|string|max:120','partner_designation'=>'nullable|string|max:120',
            'witness1'=>'nullable|string|max:120','witness2'=>'nullable|string|max:120',
            'width_mm'=>'required|integer|between:150,260','height_mm'=>'required|integer|between:210,500',
            'first_top_mm'=>'required|integer|between:10,220','top_mm'=>'required|integer|between:10,60',
            'bottom_mm'=>'required|integer|between:10,60','left_mm'=>'required|integer|between:10,50',
            'right_mm'=>'required|integer|between:10,50','font_pt'=>'required|integer|between:10,16',
        ]);
        foreach (['company_signer','company_designation','partner_signer','partner_designation','witness1','witness2'] as $key) $data[$key] = $data[$key] ?? '';
        foreach (['width_mm','height_mm','first_top_mm','top_mm','bottom_mm','left_mm','right_mm','font_pt'] as $key) $data[$key] = (int)$data[$key];
        if ($data['height_mm'] - $data['first_top_mm'] - $data['bottom_mm'] < 85 || $data['height_mm'] - $data['top_mm'] - $data['bottom_mm'] < 85) {
            throw ValidationException::withMessages(['first_top_mm'=>'Leave at least 85 mm of printable content height on each page.']);
        }
        if ($data['width_mm'] - $data['left_mm'] - $data['right_mm'] < 90) {
            throw ValidationException::withMessages(['left_mm'=>'Leave at least 90 mm of printable width.']);
        }
        $data['body_format']=$data['body_format']??'plain';
        if ($data['body_format']==='html') {
            $data['body']=AgreementWording::sanitize($data['body']);
            $text=trim(str_replace(AgreementWording::BREAK,'',AgreementWording::text($data['body'])));
        } else {
            $text=trim($data['body']);
        }
        if ($text==='' || mb_strlen($text)>24000) {
            throw ValidationException::withMessages(['body'=>'Enter agreement wording of 1 to 24,000 text characters.']);
        }
        return $data;
    }

    public function editorContent(array $content): array
    {
        $content['body']=($content['body_format']??'plain')==='html'
            ? AgreementWording::sanitize($content['body'])
            : AgreementWording::fromPlain($content['body']);
        $content['body_format']='html';
        return $content;
    }

    public function parties(Company $company, Depot|Dealer $partner): array
    {
        return ['company_address'=>(string)($company->address??''),'partner_address'=>(string)($partner->address??''),'proprietor'=>(string)($partner->proprietor_name??'')];
    }

    public function context(PartnerAgreement $agreement): array
    {
        return ['company'=>$agreement->company_name,'partner'=>$agreement->recipient_name,
            'company_address'=>$agreement->parties['company_address']??'','partner_address'=>$agreement->parties['partner_address']??'',
            'proprietor'=>$agreement->parties['proprietor']??'','type'=>ucfirst($agreement->partner_type),
            'effective_from'=>$agreement->effective_from->format('d M Y'),'effective_until'=>$agreement->effective_until?->format('d M Y')??'As agreed',
            'agreement_no'=>$agreement->number,'status'=>$agreement->status];
    }

    public function expand(array $content,array $context): array
    {
        $tokens=[];
        foreach (['company','partner','company_address','partner_address','proprietor','type','effective_from','effective_until','agreement_no'] as $key) $tokens['{'.$key.'}']=(string)($context[$key]??'');
        foreach (['title','company_signer','company_designation','partner_signer','partner_designation','witness1','witness2'] as $key) $content[$key]=strtr((string)($content[$key]??''),$tokens);
        $content['body']=($content['body_format']??'plain')==='html'
            ? AgreementWording::sanitize((string)$content['body'],$tokens,true)
            : strtr((string)$content['body'],$tokens);
        return $content;
    }

    public function ready(PartnerAgreement $agreement): void
    {
        $content=$this->expand($agreement->content,$this->context($agreement));
        $text=($content['body_format']??'plain')==='html'?AgreementWording::text($content['body']):$content['body'];
        if (preg_match('/\[\s*Enter\b/i',$text) || trim($text)==='') {
            throw ValidationException::withMessages(['body'=>'Replace the sample [Enter ...] instructions with your reviewed agreement wording before publishing.']);
        }
    }

    public function buyerQuery(User $user): Builder
    {
        $query = PartnerAgreement::query()->where('status','published')->whereHas('company',fn($q)=>$q->where('status','active'));
        $keys=[];
        foreach (['depot'=>Depot::class,'dealer'=>Dealer::class] as $type=>$model) {
            if (!$user->hasRole($type,'web')) continue;
            $companies=Company::active()->whereIn('id',$model::query()->where('manager_user_id',$user->id)->select('company_id'))->get();
            foreach ($companies as $company) {
                $ids=$this->partners->eligible($company,$type)->where('manager_user_id',$user->id)->pluck('id')->all();
                if ($ids) $keys[]=[$type,$ids,$company->id];
            }
        }
        if (!$keys) return $query->whereRaw('1=0');
        return $query->where(function($q) use($keys) {
            foreach($keys as [$type,$ids,$company]) $q->orWhere(fn($r)=>$r->where('partner_type',$type)->whereIn($type.'_id',$ids)->whereNull($type==='depot'?'dealer_id':'depot_id')->where('company_id',$company));
        });
    }
}
