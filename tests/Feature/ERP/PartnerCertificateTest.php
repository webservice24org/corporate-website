<?php

namespace Tests\Feature\ERP;

use App\Models\{Company, Dealer, DealerApplication, Depot, DepotApplication, District, Division, PartnerCertificate, PartnerCertificateTemplate, Upazila, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PartnerCertificateTest extends TestCase
{
    use RefreshDatabase;

    public static function types(): array { return [['depot',true,true], ['dealer',true,true], ['depot',false,true], ['dealer',false,true], ['dealer',false,false]]; }

    #[DataProvider('types')]
    public function test_confirmed_certificate_is_private_immutable_and_revocable(string $type, bool $linked, bool $applicationApproved): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $owner = User::factory()->create(); $owner->assignRole(Role::findOrCreate($type,'web'));
        $other = User::factory()->create(); $other->assignRole(Role::findOrCreate($type,'web'));
        $admin = User::factory()->create(); $admin->assignRole(Role::findOrCreate('super-admin','web'));
        $company = Company::create(['name'=>'Certificate Company','code'=>'CERT-TEST','timezone'=>'Asia/Dhaka','currency_code'=>'BDT','status'=>'active']);
        $division = Division::create(['name'=>'Division','is_active'=>true]);
        $district = District::create(['division_id'=>$division->id,'name'=>'District','is_active'=>true]);
        $upazila = Upazila::create(['district_id'=>$district->id,'name'=>'Upazila','is_active'=>true]);
        $depot = Depot::create(['company_id'=>$company->id,'division_id'=>$division->id,'district_id'=>$district->id,'name'=>'Approved Depot','manager_user_id'=>$type==='depot'&&$linked?$owner->id:null,'is_active'=>true]);
        $application = ['company_id'=>$company->id,'depot_id'=>$depot->id,'business_name'=>'Business','proprietor_name'=>'Buyer','phone'=>'01700000000','business_address'=>'Address','status'=>'approved'];
        DepotApplication::withoutEvents(fn()=>DepotApplication::create($application));
        $partner = $depot;
        if ($type==='dealer') {
            $partner = Dealer::create(['company_id'=>$company->id,'depot_id'=>$depot->id,'upazila_id'=>$upazila->id,'business_name'=>'Approved Dealer','manager_user_id'=>$linked?$owner->id:null,'is_active'=>true]);
            if ($applicationApproved) DealerApplication::withoutEvents(fn()=>DealerApplication::create([...$application,'dealer_id'=>$partner->id,'upazila_id'=>$upazila->id,'public_token'=>(string)Str::uuid()]));
        }
        $base='/erp/partner-certificates';
        $data=['company_id'=>$company->id,'type'=>$type,'revision'=>0,'theme'=>'ivory',
            'title'=>'Authorization certificate','intro'=>'This is to certify that','body'=>'Authorized {type} of {company}',
            'footer'=>'Partnership','signer1_name'=>'Authorized signer','signer1_title'=>'Managing Director',
            'signer2_name'=>'','signer2_title'=>'',
            'logo_file'=>UploadedFile::fake()->image('logo.png',100,100),
            'signature1_file'=>UploadedFile::fake()->image('sign.png',120,50)];
        $this->actingAs($owner)->get($base)->assertForbidden();
        $this->post($base.'/template',$data)->assertForbidden();
        $this->actingAs($admin)->post($base.'/template',$data)->assertRedirect();
        $this->get($base.'/create?company_id='.$company->id.'&type='.$type)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('ERP/CRM/PartnerCertificates/Index')
                ->where('screen','create')->has('partners',1)->where('partners.0.id',$partner->id)
                ->where('partners.0.portal_ready',$linked));
        $template=PartnerCertificateTemplate::sole();
        Storage::disk('local')->assertExists([$template->design['logo'],$template->design['signature1']]);
        $from=now('Asia/Dhaka')->toDateString();$until=now('Asia/Dhaka')->addYear()->toDateString();
        $this->post($base,['company_id'=>$company->id,'type'=>$type,'partner_id'=>$partner->id,'valid_from'=>$from,'valid_until'=>$until])->assertRedirect();
        $c=PartnerCertificate::sole();
        $this->assertSame('draft',$c->status);
        $buyer='/account/certificates/'.$c->id;
        $this->actingAs($owner)->get($buyer)->assertNotFound();
        $this->post($base.'/'.$c->id.'/confirm',['revision'=>1,'confirm'=>'1'])->assertForbidden();
        $this->actingAs($admin)->get($base.'/'.$c->id)->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/CRM/PartnerCertificates/Index')->where('screen','show')->where('context.status','draft'));
        $this->post($base.'/'.$c->id.'/confirm',['revision'=>1,'confirm'=>'1'])->assertRedirect();
        $c->refresh();$this->assertSame('confirmed',$c->status);$this->assertSame($admin->id,$c->confirmed_by);
        $this->post($base.'/'.$c->id.'/confirm',['revision'=>1,'confirm'=>'1'])->assertStatus(409);
        $this->get($base.'/'.$c->id.'/edit')->assertStatus(409);

        if (!$linked) {
            $this->actingAs($owner)->get($buyer)->assertNotFound();
            $partner->update(['manager_user_id'=>$owner->id]);
        }
        $this->actingAs($owner)->get('/account/dashboard')->assertOk()->assertSee($c->number);
        $this->get($buyer)->assertOk()->assertSee($c->recipient_name)->assertSee('Authorization certificate');
        $this->actingAs($other)->get($buyer)->assertNotFound();
        $this->actingAs($admin)->post($base.'/template',array_merge($data,['revision'=>1,'title'=>'New template title','logo_file'=>null,'signature1_file'=>null]))->assertRedirect();
        $this->assertSame('Authorization certificate',$c->fresh()->design['title']);
        // Lifecycle access, visibility, concurrency and immutable issuance metadata.
        $lifecycle = $base.'/'.$c->id.'/lifecycle';
        $initialRevision=$c->revision;
        $originalIssued=$c->confirmed_at->toISOString();
        $originalDesign=$c->design;
        $this->actingAs($owner)->post($lifecycle,['action'=>'deactivate','revision'=>$initialRevision,'reason'=>'Unauthorized'])->assertForbidden();
        $this->actingAs($other)->post($lifecycle,['action'=>'delete','revision'=>$initialRevision,'reason'=>'Unauthorized'])->assertForbidden();
        $nonSuperAdmin=User::factory()->create();
        $nonSuperAdmin->assignRole(Role::findOrCreate('admin','web'));
        $this->actingAs($nonSuperAdmin)->post($lifecycle,['action'=>'activate','revision'=>$initialRevision,'reason'=>'Unauthorized'])->assertForbidden();
        $this->actingAs($admin)->post($lifecycle,['action'=>'deactivate','revision'=>$initialRevision,'reason'=>'Temporary suspension'])->assertRedirect();
        $c->refresh();$this->assertSame('inactive',$c->status);
        $this->assertDatabaseHas('master_profile_activities',['subject_type'=>$c->getMorphClass(),'subject_id'=>$c->id,'actor_id'=>$admin->id,'action'=>'certificate.deactivated']);
        $this->get($base.'/'.$c->id.'/print')->assertOk()->assertSee('INACTIVE');
        $this->get($base.'?status=inactive')->assertInertia(fn(Assert $page)=>$page->has('rows.data',1)->where('rows.data.0.status','inactive'));
        $this->post($lifecycle,['action'=>'activate','revision'=>$initialRevision,'reason'=>'Stale request'])->assertStatus(409);
        $this->actingAs($owner)->get('/account/dashboard')->assertOk()->assertDontSee($c->number);
        $this->get('/account/certificates')->assertOk()->assertDontSee($c->number);
        $this->get($buyer)->assertNotFound();
        $this->actingAs($admin)->post($lifecycle,['action'=>'activate','revision'=>$c->revision,'reason'=>'Resume authorization'])->assertRedirect();
        $c->refresh();$this->assertSame('confirmed',$c->status);
        $this->assertSame($originalIssued,$c->confirmed_at->toISOString());
        $this->assertSame($originalDesign,$c->design);
        $this->actingAs($owner)->get('/account/dashboard')->assertOk()->assertSee($c->number);
        $this->get($buyer)->assertOk();
        $partner->update(['is_active'=>false]);
        $this->actingAs($owner)->get($buyer)->assertNotFound();
        $partner->update(['is_active'=>true]);
        $this->actingAs($admin)->post($base.'/'.$c->id.'/revoke',['revision'=>$c->revision,'reason'=>'Replacement required'])->assertRedirect();
        $this->assertSame('revoked',$c->fresh()->status);
        $this->actingAs($owner)->get($buyer)->assertNotFound();
        $this->get('/account/certificates')->assertOk()->assertDontSee($c->number);
        $this->actingAs($admin)->post($lifecycle,['action'=>'activate','revision'=>$c->fresh()->revision,'reason'=>'Attempt to reactivate revoked'])->assertStatus(409);

        // Delete a test draft; retain the number and audit entry, not a portal document.
        $makeDraft = function () use ($base,$company,$type,$partner,$from,$until) {
            $this->post($base,['company_id'=>$company->id,'type'=>$type,'partner_id'=>$partner->id,'valid_from'=>$from,'valid_until'=>$until])->assertRedirect();
            return PartnerCertificate::latest('id')->firstOrFail();
        };
        $draft=$makeDraft();
        $draftAction=$base.'/'.$draft->id.'/lifecycle';
        $this->post($draftAction,['action'=>'activate','revision'=>$draft->revision,'reason'=>'Cannot bypass confirmation'])->assertStatus(409);
        $this->post($draftAction,['action'=>'delete','revision'=>$draft->revision,'reason'=>'Test draft'])->assertRedirect($base);
        $draft->refresh();$this->assertSame('deleted',$draft->status);
        $this->post($base.'/'.$draft->id.'/confirm',['revision'=>$draft->revision,'confirm'=>'1'])->assertStatus(409);
        $this->get($base.'/'.$draft->id.'/print')->assertNotFound();
        $this->get($base.'?status=deleted')->assertInertia(fn(Assert $page)=>$page->has('rows.data',1)->where('rows.data.0.id',$draft->id));
        $this->get($base.'/'.$draft->id)->assertInertia(fn(Assert $page)=>$page->where('certificate.status','deleted')->where('history.0.reason','Test draft'));

        // Delete a certificate that was visible to the buyer, then verify all entry points.
        $issued=$makeDraft();
        $this->post($base.'/'.$issued->id.'/confirm',['revision'=>$issued->revision,'confirm'=>'1'])->assertRedirect();
        $issued->refresh();
        $this->actingAs($owner)->get('/account/certificates/'.$issued->id)->assertOk();
        $this->actingAs($admin)->post($base.'/'.$issued->id.'/lifecycle',['action'=>'delete','revision'=>$issued->revision,'reason'=>'Duplicate issued certificate'])->assertRedirect($base);
        $issued->refresh();$this->assertSame('deleted',$issued->status);
        $this->assertNotNull($issued->confirmed_at);
        $this->assertDatabaseHas('master_profile_activities',['subject_type'=>$issued->getMorphClass(),'subject_id'=>$issued->id,'actor_id'=>$admin->id,'action'=>'certificate.deleted']);
        $this->get($base)->assertInertia(fn(Assert $page)=>$page->has('rows.data',1)->where('rows.data.0.id',$c->id));
        $this->post($base.'/'.$issued->id.'/lifecycle',['action'=>'activate','revision'=>$issued->revision,'reason'=>'Cannot restore deleted'])->assertStatus(409);
        $this->actingAs($owner)->get('/account/dashboard')->assertOk()->assertDontSee($issued->number);
        $this->get('/account/certificates')->assertOk()->assertDontSee($issued->number);
        $this->get('/account/certificates/'.$issued->id)->assertNotFound();
    }

    public function test_dropdown_scope_excludes_inactive_pending_and_other_company_records(): void
    {
        $company=Company::create(['name'=>'Scope A','code'=>'CERT-SCOPE-A','timezone'=>'Asia/Dhaka','currency_code'=>'BDT','status'=>'active']);
        $otherCompany=Company::create(['name'=>'Scope B','code'=>'CERT-SCOPE-B','timezone'=>'Asia/Dhaka','currency_code'=>'BDT','status'=>'active']);
        $division=Division::create(['name'=>'Division','is_active'=>true]);
        $district=District::create(['division_id'=>$division->id,'name'=>'District','is_active'=>true]);
        $create=fn ($co,$name,$active)=>Depot::create(['company_id'=>$co->id,'division_id'=>$division->id,'district_id'=>$district->id,'name'=>$name,'is_active'=>$active]);
        $allowed=$create($company,'Active CRM master',true);
        $approved=$create($company,'Approved without login',true);
        $pending=$create($company,'Pending application',true);
        $rejected=$create($company,'Rejected application',true);
        $create($company,'Inactive',false);
        $create($otherCompany,'Other company',true);
        foreach ([[$approved,'approved'],[$pending,'pending'],[$rejected,'rejected']] as [$depot,$status]) {
            DepotApplication::withoutEvents(fn()=>DepotApplication::create([
                'company_id'=>$company->id,'depot_id'=>$depot->id,'business_name'=>$depot->name,
                'proprietor_name'=>'Buyer','phone'=>'01700000000','business_address'=>'Address','status'=>$status,
            ]));
        }
        $service=app(\App\Services\Storefront\PartnerCertificates::class);
        $this->assertEqualsCanonicalizing([$allowed->id,$approved->id],$service->eligible($company,'depot')->pluck('id')->all());
    }
}
