<?php

namespace App\Http\Controllers;

use App\Models\PromoBanner;

/** GET promos: the banners for the home screen carousel. */
class PromoController extends Controller
{
    public function index()
    {
        return response()->json([
            'promos' => PromoBanner::live()->limit(10)->get()->map(fn (PromoBanner $p) => [
                'id' => $p->id,
                'title' => $p->title,
                'body' => $p->body,
                'icon' => $p->icon,
                'tint' => $p->tint,
                'action' => $p->action,
                'url' => $p->action === 'link' ? $p->url : null,
                'button_label' => $p->button_label,
            ]),
        ]);
    }
}
