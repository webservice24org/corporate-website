<?php

namespace Tests\Feature\ERP;

use App\Models\{Company, Dealer, Depot, District, Division, PartnerAgreement, PartnerAgreementTemplate, Upazila, User};
use App\Services\Storefront\PartnerAgreements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PartnerAgreementTest extends TestCase
{
    use RefreshDatabase;
    public static function types(): array { return [['depot'],['dealer']]; }

    #[DataProvider('types')]
    public function test_review_publication_print_and_visibility_are_partner_scoped(string $type): void
    {
        $this->withoutVite();
        $admin=User::factory()->create();$admin->assignRole(Role::findOrCreate('super-admin','web'));
        $owner=User::factory()->create();$owner->assignRole(Role::findOrCreate($type,'web'));
        $other=User::factory()->create();$other->assignRole(Role::findOrCreate($type,'web'));
        $company=Company::create(['name'=>'Agreement Company','code'=>'AGR-TEST','timezone'=>'Asia/Dhaka','currency_code'=>'BDT','status'=>'active']);
        $division=Division::create(['name'=>'Division','is_active'=>true]);
        $district=District::create(['division_id'=>$division->id,'name'=>'District','is_active'=>true]);
        $upazila=Upazila::create(['district_id'=>$district->id,'name'=>'Upazila','is_active'=>true]);
        $depot=Depot::create(['company_id'=>$company->id,'division_id'=>$division->id,'district_id'=>$district->id,'name'=>'Approved Depot','manager_user_id'=>$type==='depot'?$owner->id:null,'is_active'=>true]);
        $partner=$depot;
        if($type==='dealer')$partner=Dealer::create(['company_id'=>$company->id,'depot_id'=>$depot->id,'upazila_id'=>$upazila->id,'business_name'=>'Approved Dealer','manager_user_id'=>$owner->id,'is_active'=>true]);

        $base='/erp/partner-agreements';
        $defaults=app(PartnerAgreements::class)->defaults($type);
        $from=now('Asia/Dhaka')->toDateString();$until=now('Asia/Dhaka')->addYear()->toDateString();
        $dateFields=['effective_from'=>$from,'effective_until'=>$until];
        $this->actingAs($owner)->get($base)->assertForbidden();
        $this->actingAs($admin)->get($base.'/create?company_id='.$company->id.'&type='.$type)->assertOk()->assertInertia(fn(Assert $p)=>$p->component('ERP/CRM/PartnerAgreements/Index')->where('screen','create')->has('partners',1)->where('partners.0.id',$partner->id));
        $this->post($base.'/template',$defaults+['company_id'=>$company->id,'type'=>$type,'revision'=>0])->assertRedirect();
        $template=PartnerAgreementTemplate::sole();
        $templatePrint=$base.'/template/print?company_id='.$company->id.'&type='.$type.'&preview=1';
        $this->get($templatePrint)->assertOk()->assertSee('Example approved business')->assertSee('window.print()');
        $this->actingAs($owner)->get($templatePrint)->assertForbidden();
        $this->actingAs($admin);
        $this->post($base,['company_id'=>$company->id,'type'=>$type,'partner_id'=>$partner->id]+$dateFields)->assertRedirect();
        $a=PartnerAgreement::sole();$this->assertSame('draft',$a->status);
        $buyer='/account/agreements/'.$a->id;$change=$base.'/'.$a->id.'/lifecycle';
        $this->actingAs($owner)->get($buyer)->assertNotFound();
        $this->post($change,['action'=>'publish','revision'=>1,'reviewed'=>true,'reason'=>'Unauthorized'])->assertForbidden();
        $this->actingAs($admin)->post($change,['action'=>'publish','revision'=>1,'reviewed'=>true,'reason'=>'Unedited sample'])->assertSessionHasErrors('body');
        $content=array_replace($defaults,['body'=>'Reviewed terms for {partner} and {company}. <script>alert(1)</script>','first_top_mm'=>85]);
        $this->post($base.'/'.$a->id.'/edit',$content+$dateFields+['revision'=>1])->assertRedirect();
        $a->refresh();
        $this->get($base.'/'.$a->id.'/print')->assertOk()->assertSee('DRAFT')->assertSee('85mm')->assertSee($partner->name??$partner->business_name)->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>',false);
        $this->get($base.'/'.$a->id.'/edit')->assertInertia(fn(Assert $p)=>$p->where('content.body_format','html')->where('content.body','<p>Reviewed terms for {partner} and {company}. &lt;script&gt;alert(1)&lt;/script&gt;</p>'));
        $rich=array_replace($defaults,['body_format'=>'html','body'=>'<p><strong>Reviewed terms for {partner}</strong></p><p style="text-align:center;position:fixed" onclick="alert(1)">Bangladesh</p><p>[[PAGE_BREAK]]</p><p><em>Second page</em><script>alert(1)</script><a href="javascript:alert(2)">Unsafe link</a></p>','first_top_mm'=>85]);
        $this->post($base.'/'.$a->id.'/edit',$rich+$dateFields+['revision'=>$a->revision])->assertRedirect($base.'/'.$a->id.'/edit');
        $a->refresh();
        $this->assertSame('html',$a->content['body_format']);
        $this->assertStringNotContainsString('onclick',$a->content['body']);
        $this->assertStringNotContainsString('javascript:',$a->content['body']);
        $this->get($base.'/'.$a->id.'/print?preview=1')->assertOk()->assertSee('<strong>Reviewed terms for ',false)->assertSee('style="text-align:center"',false)->assertSee('<div class="agreement-page-break" aria-hidden="true"></div>',false)->assertDontSee('<script>alert(1)</script>',false)->assertSee('window.print()');
        $this->post($change,['action'=>'publish','revision'=>$a->revision,'reviewed'=>true,'reason'=>'Reviewed final wording'])->assertRedirect();
        $a->refresh();$this->assertSame('published',$a->status);
        $original=$a->published_at->toISOString();$originalContent=$a->content;
        $this->get($base.'/'.$a->id.'/edit')->assertStatus(409);
        $this->post($base.'/template',array_replace($defaults,['body'=>'New template'])+['company_id'=>$company->id,'type'=>$type,'revision'=>$template->revision])->assertRedirect();
        $this->assertSame($originalContent,$a->fresh()->content);
        $this->actingAs($owner)->get('/account/dashboard')->assertOk()->assertSee($a->number);
        $this->get('/account/agreements')->assertOk()->assertSee($a->number);
        $this->get($buyer)->assertOk()->assertSee('Reviewed terms');
        $this->actingAs($other)->get($buyer)->assertNotFound();
        $this->actingAs($admin)->post($change,['action'=>'deactivate','revision'=>$a->revision,'reviewed'=>true,'reason'=>'Temporary hold'])->assertRedirect();
        $a->refresh();$this->assertSame('inactive',$a->status);
        $this->actingAs($owner)->get($buyer)->assertNotFound();
        $this->get('/account/dashboard')->assertOk()->assertDontSee($a->number);
        $this->actingAs($admin)->post($change,['action'=>'activate','revision'=>$a->revision-1,'reviewed'=>true,'reason'=>'Stale'])->assertStatus(409);
        $this->post($change,['action'=>'activate','revision'=>$a->revision,'reviewed'=>true,'reason'=>'Resume'])->assertRedirect();
        $a->refresh();$this->assertSame($original,$a->published_at->toISOString());$this->assertSame($originalContent,$a->content);
        $this->actingAs($owner)->get($buyer)->assertOk();
        $partner->update(['manager_user_id'=>null]);
        $this->get($buyer)->assertNotFound();
        $partner->update(['manager_user_id'=>$owner->id]);
        $this->get($buyer)->assertOk();
        $partner->update(['is_active'=>false]);
        $this->get($buyer)->assertNotFound();
        $partner->update(['is_active'=>true]);
        $this->actingAs($admin)->post($change,['action'=>'delete','revision'=>$a->revision,'reviewed'=>true,'reason'=>'Retain audit only'])->assertRedirect();
        $a->refresh();$this->assertSame('deleted',$a->status);
        $this->assertDatabaseHas('master_profile_activities',['subject_type'=>$a->getMorphClass(),'subject_id'=>$a->id,'action'=>'agreement.deleted','actor_id'=>$admin->id]);
        $this->get($base.'/'.$a->id.'/print')->assertNotFound();
        $this->get($base)->assertInertia(fn(Assert $p)=>$p->has('rows.data',0));
        $this->get($base.'?status=deleted')->assertInertia(fn(Assert $p)=>$p->has('rows.data',1));
        $this->actingAs($owner)->get($buyer)->assertNotFound();
        $this->get('/account/agreements')->assertOk()->assertDontSee($a->number);
    }
}
