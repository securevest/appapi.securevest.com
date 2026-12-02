<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillSetting;
use App\Models\CardSetting;
use App\Models\FxSetting;
use App\Models\ReferralSetting;
use App\Models\SavingsSetting;
use App\Models\SettingChange;
use App\Models\TierLimitSetting;
use App\Models\TransferSetting;
use App\Services\Bills\BillSettings;
use App\Services\CardSettingsService;
use App\Services\FxSettings;
use App\Services\ReferralSettingsService;
use App\Services\SavingsSettingsService;
use App\Services\TierLimits;
use App\Services\TransferSettings;
use App\Support\SettingRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 *   GET admin/settings                  every editable setting, its range, recent changes
 *   PUT admin/settings/{group}/{key}    {value, reason}
 *   POST admin/settings/fx/confirm-rates {reason}   today's dollar rates are unchanged: restart the clock
 * Finance and super admin only. Every change is kept in setting_changes.
 * Groups: savings, transfers, fx, cards, referrals, limits (tier limits), bills.
 */
class AdminSettingsController extends Controller
{
    private const MODELS = [
        'savings' => SavingsSetting::class,
        'transfers' => TransferSetting::class,
        'fx' => FxSetting::class,
        'cards' => CardSetting::class,
        'referrals' => ReferralSetting::class,
        'limits' => TierLimitSetting::class,
        'bills' => BillSetting::class,
    ];

    /** Groups whose rows are created by their migration and have updated_by_admin_id. */
    private const FIXED_ROW_GROUPS = ['transfers', 'fx', 'limits', 'bills'];

    public function index()
    {
        $groups = [];

        foreach (SettingRules::all() as $group => $rules) {
            $model = self::MODELS[$group];
            $rows = $model::query()->whereIn('key', array_keys($rules))->get()->keyBy('key');

            $groups[$group] = collect($rules)->map(function (array $rule, string $key) use ($rows) {
                $row = $rows->get($key);

                return ['key' => $key] + $rule + [
                    'value' => $row ? (float) $row->value : null,
                    'updated_at' => $row?->updated_at,
                ];
            })->values();
        }

        return response()->json([
            'groups' => $groups,
            'changes' => SettingChange::orderByDesc('id')->limit(100)->get(),
        ]);
    }

    public function update(Request $request, string $group, string $key)
    {
        $rule = SettingRules::find($group, $key);

        if (!$rule) {
            abort(404);
        }

        $data = $request->validate([
            'value' => [
                'required', 'numeric',
                $rule['integer'] ? 'integer' : 'decimal:0,2',
                'min:' . $rule['min'], 'max:' . $rule['max'],
            ],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $new = round((float) $data['value'], 2);
        $stored = $rule['integer'] ? (string) (int) $new : number_format($new, 2, '.', '');
        $admin = $request->user();
        $model = self::MODELS[$group];
        $fixedRows = in_array($group, self::FIXED_ROW_GROUPS, true);
        $adminColumn = $fixedRows ? 'updated_by_admin_id' : 'updated_by';

        $old = DB::transaction(function () use ($model, $group, $key, $rule, $new, $stored, $admin, $adminColumn, $fixedRows, $data, $request) {
            $row = $model::where('key', $key)->lockForUpdate()->first();
            $old = $row ? round((float) $row->value, 2) : null;

            if ($old !== null && $old === $new) {
                throw ValidationException::withMessages(['value' => ['That is already the current value.']]);
            }

            if ($group === 'fx') {
                $this->assertRatesInOrder($key, $new);
            }

            if ($group === 'limits') {
                $this->assertLimitsInOrder($key, $new);
            }

            if ($row) {
                $row->forceFill(['value' => $stored, $adminColumn => $admin->id])->save();
            } elseif ($fixedRows) {
                abort(404); // these rows always exist (created by their migration)
            } else {
                $model::create(['key' => $key, 'value' => $stored, 'description' => $rule['description'], 'updated_by' => $admin->id]);
            }

            SettingChange::create([
                'group' => $group,
                'key' => $key,
                'old_value' => $old,
                'new_value' => $new,
                'reason' => trim($data['reason']),
                'admin_id' => $admin->id,
                'admin_name' => $admin->name,
                'admin_email' => $admin->email,
                'ip_address' => $request->ip(),
            ]);

            return $old;
        });

        // After the commit, so no request can re-cache the old value.
        match ($group) {
            'savings' => app(SavingsSettingsService::class)->set($key, $stored, $admin->id),
            'cards' => app(CardSettingsService::class)->set($key, $stored, $admin->id),
            'referrals' => app(ReferralSettingsService::class)->set($key, $stored, $admin->id),
            'transfers' => app(TransferSettings::class)->forget(),
            'fx' => app(FxSettings::class)->forget(),
            'limits' => app(TierLimits::class)->forget(),
            'bills' => app(BillSettings::class)->forget(),
        };

        $from = $old === null ? 'not set' : SettingRules::format($old, $rule['unit']);

        return response()->json([
            'message' => "{$rule['label']} changed from {$from} to " . SettingRules::format($new, $rule['unit']) . '.',
            'setting' => ['key' => $key] + $rule + ['value' => $new],
        ]);
    }

    /**
     * Finance confirms that today's buy and sell rates are still right, without
     * changing them. Restarts the clock that pauses conversions when rates are
     * older than the limit (at most 24 hours). Kept in the change history like
     * any other change.
     */
    public function confirmRates(Request $request)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $admin = $request->user();
        $reason = trim($data['reason']);

        [$buy, $sell] = DB::transaction(function () use ($admin, $reason, $request) {
            $rows = FxSetting::whereIn('key', ['usd_buy_rate', 'usd_sell_rate'])->lockForUpdate()->get()->keyBy('key');
            $buyRow = $rows->get('usd_buy_rate');
            $sellRow = $rows->get('usd_sell_rate');

            $buy = round((float) $buyRow?->value, 2);
            $sell = round((float) $sellRow?->value, 2);

            if (!$buyRow || !$sellRow || $buy <= 0 || $sell <= 0) {
                throw ValidationException::withMessages(['reason' => ['Set the buy and sell rates first.']]);
            }

            if ($sell > $buy) {
                throw ValidationException::withMessages(['reason' => ['The sell rate is higher than the buy rate. Fix the rates instead of confirming them.']]);
            }

            $now = now();

            foreach (['usd_buy_rate' => $buyRow, 'usd_sell_rate' => $sellRow] as $key => $row) {
                $row->forceFill(['updated_by_admin_id' => $admin->id, 'updated_at' => $now])->save();

                SettingChange::create([
                    'group' => 'fx',
                    'key' => $key,
                    'old_value' => round((float) $row->value, 2),
                    'new_value' => round((float) $row->value, 2),
                    'reason' => 'Confirmed unchanged: ' . $reason,
                    'admin_id' => $admin->id,
                    'admin_name' => $admin->name,
                    'admin_email' => $admin->email,
                    'ip_address' => $request->ip(),
                ]);
            }

            return [$buy, $sell];
        });

        $fx = app(FxSettings::class);
        $fx->forget();

        return response()->json([
            'message' => "Today's rates confirmed: buy ₦" . number_format($buy, 2) . ', sell ₦' . number_format($sell, 2)
                . '. Conversions are open for the next ' . $fx->maxRateAgeHours() . ' hours.',
        ]);
    }

    /**
     * The sell rate (what a customer gets for $1) must never be above the buy
     * rate (what a customer pays for $1), or converting back and forth would
     * make money out of SecureVest.
     */
    private function assertRatesInOrder(string $key, float $new): void
    {
        if (!in_array($key, ['usd_buy_rate', 'usd_sell_rate'], true)) {
            return;
        }

        $otherKey = $key === 'usd_buy_rate' ? 'usd_sell_rate' : 'usd_buy_rate';
        $other = (float) FxSetting::where('key', $otherKey)->lockForUpdate()->value('value');

        $buy = $key === 'usd_buy_rate' ? $new : $other;
        $sell = $key === 'usd_sell_rate' ? $new : $other;

        if ($sell > $buy) {
            throw ValidationException::withMessages(['value' => [
                'The sell rate (₦' . number_format($sell, 2) . ') cannot be higher than the buy rate (₦' . number_format($buy, 2) . '), or customers could make money converting back and forth.',
            ]]);
        }
    }

    /**
     * A higher tier must never allow less than a lower one: Tier 1 <= Tier 2
     * <= Tier 3, for daily limits and for maximum balances. A Tier 3 maximum
     * balance of 0 means no cap and always passes.
     */
    private function assertLimitsInOrder(string $key, float $new): void
    {
        if (!preg_match('/^tier_([123])_(daily_limit|max_balance)$/', $key, $m)) {
            return;
        }

        $kind = $m[2];
        $values = [];

        foreach ([1, 2, 3] as $tier) {
            $k = "tier_{$tier}_{$kind}";
            $values[$tier] = $k === $key ? $new : (float) TierLimitSetting::where('key', $k)->lockForUpdate()->value('value');
        }

        $uncapped = $kind === 'max_balance' && $values[3] <= 0;
        $label = $kind === 'daily_limit' ? 'daily limit' : 'maximum balance';

        $ordered = $values[1] <= $values[2] && ($uncapped || $values[2] <= $values[3]);

        if (!$ordered) {
            throw ValidationException::withMessages(['value' => [
                "Each tier's {$label} must be at least the one below it. With this change: Tier 1 ₦" . number_format($values[1])
                . ', Tier 2 ₦' . number_format($values[2])
                . ', Tier 3 ' . ($uncapped ? 'no limit' : '₦' . number_format($values[3])) . '.',
            ]]);
        }
    }
}
