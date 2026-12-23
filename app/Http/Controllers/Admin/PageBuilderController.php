<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Models\PageSection;
use App\Services\PageBuilder\ProductCatalog;
use App\Services\PageBuilder\CmsContentLibrary;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PageBuilderController extends Controller
{
    public function __construct(private readonly ProductCatalog $catalog) {}

    public function productOptions(Request $request)
    {
        return response()->json(
            $this->catalog->lookup($request->user(), $request->all()),
            200,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    public function edit(Request $request, Page $page): Response
    {
        $page->load([
            'sections' => fn ($query) => $query->orderBy('sort_order'),
        ]);

        $user = $request->user();
        foreach ($page->sections as $section) {
            if ($section->type === 'products') {
                $section->settings = $this->catalog->canEdit($user, $section->settings ?? [])
                    ? $this->catalog->withDetailDefaults($section->settings ?? [])
                    : ['restricted' => true];
            }
        }

        return Inertia::render('Admin/Pages/Builder', [
            'cmsContentFeed' => app(CmsContentLibrary::class)->feed(),
            'canUseProducts' => $user->can('page-builder.edit') && $user->can('erp.products.view'),
            'productCompanies' => $this->catalog->companies($user),
            'page' => $page,
        ]);
    }

    public function storeSection(Request $request, Page $page)
    {
        $validated = $request->validate([
            'type' => [
                'required',
                'string',
            ],

            'variant' => [
                'required',
                'string',
                'max:100',
            ],

            'settings' => [
                'required',
                'array',
            ],
        ]);

        if ($validated['type'] === 'products') {
            $validated['settings'] = $this->catalog->validateSettings(
                $request->user(), $validated['variant'], $validated['settings']
            );
        }

        if (in_array($validated['type'],CmsContentLibrary::TYPES,true)) {
            $validated['settings']=app(CmsContentLibrary::class)->validateSettings($validated['type'],$validated['variant'],$validated['settings']);
        }

        $nextOrder =
            ($page->sections()->max('sort_order') ?? 0) + 1;

        $section = $page->sections()->create([
            'type' => $validated['type'],
            'name' => ucfirst($validated['type']),
            'variant' => $validated['variant'],
            'settings' => $validated['settings'],
            'sort_order' => $nextOrder,
            'is_active' => true,
        ]);

        if (! $section instanceof PageSection) {
            throw new \LogicException('Expected a PageSection after creation.');
        }

        return back()->with(
            'success',
            "{$section->name} section inserted successfully.",
        );
    }

    public function updateSection(
        Request $request,
        Page $page,
        PageSection $section,
    ) {
        $this->ensureSectionBelongsToPage(
            $page,
            $section,
        );

        $validated = $request->validate([
            'name' => [
                'nullable',
                'string',
                'max:255',
            ],

            'variant' => [
                'required',
                'string',
                'max:100',
            ],

            'settings' => [
                'required',
                'array',
            ],

            'is_active' => [
                'required',
                'boolean',
            ],
        ]);

        if ($section->type === 'products') {
            abort_unless($this->catalog->canEdit($request->user(), $section->settings ?? []), 403);
            $validated['settings'] = $this->catalog->validateSettings(
                $request->user(), $validated['variant'], $validated['settings']
            );
        }

        if (in_array($section->type,CmsContentLibrary::TYPES,true)) {
            $validated['settings']=app(CmsContentLibrary::class)->validateSettings($section->type,$validated['variant'],$validated['settings']);
        }

        $section->update($validated);

        return back()->with(
            'success',
            'Section updated successfully.',
        );
    }

    public function duplicateSection(
        Request $request,
        Page $page,
        PageSection $section,
    ) {
        $this->ensureSectionBelongsToPage(
            $page,
            $section,
        );

        if ($section->type === 'products') {
            abort_unless($this->catalog->canEdit($request->user(), $section->settings ?? []), 403);
        }

        $sectionsAfter = $page->sections()
            ->where(
                'sort_order',
                '>',
                $section->sort_order,
            )
            ->orderByDesc('sort_order')
            ->get();

        foreach ($sectionsAfter as $item) {
            $item->increment('sort_order');
        }

        $copy = $section->replicate();

        $copy->page_id = $page->id;

        $copy->name = $section->name
            ? $section->name.' Copy'
            : ucfirst($section->type).' Copy';

        $copy->sort_order =
            $section->sort_order + 1;

        $copy->save();

        return back()->with(
            'success',
            'Section duplicated successfully.',
        );
    }

    public function moveSectionUp(
        Page $page,
        PageSection $section,
    ) {
        $this->ensureSectionBelongsToPage(
            $page,
            $section,
        );

        $previous = $page->sections()
            ->where(
                'sort_order',
                '<',
                $section->sort_order,
            )
            ->orderByDesc('sort_order')
            ->first();

        if (! $previous instanceof PageSection) {
            return back();
        }

        $currentOrder = $section->sort_order;

        $section->update([
            'sort_order' => $previous->sort_order,
        ]);

        $previous->update([
            'sort_order' => $currentOrder,
        ]);

        return back()->with(
            'success',
            'Section moved up.',
        );
    }

    public function moveSectionDown(
        Page $page,
        PageSection $section,
    ) {
        $this->ensureSectionBelongsToPage(
            $page,
            $section,
        );

        $next = $page->sections()
            ->where(
                'sort_order',
                '>',
                $section->sort_order,
            )
            ->orderBy('sort_order')
            ->first();

        if (! $next instanceof PageSection) {
            return back();
        }

        $currentOrder = $section->sort_order;

        $section->update([
            'sort_order' => $next->sort_order,
        ]);

        $next->update([
            'sort_order' => $currentOrder,
        ]);

        return back()->with(
            'success',
            'Section moved down.',
        );
    }

    public function destroySection(
        Page $page,
        PageSection $section,
    ) {
        $this->ensureSectionBelongsToPage(
            $page,
            $section,
        );

        if ($section->type === 'products') {
            abort_unless($this->catalog->canEdit(request()->user(), $section->settings ?? []), 403);
        }

        $section->delete();

        $this->normalizeSortOrder($page);

        return back()->with(
            'success',
            'Section deleted successfully.',
        );
    }

    private function ensureSectionBelongsToPage(
        Page $page,
        PageSection $section,
    ): void {
        abort_unless(
            $section->page_id === $page->id,
            404,
        );
    }

    public function reorderSections(
        Request $request,
        Page $page,
    ) {
        $validated = $request->validate([
            'section_ids' => [
                'required',
                'array',
            ],

            'section_ids.*' => [
                'required',
                'integer',
                'distinct',
            ],
        ]);

        $sectionIds = collect(
            $validated['section_ids'],
        )->map(fn ($id) => (int) $id);

        $pageSectionIds = $page->sections()
            ->pluck('id');

        /*
         * Make sure the request contains exactly
         * the sections belonging to this page.
         */
        abort_unless(
            $sectionIds->count() ===
            $pageSectionIds->count() &&
            $sectionIds->sort()->values()->all() ===
            $pageSectionIds->sort()->values()->all(),
            422,
        );

        foreach (
            $sectionIds->values() as $index => $sectionId
        ) {
            PageSection::where('id', $sectionId)
                ->where('page_id', $page->id)
                ->update([
                    'sort_order' => $index + 1,
                ]);
        }

        return back()->with(
            'success',
            'Section order updated.',
        );
    }

    public function uploadImage(Request $request)
    {
        $validated = $request->validate([
            'image' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
            ],
        ]);

        $path = $validated['image']->store(
            'page-builder',
            'public',
        );

        return response()->json([
            'url' => asset('storage/'.$path),
            'path' => $path,
        ]);
    }

    private function normalizeSortOrder(Page $page): void
    {
        $page->sections()
            ->orderBy('sort_order')
            ->get()
            ->each(function ($section, int $index): void {
                if (! $section instanceof PageSection) {
                    throw new \LogicException('Expected a PageSection when normalizing order.');
                }

                $section->update([
                    'sort_order' => $index + 1,
                ]);
            });
    }
}
