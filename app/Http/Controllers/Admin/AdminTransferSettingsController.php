<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TransferSetting;
use App\Models\TransferSettingChange;
use App\Services\TransferSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 *   GET admin/transfer-settings          the charges and recent changes
 *   PUT admin/transfer-settings/{key}    {value, reason}
 * Finance and super admin only.
 */
class AdminTransferSettingsController extends Controller
{
    public function __construct(private TransferSettings $settings) {}

    public function index()
    {
        return response()->json([
            'settings' => TransferSetting::orderByRaw("FIELD(`key`, 'securevest_fee', 'vfd_charge', 'stamp_duty', 'stamp_duty_threshold')")->get(),
            'changes' => TransferSettingChange::orderByDesc('id')->limit(50)->get(),
        ]);
    }

    public function update(Request $request, string $key)
    {
        $setting = TransferSetting::find($key);

        if (!$setting) {
            abort(404);
        }

        $data = $request->validate([
            'value' => ['required', 'numeric', 'decimal:0,2', 'min:' . $setting->min_value, 'max:' . $setting->max_value],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $new = round((float) $data['value'], 2);
        $admin = $request->user();

        $result = DB::transaction(function () use ($key, $new, $data, $admin, $request) {
            $locked = TransferSetting::whereKey($key)->lockForUpdate()->firstOrFail();
            $old = round((float) $locked->value, 2);

            if ($old === $new) {
                throw ValidationException::withMessages(['value' => ['That is already the current value.']]);
            }

            $locked->forceFill(['value' => $new, 'updated_by_admin_id' => $admin->id])->save();

            TransferSettingChange::create([
                'key' => $key,
                'old_value' => $old,
                'new_value' => $new,
                'reason' => trim($data['reason']),
                'admin_id' => $admin->id,
                'admin_name' => $admin->name,
                'admin_email' => $admin->email,
                'ip_address' => $request->ip(),
            ]);

            return ['setting' => $locked->fresh(), 'old' => $old];
        });

        $this->settings->forget();

        return response()->json([
            'message' => "{$result['setting']->label} changed from ₦" . number_format($result['old'], 2) . ' to ₦' . number_format($new, 2) . '. It applies to the next transfer.',
            'setting' => $result['setting'],
        ]);
    }
}