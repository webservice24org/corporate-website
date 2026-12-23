<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BlockDefaultTiptapUpload
{
    public function handle(Request $request, Closure $next): Response
    {
        // Independent of the package's route registration or auth defaults.
        // The CMS uses its own permission-checked permanent media uploader.
        if ($request->is('tiptap-editor/media','tiptap-editor/media/*') || $request->routeIs('tiptap-editor.media*')) {
            abort(404);
        }
        return $next($request);
    }
}
