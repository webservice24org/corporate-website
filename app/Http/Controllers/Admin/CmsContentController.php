<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CmsContent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use MicroWeb\TiptapEditor\Services\EditorHtmlSanitizer;

final class CmsContentController extends Controller
{
    private function kind(string $kind): string
    {
        abort_unless(in_array($kind,['blogs','events'],true),404);
        return $kind;
    }

    private function find(string $kind, int $id): CmsContent
    {
        return CmsContent::query()->where('kind',$kind)->findOrFail($id);
    }

    private function access(string $kind,string $action): void
    {
        $this->kind($kind);
        Gate::authorize($kind.'.view');
        Gate::authorize($kind.'.'.$action);
    }

    private function publishedAccess(string $kind, CmsContent $post): void
    {
        if ($post->status==='published') Gate::authorize($kind.'.publish');
    }

    public function index(Request $request,string $kind)
    {
        $this->access($kind,'view');
        $filters=$request->validate(['q'=>'nullable|string|max:100','status'=>'nullable|in:draft,published']);
        $query=CmsContent::query()->where('kind',$kind)
            ->when(!empty($filters['q']),fn($q)=>$q->where('title','like','%'.$filters['q'].'%'))
            ->when(!empty($filters['status']),fn($q)=>$q->where('status',$filters['status']));
        return Inertia::render('Admin/Content/Index',[
            'kind'=>$kind,'filters'=>$filters,
            'posts'=>$query->latest('id')->paginate(20)->withQueryString()->through(fn($p)=>[
                ...$p->card(),'status'=>$p->status,'publish_date'=>CmsContent::local($p->published_at),
                'scheduled'=>$p->status==='published' && $p->published_at && $p->published_at>now('UTC')->format('Y-m-d H:i:s'),
            ]),
        ]);
    }

    public function create(string $kind)
    {
        $this->access($kind,'create');
        return Inertia::render('Admin/Content/Edit',['kind'=>$kind,'post'=>null,'timezone'=>CmsContent::timezone()]);
    }

    public function edit(string $kind,int $id)
    {
        $this->access($kind,'edit');
        $post=$this->find($kind,$id);
        $this->publishedAccess($kind,$post);
        return Inertia::render('Admin/Content/Edit',['kind'=>$kind,'timezone'=>CmsContent::timezone(),'post'=>[
            'id'=>$post->id,'title'=>$post->title,'slug'=>$post->slug,'description'=>$post->description ?? '',
            'excerpt'=>$post->excerpt,'featured_image'=>$post->featured_image?'/storage/'.$post->featured_image:null,
            'featured_alt'=>$post->featured_alt,'status'=>$post->status,
            'scheduled'=>$post->status==='published' && $post->published_at && $post->published_at>now('UTC')->format('Y-m-d H:i:s'),
            'published_at'=>CmsContent::local($post->published_at,'Y-m-d\TH:i'),
            'event_start'=>CmsContent::local($post->event_start,'Y-m-d\TH:i'),
            'event_end'=>CmsContent::local($post->event_end,'Y-m-d\TH:i'),'venue'=>$post->venue,
        ]]);
    }

    public function store(Request $request,string $kind)
    {
        $this->access($kind,'create');
        $post=new CmsContent(['kind'=>$kind,'created_by'=>$request->user()->id]);
        $this->save($request,$kind,$post);
        return $request->user()->can($kind.'.edit') ? redirect('/admin/'.$kind.'/'.$post->id.'/edit')->with('success','Content saved.') : redirect('/admin/'.$kind)->with('success','Content saved.');
    }

    public function update(Request $request,string $kind,int $id)
    {
        $this->access($kind,'edit');
        $post=$this->find($kind,$id);
        $this->publishedAccess($kind,$post);
        $this->save($request,$kind,$post);
        return back()->with('success','Content updated.');
    }

    private function utc(?string $value): ?string
    {
        return $value ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i',$value,CmsContent::timezone())->utc()->format('Y-m-d H:i:s') : null;
    }

    private function save(Request $request,string $kind,CmsContent $post): void
    {
        $request->validate(['title'=>'required|string|max:200','slug'=>'nullable|string|max:180']);
        $slug=Str::slug($request->input('slug') ?: $request->input('title'));
        if (!$request->filled('slug')) $slug=rtrim(substr($slug,0,180),'-');
        if (!$slug) $slug=Str::lower('post-'.Str::random(12));
        $request->merge(['slug'=>$slug]);
        $data=$request->validate([
            'title'=>'required|string|max:200','slug'=>['required','string','max:180','regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',Rule::unique('cms_content','slug')->where('kind',$kind)->ignore($post->id)],
            'description'=>'nullable|string|max:500000','excerpt'=>'nullable|string|max:500','featured_alt'=>'nullable|string|max:200',
            'featured_image'=>'nullable|file|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=6000,max_height=6000','remove_image'=>'nullable|boolean',
            'status'=>'required|in:draft,published','published_at'=>'nullable|date_format:Y-m-d\TH:i',
            'event_start'=>[$kind==='events'?'required_if:status,published':'nullable','nullable','date_format:Y-m-d\TH:i'],
            'event_end'=>'nullable|date_format:Y-m-d\TH:i|after_or_equal:event_start','venue'=>'nullable|string|max:255',
        ]);
        if ($data['status']==='published') Gate::authorize($kind.'.publish');
        $html=app(EditorHtmlSanitizer::class)->sanitize($data['description'] ?? '');
        if ($data['status']==='published' && trim(str_replace(chr(194).chr(160),' ',html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8')))==='' && !preg_match('/<(?:img|video|iframe)\b/i',$html))
            throw ValidationException::withMessages(['description'=>'Add a description before publishing.']);
        $old=$post->featured_image;
        $newPath=null;
        if ($request->hasFile('featured_image')) {
            $newPath=$request->file('featured_image')->store('cms-content/featured','public');
            if (!$newPath) throw ValidationException::withMessages(['featured_image'=>'Could not store the image.']);
        }
        try {
            $post->fill([
                'title'=>$data['title'],'slug'=>$data['slug'],'description'=>$html,'excerpt'=>$data['excerpt']??null,
                'featured_alt'=>$data['featured_alt']??null,'featured_image'=>$newPath ?: (!empty($data['remove_image'])?null:$old),
                'status'=>$data['status'],'published_at'=>$data['status']==='published' ? ($this->utc($data['published_at']??null) ?: now('UTC')->format('Y-m-d H:i:s')) : null,
                'event_start'=>$kind==='events'?$this->utc($data['event_start']??null):null,'event_end'=>$kind==='events'?$this->utc($data['event_end']??null):null,
                'venue'=>$kind==='events'?($data['venue']??null):null,'updated_by'=>$request->user()->id,
            ])->save();
        } catch (\Throwable $e) {
            if ($newPath) Storage::disk('public')->delete($newPath);
            throw $e;
        }
    }

    public function destroy(string $kind,int $id)
    {
        $this->access($kind,'delete');
        $post=$this->find($kind,$id);
        $this->publishedAccess($kind,$post);
        $post->delete();
        // Retain old public media: other builder sections may link to it.
        return redirect('/admin/'.$kind)->with('success','Content deleted.');
    }

    public function upload(Request $request,string $kind)
    {
        $this->kind($kind);
        Gate::authorize($kind.'.view');
        abort_unless($request->user()->can($kind.'.create') || $request->user()->can($kind.'.edit'),403);
        $request->validate(['image'=>'required|file|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=6000,max_height=6000']);
        $path=$request->file('image')->store('cms-content/editor','public');
        abort_unless($path,500,'Image storage failed.');
        return response()->json(['url'=>'/storage/'.$path,'path'=>$path,'temporary'=>false],201);
    }
}
