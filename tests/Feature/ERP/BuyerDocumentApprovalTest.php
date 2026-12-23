<?php

namespace Tests\Feature\ERP;

use App\Models\{Company, Dealer, DealerApplication, Depot, DepotApplication, District, Division, Upazila, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class BuyerDocumentApprovalTest extends TestCase
{
    use RefreshDatabase;

    public static function partners(): array
    {
        return [['depot'], ['dealer']];
    }

    #[DataProvider('partners')]
    public function test_document_must_be_approved_and_preserves_history(string $type): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $owner->assignRole(Role::findOrCreate($type, 'web'));
        $other = User::factory()->create();
        $other->assignRole(Role::findOrCreate($type, 'web'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin','web'));
        $company = Company::create(['name'=>'Buyer test', 'code'=>'BUYER-DOC', 'timezone'=>'Asia/Dhaka','currency_code'=>'BDT','status'=>'active']);
        $division = Division::create(['name'=>'Division','is_active'=>true]);
        $district = District::create(['division_id'=>$division->id,'name'=>'District','is_active'=>true]);
        $upazila = Upazila::create(['district_id'=>$district->id,'name'=>'Upazila','is_active'=>true]);
        $depot = Depot::create(['company_id'=>$company->id,'division_id'=>$division->id,'district_id'=>$district->id,'name'=>'Depot','manager_user_id'=>$type==='depot'?$owner->id:null,'is_active'=>true]);
        $application = ['company_id'=>$company->id,'depot_id'=>$depot->id,'business_name'=>'Business','proprietor_name'=>'Buyer','phone'=>'01700000000','business_address'=>'Address','status'=>'approved'];
        DepotApplication::withoutEvents(fn()=>DepotApplication::create($application));
        $partner=$depot;
        if ($type==='dealer') {
            $partner=Dealer::create(['company_id'=>$company->id,'depot_id'=>$depot->id,'upazila_id'=>$upazila->id,'business_name'=>'Dealer','manager_user_id'=>$owner->id,'is_active'=>true]);
            DealerApplication::withoutEvents(fn()=>DealerApplication::create([...$application,'dealer_id'=>$partner->id,'upazila_id'=>$upazila->id,'public_token'=>(string)Str::uuid()]));
        }

        Storage::disk('local')->put('fixture/old.pdf','fixture');
        $old=$partner->documents()->create(['document_type'=>'trade_license','disk'=>'local','file_path'=>'fixture/old.pdf','original_name'=>'old.pdf','version'=>1,'is_current'=>true]);
        $base='/account/dashboard/partner/'.$type.'/'.$partner->id.'/documents';
        $this->actingAs($owner)->get('/account/dashboard')->assertOk()->assertSee('Upload / Replace Document');
        $this->post($base,['document_type'=>'trade_license','title'=>'New licence','notes'=>'Renewed','file'=>UploadedFile::fake()->create('renewed.pdf',12,'application/pdf')])->assertRedirect();
        $request=DB::table('buyer_change_requests')->first();
        $this->assertSame('pending',$request->status);
        $this->assertSame(1,$partner->documents()->count());
        $this->assertTrue($old->fresh()->is_current);
        $this->actingAs($other)->get($base.'/'.$old->id)->assertNotFound();
        $this->post('/erp/buyer-approvals/'.$request->id,['decision'=>'approved','note'=>'Unauthorized'])->assertForbidden();

        $this->actingAs($admin)->get('/erp/buyer-approvals?type='.$type.'&target_id='.$partner->id)
            ->assertOk()->assertSee('New licence')->assertSee('Renewed');
        $this->post('/erp/buyer-approvals/'.$request->id,['decision'=>'approved','note'=>'Verified'])->assertRedirect();
        $this->assertFalse($old->fresh()->is_current);
        $current=$partner->documents()->where('document_type','trade_license')->where('is_current',true)->sole();
        $this->assertSame(2,$current->version);
        $this->assertSame('Renewed',$current->notes);
        Storage::disk('local')->assertExists([$current->file_path,'fixture/old.pdf']);
        $this->actingAs($owner)->get($base.'/'.$current->id)->assertOk();
        $this->post($base,['document_type'=>'trade_license','file'=>UploadedFile::fake()->create('reject.pdf',12,'application/pdf')])->assertRedirect();
        $rejected=DB::table('buyer_change_requests')->latest('id')->first();
        $this->actingAs($admin)->post('/erp/buyer-approvals/'.$rejected->id,['decision'=>'rejected','note'=>'Wrong file'])->assertRedirect();
        $this->assertTrue($current->fresh()->is_current);
        $this->assertSame(2,$partner->documents()->count());
    }
}
