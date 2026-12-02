<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\SettingChange;
use App\Models\SystemSwitch;
use App\Services\Vfd\VfdClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The VFD on/off switch, controlled from the dashboard (system_switches).
 *
 * The rest of the code keeps reading config('vfd.enabled'): apply() sets it
 * from the switch when the app starts (every web request, every scheduled
 * command) and before every queued job, so nothing else had to change.
 *
 * Off means: no new transfers, bills, KYC checks or account opening.
 * Turning it on needs the VFD keys to be in the server settings.
 */
class VfdSwitch
{
    private const CACHE_KEY = 'system_switch:vfd';
    private const CACHE_SECONDS = 15;

    public function __construct(private VfdClient $vfd) {}

    /**
     * Sets config('vfd.enabled') from the switch. Never throws.
     * Also applies the cards switch: both are read at the same moments
     * (app start-up and before every queued job).
     */
    public function apply(): void
    {
        $enabled = $this->enabled();

        if ($enabled !== null) {
            config(['vfd.enabled' => $enabled]);
        }

        try {
            app(CardsSwitch::class)->apply();
        } catch (\Throwable) {
            // Cards keep CARDS_ENABLED if their switch can't be read.
        }
    }

    /** null = the switch isn't there yet (before the migration): keep VFD_ENABLED. */
    public function enabled(): ?bool
    {
        try {
            $value = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function () {
                $row = SystemSwitch::find('vfd');

                return $row ? ($row->enabled ? 'on' : 'off') : 'missing';
            });
        } catch (\Throwable) {
            return null;
        }

        return match ($value) {
            'on' => true,
            'off' => false,
            default => null,
        };
    }

    public function status(): array
    {
        $row = SystemSwitch::with('updatedBy:id,name,email')->find('vfd');

        return [
            'enabled' => (bool) ($row?->enabled ?? config('vfd.enabled')),
            'keys_configured' => $this->vfd->configured(),
            'kyc_configured' => $this->vfd->kycConfigured(),
            'test_accounts' => app(TesterService::class)->openCount(),
            'reason' => $row?->reason,
            'updated_at' => $row?->updated_at,
            'updated_by' => $row?->updatedBy ? ['name' => $row->updatedBy->name, 'email' => $row->updatedBy->email] : null,
        ];
    }

    public function set(bool $enabled, Admin $admin, string $reason, Request $request): void
    {
        // Test accounts hold pretend money. Going live with them open would
        // break reconciliation and the reports, so they must be ended first.
        if ($enabled && ($open = app(TesterService::class)->openCount()) > 0) {
            throw ValidationException::withMessages(['enabled' => [
                "VFD cannot be turned on while {$open} test account" . ($open === 1 ? ' is' : 's are') . ' still open. End testing first.',
            ]]);
        }

        if ($enabled && !$this->vfd->configured()) {
            throw ValidationException::withMessages(['enabled' => [
                'VFD cannot be turned on: the VFD keys (VFD_BASE_URL and VFD_ACCESS_TOKEN) are not set on the server.',
            ]]);
        }

        DB::transaction(function () use ($enabled, $admin, $reason, $request) {
            $row = SystemSwitch::whereKey('vfd')->lockForUpdate()->first();
            $old = $row ? (bool) $row->enabled : (bool) config('vfd.enabled');

            if ($row && $old === $enabled) {
                throw ValidationException::withMessages(['enabled' => [$enabled ? 'VFD is already on.' : 'VFD is already off.']]);
            }

            SystemSwitch::updateOrCreate(['key' => 'vfd'], [
                'enabled' => $enabled,
                'reason' => $reason,
                'updated_by_admin_id' => $admin->id,
            ]);

            SettingChange::create([
                'group' => 'system',
                'key' => 'vfd_enabled',
                'old_value' => $old ? 1 : 0,
                'new_value' => $enabled ? 1 : 0,
                'reason' => $reason,
                'admin_id' => $admin->id,
                'admin_name' => $admin->name,
                'admin_email' => $admin->email,
                'ip_address' => $request->ip(),
            ]);
        });

        Cache::forget(self::CACHE_KEY);
        config(['vfd.enabled' => $enabled]);

        // Everyone who runs SecureVest hears about it straight away.
        app(AdminAlerts::class)->send(
            $enabled ? 'VFD switched ON' : 'VFD switched OFF',
            $enabled
                ? 'SecureVest is connected to VFD again. Transfers, bills, identity checks and account opening are running.'
                : 'SecureVest has stopped new transfers, bills, identity checks and account opening with VFD until it is switched back on.',
            [
                'Changed by' => "{$admin->name} ({$admin->email})",
                'Reason' => $reason,
                'When' => now()->timezone('Africa/Lagos')->format('j M Y, g:i a'),
            ],
        );
    }
}
