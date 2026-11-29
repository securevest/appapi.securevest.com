<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CardSetting;
use App\Models\ReferralSetting;
use App\Models\SavingsSetting;
use App\Models\SettingChange;
use App\Models\TransferSetting;
use App\Services\CardSettingsService;
use App\Services\ReferralSettingsService;
use App\Services\SavingsSettingsService;
use App\Services\TransferSettings;
use App\Support\SettingRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 *   GET admin/settings                  every editable setting, its range, recent changes
 *   PUT admin/settings/{group}/{key}    {value, reason}
 * Finance and super admin only. Every change is kept in setting_changes.
 */
class AdminSettingsController extends Controller
{
    private const MODELS = [
        'savings' => SavingsSetting::class,
        'transfers' => TransferSetting::class,
        'cards' => CardSetting::class,
        'referrals' => ReferralSetting::class,
    ];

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
        $adminColumn = $group === 'transfers' ? 'updated_by_admin_id' : 'updated_by';

        $old = DB::transaction(function () use ($model, $group, $key, $rule, $new, $stored, $admin, $adminColumn, $data, $request) {
            $row = $model::where('key', $key)->lockForUpdate()->first();
            $old = $row ? round((float) $row->value, 2) : null;

            if ($old !== null && $old === $new) {
                throw ValidationException::withMessages(['value' => ['That is already the current value.']]);
            }

            if ($row) {
                $row->forceFill(['value' => $stored, $adminColumn => $admin->id])->save();
            } elseif ($group === 'transfers') {
                abort(404); // transfer rows always exist (created by their migration)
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
        };

        $from = $old === null ? 'not set' : SettingRules::format($old, $rule['unit']);

        return response()->json([
            'message' => "{$rule['label']} changed from {$from} to " . SettingRules::format($new, $rule['unit']) . '.',
            'setting' => ['key' => $key] + $rule + ['value' => $new],
        ]);
    }
}