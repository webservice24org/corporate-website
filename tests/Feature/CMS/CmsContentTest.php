<?php
namespace Tests\Feature\CMS;

use App\Models\CmsContent;
use App\Models\User;
use App\Services\PageBuilder\CmsContentLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class CmsContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(): User
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('super-admin','web'));
        return $user;
    }

    public function test_drafts_and_scheduled_posts_are_not_public_and_publish_is_permission_checked(): void
    {
        $editor=User::factory()->create();
        $editor->givePermissionTo(Permission::findOrCreate('blogs.view','web'),Permission::findOrCreate('blogs.create','web'));
        $data=['title'=>'Test article','slug'=>'test-article','description'=>'<p>Test body</p>','status'=>'draft'];
        $this->actingAs($editor)->post('/admin/blogs',$data)->assertRedirect();
        $this->get('/content/blogs/test-article')->assertNotFound();
        $this->post('/admin/blogs',[...$data,'slug'=>'blocked','status'=>'published'])->assertForbidden();
        $id=CmsContent::where('slug','test-article')->firstOrFail()->id;
        $this->actingAs($this->admin())->put('/admin/blogs/'.$id,[...$data,'status'=>'published','published_at'=>'2099-01-01T09:00'])->assertRedirect();
        $this->get('/content/blogs/test-article')->assertNotFound();
        $this->assertSame([],app(CmsContentLibrary::class)->feed()['blogs']);
        $this->put('/admin/blogs/'.$id,[...$data,'status'=>'published','published_at'=>'2020-01-01T09:00','description'=>'<p>Safe</p><script>alert(1)</script><img src="/storage/a.png" onerror="alert(2)">'])->assertRedirect();
        $this->get('/content/blogs/test-article')->assertOk();
        $this->assertCount(1,app(CmsContentLibrary::class)->feed()['blogs']);
        $body=CmsContent::findOrFail($id)->description;
        $this->assertStringNotContainsString('<script',strtolower($body));
        $this->assertStringNotContainsString('onerror=',strtolower($body));
        $this->get('/admin/events/'.$id.'/edit')->assertNotFound();
    }

    public function test_event_date_and_certificate_validation(): void
    {
        $this->actingAs($this->admin())->post('/admin/events',['title'=>'Event','description'=>'<p>Details</p>','status'=>'published'])->assertSessionHasErrors('event_start');
        $library=app(CmsContentLibrary::class);
        $settings=$library->validateSettings('certificates','certificates-01',['columns'=>'3','title'=>'Awards','items'=>[['image'=>'https://localhost/storage/page-builder/abc123.webp','caption'=>'Certificate']]]);
        $this->assertSame('/storage/page-builder/abc123.webp',$settings['items'][0]['image']);
        $this->expectException(ValidationException::class);
        $library->validateSettings('certificates','certificates-01',['columns'=>'3','items'=>[['image'=>'https://example.org/evil.svg']]]);
    }

    public function test_default_upload_blocked_and_cms_upload_restricted(): void
    {
        $this->post('/tiptap-editor/media')->assertNotFound();
        $user=User::factory()->create();
        $this->actingAs($user)->post('/admin/blogs/editor-image')->assertForbidden();
        $this->assertSame(0,DB::table('cms_content')->count());
    }
}
