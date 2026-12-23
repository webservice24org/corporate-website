<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Models\{Company, Dealer, Depot, PartnerCertificate, PartnerCertificateTemplate, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PartnerCertificates
{
    public const ASSETS = ['logo', 'signature1', 'signature2'];

    public function defaults(string $type): array
    {
        return [
            'theme' => 'ivory',
            'title' => 'Authorized '.ucfirst($type).' Certificate',
            'intro' => 'This is to certify that',
            'body' => 'is an authorized {type} of {company} for the period stated below.',
            'footer' => 'In recognition of our valued business partnership.',
            'signer1_name' => '', 'signer1_title' => 'Managing Director',
            'signer2_name' => '', 'signer2_title' => '',
            'logo' => null, 'signature1' => null, 'signature2' => null,
        ];
    }

    public function template(int $company, string $type): ?PartnerCertificateTemplate
    {
        return PartnerCertificateTemplate::query()->where('company_id', $company)->where('partner_type', $type)->first();
    }

    /** Match the active CRM distribution masters, not the separate login setup.
     *  Masters created directly (e.g. lead conversion) have no application.
     *  If any application is linked, require approval for this company.
     */
    public function eligible(Company $company, string $type): Builder
    {
        $activeMaster = function ($query) use ($company) {
            return $query->where('company_id', $company->id)->where('is_active', true)
                ->where(fn ($q) => $q->whereDoesntHave('applications')
                    ->orWhereHas('applications', fn ($app) => $app->where('company_id', $company->id)->where('status', 'approved')));
        };
        $q = $activeMaster($type === 'depot' ? Depot::query() : Dealer::query());
        if ($type === 'dealer') {
            $q->whereHas('depot', $activeMaster);
        }
        return $q;
    }

    /** Creating/confirming a certificate does not create or authorize a login. */
    public function recipient(Company $company, string $type, int $id, bool $lock = false): Depot|Dealer
    {
        abort_unless(in_array($type, ['depot','dealer'], true) && $company->status === 'active', 404);
        $query = $this->eligible($company, $type);
        if ($lock) $query->lockForUpdate();
        $partner = $query->find($id);
        if (!$partner) {
            throw ValidationException::withMessages(['partner_id' => 'Select an active approved CRM partner belonging to this company.']);
        }
        return $partner;
    }

    public function portalReady(Depot|Dealer $partner, string $type): bool
    {
        return (bool) $partner->manager?->hasRole($type, 'web');
    }

    public function certificatePortalReady(PartnerCertificate $certificate): bool
    {
        $company = $certificate->company;
        if (!$company || $company->status !== 'active') return false;
        $partner = $this->eligible($company, $certificate->partner_type)->with('manager.roles')->find($certificate->partnerId());
        return $partner !== null && $this->portalReady($partner, $certificate->partner_type);
    }

    public function name(Depot|Dealer $partner): string
    {
        return $partner instanceof Depot ? $partner->name : $partner->business_name;
    }

    public function today(Company $company): string
    {
        return now($company->timezone ?: config('app.timezone'))->toDateString();
    }

    /** Validate only editable wording and image inputs, never trust posted asset paths. */
    public function design(Request $request, array $old, array &$newFiles): array
    {
        $rules = [
            'theme' => 'required|in:ivory,midnight', 'title' => 'required|string|max:75',
            'intro' => 'required|string|max:100', 'body' => 'required|string|max:420',
            'footer' => 'nullable|string|max:100',
            'signer1_name' => 'nullable|string|max:65', 'signer1_title' => 'nullable|string|max:80',
            'signer2_name' => 'nullable|string|max:65', 'signer2_title' => 'nullable|string|max:80',
        ];
        foreach (self::ASSETS as $key) {
            $rules[$key.'_file'] = ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:1024', 'dimensions:max_width=1800,max_height=1800'];
            $rules['remove_'.$key] = ['nullable', 'boolean'];
        }
        $validated = $request->validate($rules);
        $design = [];
        foreach (array_keys($rules) as $key) {
            if (!str_ends_with($key, '_file') && !str_starts_with($key, 'remove_')) {
                $design[$key] = $validated[$key] ?? '';
            }
        }
        foreach (self::ASSETS as $key) {
            $design[$key] = !empty($validated['remove_'.$key]) ? null : ($old[$key] ?? null);
            if ($file = $request->file($key.'_file')) {
                $mime = $file->getMimeType();
                $ext = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime] ?? null;
                if (!$ext) throw ValidationException::withMessages([$key.'_file' => 'Unsupported image format.']);
                $path = 'partner-certificates/'.Str::uuid().'.'.$ext;
                $bytes = file_get_contents($file->getRealPath());
                if (!is_string($bytes) || !Storage::disk('local')->put($path, $bytes)) {
                    throw ValidationException::withMessages([$key.'_file' => 'Could not store certificate image.']);
                }
                $newFiles[] = $path;
                $design[$key] = $path;
            }
        }
        return $design;
    }

    /** Immutable files are kept while any certificate snapshot may reference them. */
    public function image(?string $path): ?string
    {
        if (!$path) return null;
        abort_unless(preg_match('~^partner-certificates/[a-f0-9-]{36}\.(jpg|png|webp)$~D', $path), 409, 'Invalid certificate image reference.');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 409, 'A certificate image is missing from private storage.');
        $data = $disk->get($path);
        abort_unless(is_string($data) && strlen($data) <= 1048576, 409, 'Certificate image unavailable.');
        $mime = ['jpg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'][pathinfo($path, PATHINFO_EXTENSION)];
        return 'data:'.$mime.';base64,'.base64_encode($data);
    }

    public function images(array $design): array
    {
        $images = [];
        foreach (self::ASSETS as $key) $images[$key] = $this->image($design[$key] ?? null);
        return $images;
    }

    public function ensureReady(array $design): void
    {
        if (empty($design['logo']) || empty($design['signature1']) || trim($design['signer1_name'] ?? '') === '') {
            throw ValidationException::withMessages(['design' => 'Add a company logo and the first authorized signatory name and signature before confirming.']);
        }
        if ((!empty($design['signature2']) || !empty($design['signer2_name']) || !empty($design['signer2_title'])) &&
            (empty($design['signature2']) || empty($design['signer2_name']))) {
            throw ValidationException::withMessages(['design' => 'Complete the second signature and name, or remove the second signatory.']);
        }
        $this->images($design);
    }

    public function status(PartnerCertificate $certificate): string
    {
        if ($certificate->status !== 'confirmed') return $certificate->status;
        $company = $certificate->company;
        $today = $company ? $this->today($company) : now()->toDateString();
        if ($certificate->valid_until->toDateString() < $today) return 'expired';
        if ($certificate->valid_from->toDateString() > $today) return 'not yet valid';
        return 'confirmed';
    }

    /** Expand a fixed set of tokens; views escape all resulting text. */
    public function renderData(array $design, array $context): array
    {
        $tokens = [
            '{recipient}' => $context['recipient'], '{company}' => $context['company'],
            '{type}' => ucfirst($context['type']), '{valid_from}' => $context['from'],
            '{valid_until}' => $context['until'], '{certificate_no}' => $context['number'],
        ];
        foreach (['title','intro','body','footer'] as $field) {
            $design[$field] = strtr((string) ($design[$field] ?? ''), $tokens);
        }
        return ['design' => $design, 'images' => $this->images($design), 'context' => $context];
    }

    public function context(PartnerCertificate $c): array
    {
        return ['recipient'=>$c->recipient_name, 'company'=>$c->company_name, 'type'=>$c->partner_type,
            'from'=>$c->valid_from->format('d M Y'), 'until'=>$c->valid_until->format('d M Y'), 'number'=>$c->number,
            'status'=>$this->status($c), 'issued'=>$c->confirmed_at?->copy()->timezone($c->company?->timezone ?: config('app.timezone'))->format('d M Y')];
    }

    /** Certificate-only authorization. Do not use this to expand order or buyer
     *  document access. Every request resolves the current CRM owner and role.
     */
    public function buyerQuery(User $user): Builder
    {
        // Allowlist only confirmed records; draft, inactive, revoked and deleted are never portal-visible.
        $query = PartnerCertificate::query()->with('company')->where('status','confirmed')
            ->whereHas('company', fn ($q) => $q->where('status','active'));
        $keys = [];
        foreach (['depot'=>Depot::class, 'dealer'=>Dealer::class] as $type=>$model) {
            if (!$user->hasRole($type, 'web')) continue;
            $companies = Company::active()->whereIn('id', $model::query()->where('manager_user_id', $user->id)->select('company_id'))->get();
            foreach ($companies as $company) {
                $ids = $this->eligible($company,$type)->where('manager_user_id',$user->id)->pluck('id')->all();
                if ($ids) $keys[] = [$type,$ids,$company->id];
            }
        }
        if (!$keys) return $query->whereRaw('1 = 0');
        return $query->where(function ($q) use ($keys) {
            foreach ($keys as [$type,$ids,$company]) {
                $q->orWhere(fn ($row) => $row->where('partner_type',$type)->whereIn($type.'_id',$ids)
                    ->whereNull($type==='depot'?'dealer_id':'depot_id')->where('company_id',$company));
            }
        });
    }
}
