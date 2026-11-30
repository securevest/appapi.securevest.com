<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillPayment;
use App\Models\BillPlan;
use App\Models\BillProvider;
use App\Services\ActivityLogger;
use App\Services\Bills\BillSettings;
use App\Services\Bills\DataPlanService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Finance and super admin: the bill catalog.
 *
 *   GET    admin/bill-providers                 every provider with all its plans (active or not)
 *   GET    admin/bill-providers/data-plans      the live data plans: MostCheapest's cost and our price
 *   POST   admin/bill-providers                 {category, name, code, external_reference, ...}
 *   PUT    admin/bill-providers/{provider}
 *   DELETE admin/bill-providers/{provider}      only if no bill was ever paid with it; otherwise switch it off
 *   POST   admin/bill-providers/{provider}/plans   cable packages
 *   PUT    admin/bill-plans/{plan}
 *   DELETE admin/bill-plans/{plan}
 *
 * external_reference holds what MostCheapest / DataStation need:
 *   airtime      {"network_id": 1}           (DataStation: MTN 1, GLO 2, 9MOBILE 3, AIRTEL 4)
 *   data         {"network": "MTN"}
 *   electricity  {"disco_id": 1, "disco_name": "ikeja-electric"}
 *   cable        {"cablename": "DSTV"}       and on each package {"cableplan_id": 7}
 */
class AdminBillProvidersController extends Controller
{
    private const REFERENCE_KEYS = [
        'airtime' => ['network_id'],
        'data' => ['network'],
        'electricity' => ['disco_id', 'disco_name'],
        'cable' => ['cablename'],
    ];

    public function index()
    {
        $providers = BillProvider::orderBy('category')->orderBy('sort_order')->orderBy('name')->get();

        $plans = BillPlan::whereIn('bill_provider_id', $providers->pluck('id'))
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get()
            ->groupBy('bill_provider_id');

        return response()->json([
            'providers' => $providers->map(fn (BillProvider $p) => $p->toArray() + [
                'all_plans' => ($plans[$p->id] ?? collect())->values(),
            ])->values(),
            'markup' => app(BillSettings::class)->dataMarkup(),
        ]);
    }

    public function dataPlans(Request $request, DataPlanService $plans)
    {
        $data = $request->validate(['network' => ['nullable', 'string', 'max:20']]);

        return response()->json([
            'markup' => app(BillSettings::class)->dataMarkup(),
            'plans' => array_map(fn ($p) => Arr::only($p, ['id', 'name', 'network', 'category', 'validity', 'cost_price', 'price']), $plans->all($data['network'] ?? null)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(BillPayment::TYPES)],
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9\-]+$/', 'unique:bill_providers,code'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'external_reference' => ['required', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ], ['code.regex' => 'Use lowercase letters, numbers and dashes only.']);

        $data['external_reference'] = $this->reference($data['category'], $data['external_reference']);

        $provider = BillProvider::create($data);

        $this->log($request, 'bill_provider_created', "created provider '{$provider->name}' ({$provider->category})", ['provider_id' => $provider->id, 'values' => $data]);

        return response()->json(['message' => 'Provider added.', 'provider' => $provider], 201);
    }

    public function update(Request $request, BillProvider $provider)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'external_reference' => ['sometimes', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ]);

        if (array_key_exists('external_reference', $data)) {
            $data['external_reference'] = $this->reference($provider->category, $data['external_reference']);
        }

        $before = $provider->only(array_keys($data));
        $provider->update($data);

        $this->log($request, 'bill_provider_updated', "updated provider '{$provider->name}'", ['provider_id' => $provider->id, 'before' => $before, 'after' => $data]);

        return response()->json(['message' => 'Provider saved.', 'provider' => $provider->fresh()]);
    }

    public function destroy(Request $request, BillProvider $provider)
    {
        if (BillPayment::where('bill_provider_id', $provider->id)->orWhere(fn ($q) => $q->where('type', $provider->category)->where('provider', $provider->code))->exists()) {
            throw ValidationException::withMessages(['provider' => ['Bills have been paid with this provider, so it is kept for the records. Switch it off instead.']]);
        }

        $name = $provider->name;
        $provider->delete();

        $this->log($request, 'bill_provider_deleted', "deleted provider '{$name}'", ['provider_id' => $provider->id]);

        return response()->json(['message' => 'Provider deleted.']);
    }

    public function storePlan(Request $request, BillProvider $provider)
    {
        if ($provider->category !== 'cable') {
            throw ValidationException::withMessages(['provider' => ['Only cable TV has packages here. Data plans come live from MostCheapest.']]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'validity' => ['nullable', 'string', 'max:50'],
            'price' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'cableplan_id' => ['required', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $plan = $provider->plans()->create(Arr::except($data, ['cableplan_id']) + [
            'external_reference' => ['cableplan_id' => $data['cableplan_id']],
        ]);

        $this->log($request, 'bill_plan_created', "added package '{$plan->name}' to {$provider->name} at ₦" . number_format((float) $plan->price, 2), ['plan_id' => $plan->id, 'values' => $data]);

        return response()->json(['message' => 'Package added.', 'plan' => $plan], 201);
    }

    public function updatePlan(Request $request, BillPlan $plan)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'validity' => ['nullable', 'string', 'max:50'],
            'price' => ['sometimes', 'numeric', 'min:1', 'max:1000000'],
            'cableplan_id' => ['sometimes', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ]);

        $before = $plan->only(['name', 'validity', 'price', 'is_active', 'sort_order', 'external_reference']);
        $update = Arr::except($data, ['cableplan_id']);

        if (array_key_exists('cableplan_id', $data)) {
            $update['external_reference'] = array_merge((array) $plan->external_reference, ['cableplan_id' => $data['cableplan_id']]);
        }

        $plan->update($update);

        $this->log($request, 'bill_plan_updated', "updated package '{$plan->name}'", ['plan_id' => $plan->id, 'before' => $before, 'after' => $data]);

        return response()->json(['message' => 'Package saved.', 'plan' => $plan->fresh()]);
    }

    public function destroyPlan(Request $request, BillPlan $plan)
    {
        if (BillPayment::where('type', 'cable')->where('plan_code', (string) ($plan->external_reference['cableplan_id'] ?? ''))->where('plan_name', $plan->name)->exists()) {
            throw ValidationException::withMessages(['plan' => ['This package has been sold, so it is kept for the records. Switch it off instead.']]);
        }

        $name = $plan->name;
        $plan->delete();

        $this->log($request, 'bill_plan_deleted', "deleted package '{$name}'", ['plan_id' => $plan->id]);

        return response()->json(['message' => 'Package deleted.']);
    }

    /** Only the keys each category uses, with sensible types. */
    private function reference(string $category, array $input): array
    {
        $keys = self::REFERENCE_KEYS[$category] ?? [];
        $ref = [];

        foreach ($keys as $key) {
            $value = $input[$key] ?? null;

            if ($value === null || $value === '') {
                throw ValidationException::withMessages(["external_reference.{$key}" => ["Enter the {$this->label($key)}."]]);
            }

            $ref[$key] = in_array($key, ['network_id', 'disco_id'], true) && is_numeric($value) ? (int) $value : trim((string) $value);
        }

        if ($category === 'data') {
            $ref['network'] = DataPlanService::normaliseNetwork($ref['network']);

            if (!in_array($ref['network'], ['MTN', 'GLO', 'AIRTEL', '9MOBILE'], true)) {
                throw ValidationException::withMessages(['external_reference.network' => ['Network must be MTN, GLO, AIRTEL or 9MOBILE.']]);
            }
        }

        return $ref;
    }

    private function label(string $key): string
    {
        return match ($key) {
            'network_id' => 'DataStation network ID',
            'network' => 'network',
            'disco_id' => 'MostCheapest disco ID',
            'disco_name' => 'disco name used for meter checks',
            'cablename' => 'MostCheapest cable name',
            default => $key,
        };
    }

    private function log(Request $request, string $action, string $what, array $metadata): void
    {
        ActivityLogger::log(
            userId: null,
            action: $action,
            description: "Admin {$request->user()->email} {$what}",
            request: $request,
            metadata: $metadata,
        );
    }
}
