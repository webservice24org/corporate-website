<?php
namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\CmsContent;
use Inertia\Inertia;
use MicroWeb\TiptapEditor\Services\EditorHtmlSanitizer;

final class CmsContentController extends Controller
{
    public function index(string $kind)
    {
        abort_unless(in_array($kind,['blogs','events'],true),404);
        $posts=CmsContent::query()->publiclyVisible()->where('kind',$kind)
            ->when($kind==='events',fn($q)=>$q->orderByDesc('event_start'),fn($q)=>$q->orderByDesc('published_at'))
            ->orderByDesc('id')->paginate(12)->through(fn($post)=>$post->card());
        return Inertia::render('Frontend/Content/Index',['kind'=>$kind,'posts'=>$posts,'timezone'=>CmsContent::timezone()]);
    }

    public function show(string $kind,string $slug)
    {
        abort_unless(in_array($kind,['blogs','events'],true),404);
        $post=CmsContent::query()->publiclyVisible()->where('kind',$kind)->where('slug',$slug)->firstOrFail();
        return Inertia::render('Frontend/Content/Show',['kind'=>$kind,'post'=>[
            ...$post->card(),'description'=>app(EditorHtmlSanitizer::class)->sanitize($post->description ?? ''),
        ],'timezone'=>CmsContent::timezone()]);
    }
}
