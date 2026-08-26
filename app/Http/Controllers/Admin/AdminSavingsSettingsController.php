<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SavingsSetting;
use App\Services\ActivityLogger;
use App\Services\SavingsSettingsService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminSavingsSettingsController extends Controller
{
    public function __construct(private SavingsSettingsService $settings) {}

    public function index()
    {
        $settings = SavingsSetting::with('updatedBy:id,name')->orderBy('key')->get();

        return response()->json(['settings' => $settings]);
    }

    public function update(Request $request, string $key)
    {
        $setting = SavingsSetting::where('key', $key)->first();

        if (!$setting) {
            throw ValidationException::withMessages([
                'key' => ['Unknown setting key.'],
            ]);
        }

        $data = $request->validate([
            'value' => ['required', 'numeric', 'min:0'],
        ]);

        $admin = $request->user();

        $updated = $this->settings->set($key, (string) $data['value'], $admin->id);

        ActivityLogger::log(
            userId: null,
            action: 'savings_setting_updated',
            description: "Admin {$admin->email} updated '{$key}' to {$data['value']}",
            request: $request,
            metadata: ['key' => $key, 'new_value' => $data['value'], 'admin_id' => $admin->id],
        );

        return response()->json([
            'message' => 'Setting updated successfully.',
            'setting' => $updated->fresh('updatedBy'),
        ]);
    }
}