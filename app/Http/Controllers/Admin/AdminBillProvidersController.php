<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillPlan;
use App\Models\BillProvider;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

class AdminBillProvidersController extends Controller
{
    public function index()
    {
        $providers = BillProvider::with('plans')->orderBy('category')->orderBy('sort_order')->get();
        return response()->json(['providers' => $providers]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'category' => ['required', 'in:airtime,data,electricity,cable'],
            'name' => ['required', 'string'],
            'code' => ['required', 'string', 'unique:bill_providers,code'],
            'logo_url' => ['nullable', 'string'],
            'meta' => ['nullable', 'array'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $provider = BillProvider::create($data);

        ActivityLogger::log(
            userId: null,
            action: 'bill_provider_created',
            description: "Admin {$request->user()->email} created provider '{$provider->name}'",
            request: $request,
            metadata: ['provider_id' => $provider->id],
        );

        return response()->json(['provider' => $provider], 201);
    }

    public function update(Request $request, BillProvider $provider)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string'],
            'logo_url' => ['nullable', 'string'],
            'meta' => ['nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
        ]);

        $provider->update($data);

        ActivityLogger::log(
            userId: null,
            action: 'bill_provider_updated',
            description: "Admin {$request->user()->email} updated provider '{$provider->name}'",
            request: $request,
            metadata: ['provider_id' => $provider->id, 'changes' => $data],
        );

        return response()->json(['provider' => $provider->fresh()]);
    }

    public function destroy(Request $request, BillProvider $provider)
    {
        $name = $provider->name;
        $provider->delete();

        ActivityLogger::log(
            userId: null,
            action: 'bill_provider_deleted',
            description: "Admin {$request->user()->email} deleted provider '{$name}'",
            request: $request,
        );

        return response()->json(['message' => 'Provider deleted.']);
    }

    public function storePlan(Request $request, BillProvider $provider)
    {
        $data = $request->validate([
            'name' => ['required', 'string'],
            'validity' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $plan = $provider->plans()->create($data);

        return response()->json(['plan' => $plan], 201);
    }

    public function updatePlan(Request $request, BillPlan $plan)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string'],
            'validity' => ['nullable', 'string'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
        ]);

        $plan->update($data);

        return response()->json(['plan' => $plan->fresh()]);
    }

    public function destroyPlan(BillPlan $plan)
    {
        $plan->delete();
        return response()->json(['message' => 'Plan deleted.']);
    }
}