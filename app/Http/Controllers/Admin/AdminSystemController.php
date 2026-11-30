<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SettingChange;
use App\Services\VfdSwitch;
use Illuminate\Http\Request;

/**
 * The VFD on/off switch.
 *
 *   GET admin/system/vfd                    super admin, finance
 *   PUT admin/system/vfd {enabled, reason}  super admin only
 *
 * Every change is kept in setting_changes (group "system") and emailed to
 * the admins who receive alerts.
 */
class AdminSystemController extends Controller
{
    public function __construct(private VfdSwitch $switch) {}

    public function vfd()
    {
        return response()->json([
            'vfd' => $this->switch->status(),
            'changes' => SettingChange::where('group', 'system')->where('key', 'vfd_enabled')->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    public function updateVfd(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $enabled = (bool) $data['enabled'];

        $this->switch->set($enabled, $request->user(), trim($data['reason']), $request);

        return response()->json([
            'message' => $enabled
                ? 'VFD is on. Transfers, bills, identity checks and account opening are running.'
                : 'VFD is off. New transfers, bills, identity checks and account opening are stopped.',
            'vfd' => $this->switch->status(),
        ]);
    }
}
