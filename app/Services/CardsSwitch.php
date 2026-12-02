<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\SettingChange;
use App\Models\SystemSwitch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The dollar cards on/off switch, controlled from the dashboard
 * (system_switches, key "cards").
 *
 * The rest of the code keeps reading config('cards.enabled'): apply() sets it
 * from the switch at start-up and before every queued job (called from
 * VfdSwitch::apply()).
 *
 * Off means: no new card profiles, cards, funding, withdrawals, card details
 * or freezes from customers. Card payments already in progress still finish
 * or get refunded by the background jobs.
 * Turning it on needs the Swychr login to be in the server settings.
 */
class CardsSwitch
{
    private const CACHE_KEY = 'system_switch:cards';
    private const CACHE_SECONDS = 15;

    /** Sets config('cards.enabled') from the switch. Never throws. */
    public function apply(): void
    {
        $enabled = $this->enabled();

        if ($enabled !== null) {
            config(['cards.enabled' => $enabled]);
        }
    }

    /** null = the switch isn't there yet (before the migration): keep CARDS_ENABLED. */
    public function enabled(): ?bool
    {
        try {
            $value = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, function () {
                $row = SystemSwitch::find('cards');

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

    public function swychrConfigured(): bool
    {
        return filled(config('cards.swychr.email')) && filled(config('cards.swychr.password')) && filled(config('cards.swychr.base_url'));
    }

    public function status(): array
    {
        $row = SystemSwitch::with('updatedBy:id,name,email')->find('cards');

        return [
            'enabled' => (bool) ($row?->enabled ?? config('cards.enabled')),
            'swychr_configured' => $this->swychrConfigured(),
            'reason' => $row?->reason,
            'updated_at' => $row?->updated_at,
            'updated_by' => $row?->updatedBy ? ['name' => $row->updatedBy->name, 'email' => $row->updatedBy->email] : null,
        ];
    }

    public function set(bool $enabled, Admin $admin, string $reason, Request $request): void
    {
        if ($enabled && !$this->swychrConfigured()) {
            throw ValidationException::withMessages(['enabled' => [
                'Cards cannot be turned on: the Swychr login (SWYCHR_EMAIL and SWYCHR_PASSWORD) is not set on the server.',
            ]]);
        }

        DB::transaction(function () use ($enabled, $admin, $reason, $request) {
            $row = SystemSwitch::whereKey('cards')->lockForUpdate()->first();
            $old = $row ? (bool) $row->enabled : (bool) config('cards.enabled');

            if ($row && $old === $enabled) {
                throw ValidationException::withMessages(['enabled' => [$enabled ? 'Cards are already on.' : 'Cards are already off.']]);
            }

            SystemSwitch::updateOrCreate(['key' => 'cards'], [
                'enabled' => $enabled,
                'reason' => $reason,
                'updated_by_admin_id' => $admin->id,
            ]);

            SettingChange::create([
                'group' => 'system',
                'key' => 'cards_enabled',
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
        config(['cards.enabled' => $enabled]);

        app(AdminAlerts::class)->send(
            $enabled ? 'Cards switched ON' : 'Cards switched OFF',
            $enabled
                ? 'Customers can now get, fund and use SecureVest dollar cards.'
                : 'SecureVest has stopped new card actions. Card payments already in progress will still finish or be refunded.',
            [
                'Changed by' => "{$admin->name} ({$admin->email})",
                'Reason' => $reason,
                'When' => now()->timezone('Africa/Lagos')->format('j M Y, g:i a'),
            ],
        );
    }
}
