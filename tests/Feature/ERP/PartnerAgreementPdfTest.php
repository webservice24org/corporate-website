<?php

namespace Tests\Feature\ERP;

use App\Models\{Company, Dealer, Depot, District, Division, PartnerAgreement, Upazila, User};
use App\Services\Storefront\{AgreementPdfRenderer, PartnerAgreements};
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PartnerAgreementPdfTest extends TestCase
{
    use RefreshDatabase;

    public static function types(): array { return [['depot'],['dealer']]; }

    #[DataProvider('types')]
    public function test_pdf_downloads_enforce_publication_and_current_recipient_access(string $type): void
    {
        $this->withoutVite();
        $admin=User::factory()->create();$admin->assignRole(Role::findOrCreate('super-admin','web'));
        $owner=User::factory()->create();$owner->assignRole(Role::findOrCreate($type,'web'));
        $other=User::factory()->create();$other->assignRole(Role::findOrCreate($type,'web'));
        $ordinary=User::factory()->create();
        $company=Company::create(['name'=>'PDF Company','code'=>'AGR-PDF','timezone'=>'Asia/Dhaka','currency_code'=>'BDT','status'=>'active']);
        $division=Division::create(['name'=>'Division','is_active'=>true]);
        $district=District::create(['division_id'=>$division->id,'name'=>'District','is_active'=>true]);
        $upazila=Upazila::create(['district_id'=>$district->id,'name'=>'Upazila','is_active'=>true]);
        $depot=Depot::create(['company_id'=>$company->id,'division_id'=>$division->id,'district_id'=>$district->id,'name'=>'Approved Depot','manager_user_id'=>$type==='depot'?$owner->id:null,'is_active'=>true]);
        $partner=$depot;
        if ($type==='dealer') $partner=Dealer::create(['company_id'=>$company->id,'depot_id'=>$depot->id,'upazila_id'=>$upazila->id,'business_name'=>'Approved Dealer','manager_user_id'=>$owner->id,'is_active'=>true]);

        $service=app(PartnerAgreements::class);
        $content=array_replace($service->defaults($type),[
            'body_format'=>'html',
            'body'=>'<p><strong>Agreement for {partner}</strong></p><p>[[PAGE_BREAK]]</p><p>Second page</p>',
            'first_top_mm'=>85,
        ]);
        $a=PartnerAgreement::create([
            'number'=>'AGR-TEST-PDF','company_id'=>$company->id,'partner_type'=>$type,
            'depot_id'=>$type==='depot'?$partner->id:null,'dealer_id'=>$type==='dealer'?$partner->id:null,
            'recipient_name'=>$service->partners->name($partner),'company_name'=>$company->name,
            'parties'=>$service->parties($company,$partner),'effective_from'=>'2026-12-01','effective_until'=>'2027-12-01',
            'status'=>'draft','content'=>$content,'revision'=>1,'created_by'=>$admin->id,
        ]);
        $adminUrl=route('erp.partner-agreements.download',$a->id);
        $buyerUrl=route('buyer.partner-agreements.download',$a->id);
        $change=route('erp.partner-agreements.lifecycle',$a->id);

        $pdf="%PDF-1.7\n% Simulated PDF renderer output, not a real document.\n%%EOF";
        $renders=0;
        $revoke=false;
        $this->mock(AgreementPdfRenderer::class,function($mock)use($pdf,&$renders,&$revoke,$partner){
            $mock->shouldReceive('render')->times(3)->andReturnUsing(function($html,$root,$browser)use($pdf,&$renders,&$revoke,$partner){
                ++$renders;
                $this->assertStringContainsString('<strong>Agreement for ',$html);
                $this->assertStringContainsString('85mm',$html);
                $this->assertStringContainsString('<div class="agreement-page-break" aria-hidden="true"></div>',$html);
                $this->assertStringContainsString('Content-Security-Policy',$html);
                $this->assertStringNotContainsString('class="toolbar"',$html);
                $this->assertStringNotContainsString('window.print()',$html);
                if ($revoke) $partner->update(['manager_user_id'=>null]);
                return $pdf;
            });
        });

        $this->actingAs($owner)->get($adminUrl)->assertForbidden();
        $this->get($buyerUrl)->assertNotFound();
        $this->actingAs($ordinary)->get($buyerUrl)->assertForbidden();
        $this->actingAs($admin)->get($adminUrl)->assertOk()
            ->assertHeader('content-type','application/pdf')
            ->assertHeader('content-disposition','attachment; filename="AGR-TEST-PDF-draft.pdf"')
            ->assertContent($pdf);
        $this->post($change,['action'=>'publish','revision'=>1,'reviewed'=>true,'reason'=>'Reviewed terms'])->assertRedirect();
        $a->refresh();
        $this->actingAs($owner)->get('/account/dashboard')->assertOk()->assertSee($buyerUrl);
        $this->get('/account/agreements')->assertOk()->assertSee($buyerUrl);
        $this->get($buyerUrl)->assertOk()->assertHeader('content-type','application/pdf')
            ->assertHeader('content-disposition','attachment; filename="AGR-TEST-PDF.pdf"')->assertContent($pdf);
        $this->actingAs($other)->get($buyerUrl)->assertNotFound();

        $this->actingAs($admin)->post($change,['action'=>'deactivate','revision'=>$a->revision,'reviewed'=>true,'reason'=>'Hold'])->assertRedirect();
        $a->refresh();
        $this->actingAs($owner)->get($buyerUrl)->assertNotFound();
        $this->get('/account/dashboard')->assertOk()->assertDontSee($buyerUrl);
        $this->actingAs($admin)->post($change,['action'=>'activate','revision'=>$a->revision,'reviewed'=>true,'reason'=>'Resume'])->assertRedirect();
        $a->refresh();

        // Even if access is revoked while the PDF engine is running, do not send it.
        $revoke=true;
        $this->actingAs($owner)->get($buyerUrl)->assertNotFound();
        $this->assertSame(3,$renders);
        $partner->update(['manager_user_id'=>$owner->id]);
        $a->refresh();
        $this->actingAs($admin)->post($change,['action'=>'delete','revision'=>$a->revision,'reviewed'=>true,'reason'=>'Remove'])->assertRedirect();
        $this->get($adminUrl)->assertNotFound();
        $this->actingAs($owner)->get($buyerUrl)->assertNotFound();
    }
}
