<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SettingChange;
use App\Services\CardsSwitch;
use App\Services\VfdSwitch;
use Illuminate\Http\Request;

/**
 * The VFD and cards on/off switches.
 *
 *   GET admin/system/vfd                      super admin, finance
 *   PUT admin/system/vfd {enabled, reason}    super admin only
 *   GET admin/system/cards                    super admin, finance
 *   PUT admin/system/cards {enabled, reason}  super admin only
 *
 * Every change is kept in setting_changes (group "system") and emailed to
 * the admins who receive alerts.
 */
class AdminSystemController extends Controller
{
    public function __construct(
        private VfdSwitch $switch,
        private CardsSwitch $cards,
    ) {}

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

    public function cards()
    {
        return response()->json([
            'cards' => $this->cards->status(),
            'changes' => SettingChange::where('group', 'system')->where('key', 'cards_enabled')->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    public function updateCards(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $enabled = (bool) $data['enabled'];

        $this->cards->set($enabled, $request->user(), trim($data['reason']), $request);

        return response()->json([
            'message' => $enabled
                ? 'Cards are on. Customers can get, fund and use their dollar cards.'
                : 'Cards are off. New card actions are stopped; payments already in progress still finish.',
            'cards' => $this->cards->status(),
        ]);
    }
}
