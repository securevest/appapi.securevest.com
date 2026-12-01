<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PromoBanner;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Home screen banners. Super admins manage them; customers see the live ones
 * within a minute or so (no caching).
 *
 *   GET    admin/promo-banners          all banners, plus the choices for the form
 *   POST   admin/promo-banners          create
 *   PUT    admin/promo-banners/{id}     update
 *   DELETE admin/promo-banners/{id}     delete
 */
class AdminPromoBannersController extends Controller
{
    public function index()
    {
        return response()->json([
            'banners' => PromoBanner::with('updatedBy:id,name')->orderBy('sort_order')->orderBy('id')->get(),
            'actions' => collect(PromoBanner::ACTIONS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'icons' => PromoBanner::ICONS,
            'tints' => PromoBanner::TINTS,
        ]);
    }

    public function store(Request $request)
    {
        $banner = PromoBanner::create($this->validated($request) + ['updated_by_admin_id' => $request->user()->id]);

        return response()->json(['message' => 'Banner added.', 'banner' => $banner], 201);
    }

    public function update(Request $request, PromoBanner $banner)
    {
        $banner->update($this->validated($request) + ['updated_by_admin_id' => $request->user()->id]);

        return response()->json(['message' => 'Banner saved.', 'banner' => $banner->fresh()]);
    }

    public function destroy(PromoBanner $banner)
    {
        $banner->delete();

        return response()->json(['message' => 'Banner deleted.']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:60'],
            'body' => ['required', 'string', 'max:140'],
            'icon' => ['required', Rule::in(PromoBanner::ICONS)],
            'tint' => ['required', Rule::in(PromoBanner::TINTS)],
            'action' => ['required', Rule::in(array_keys(PromoBanner::ACTIONS))],
            'url' => ['nullable', 'required_if:action,link', 'url:https', 'max:255'],
            'button_label' => ['nullable', 'string', 'max:20'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
        ], [
            'url.url' => 'Use a full https:// link.',
            'url.required_if' => 'Add the link to open.',
        ]);

        if (!empty($data['starts_at']) && !empty($data['ends_at']) && strtotime($data['ends_at']) <= strtotime($data['starts_at'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ends_at' => ['The end must be after the start.']]);
        }

        $data['button_label'] = trim((string) ($data['button_label'] ?? '')) ?: 'Go';
        $data['sort_order'] = $data['sort_order'] ?? 0;
        if ($data['action'] !== 'link') {
            $data['url'] = null;
        }

        return $data;
    }
}
