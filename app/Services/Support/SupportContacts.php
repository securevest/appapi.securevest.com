<?php

namespace App\Services\Support;

use App\Models\Admin;
use App\Models\SupportSetting;
use App\Services\AdminAlerts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The support contacts customers see, set from the dashboard.
 * Falls back to config('support.defaults') before the migration or for a
 * missing row. An empty value hides that contact in the app.
 */
class SupportContacts
{
    public const KEYS = ['email', 'phone', 'whatsapp', 'hours'];

    private const CACHE_KEY = 'support_contacts:v1';

    /** @return array{email: ?string, phone: ?string, whatsapp: ?string, hours: ?string} */
    public function values(): array
    {
        $stored = Cache::get(self::CACHE_KEY);

        if (!is_array($stored)) {
            try {
                $stored = SupportSetting::query()->pluck('value', 'key')->all();
                Cache::forever(self::CACHE_KEY, $stored);
            } catch (\Throwable) {
                $stored = []; // before the migration: defaults, not cached
            }
        }

        $values = [];
        foreach (self::KEYS as $key) {
            $value = array_key_exists($key, $stored) ? $stored[$key] : (config("support.defaults.{$key}") ?: null);
            $values[$key] = ($value === null || trim((string) $value) === '') ? null : trim((string) $value);
        }

        return $values;
    }

    /** What the app gets: the values plus ready-to-open links. */
    public function forCustomer(): array
    {
        $v = $this->values();

        return $v + [
            'phone_link' => $v['phone'] ? 'tel:' . self::digits($v['phone'], false) : null,
            'whatsapp_link' => $v['whatsapp'] ? 'https://wa.me/' . self::digits($v['whatsapp'], true) : null,
            'email_link' => $v['email'] ? 'mailto:' . $v['email'] : null,
        ];
    }

    /** For the dashboard: values plus who changed them last. */
    public function forAdmin(): array
    {
        $last = null;
        try {
            $last = SupportSetting::with('updatedBy:id,name')->whereNotNull('updated_by_admin_id')->orderByDesc('updated_at')->first();
        } catch (\Throwable) {
        }

        return [
            'contacts' => $this->values(),
            'defaults' => config('support.defaults'),
            'updated_at' => $last?->updated_at,
            'updated_by' => $last?->updatedBy?->name,
        ];
    }

    /** @param array<string, ?string> $new */
    public function save(array $new, Admin $admin): array
    {
        $old = $this->values();
        $changed = [];

        DB::transaction(function () use ($new, $old, $admin, &$changed) {
            foreach (self::KEYS as $key) {
                if (!array_key_exists($key, $new)) {
                    continue;
                }
                $value = $new[$key] === null || trim((string) $new[$key]) === '' ? null : trim((string) $new[$key]);

                if ($value === $old[$key]) {
                    continue;
                }

                SupportSetting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by_admin_id' => $admin->id]);
                $changed[$key] = [$old[$key], $value];
            }
        });

        Cache::forget(self::CACHE_KEY);

        // Contact details are what customers trust: a changed number is worth everyone knowing about.
        if ($changed) {
            $facts = ['Changed by' => "{$admin->name} ({$admin->email})"];
            foreach ($changed as $key => [$from, $to]) {
                $facts[ucfirst($key)] = ($from ?? 'none') . ' → ' . ($to ?? 'hidden');
            }
            $facts['When'] = now()->timezone('Africa/Lagos')->format('j M Y, g:i a');

            try {
                app(AdminAlerts::class)->send('Support contacts changed', 'The contact details customers see in the app were changed.', $facts);
            } catch (\Throwable) {
                // the change is saved; a failed email must not undo it
            }
        }

        return array_keys($changed);
    }

    /** Nigerian number to digits: 0803… stays local for tel:, becomes 234803… for WhatsApp. */
    public static function digits(string $number, bool $international): string
    {
        $d = preg_replace('/\D+/', '', $number) ?? '';

        if ($international && str_starts_with($d, '0') && strlen($d) === 11) {
            return '234' . substr($d, 1);
        }

        return $d;
    }
}
