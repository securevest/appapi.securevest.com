<?php

namespace App\Services;

use App\Mail\AdminAlertMail;
use App\Models\Admin;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Reports and alerts by email to the people who run SecureVest:
 * every active admin with a role in wallet_guard.alert_roles (super admin and
 * finance), plus ADMIN_ALERT_EMAILS and VFD_ALERT_EMAIL. Never throws.
 */
class AdminAlerts
{
    /** @return string[] */
    public function recipients(): array
    {
        $admins = Admin::whereIn('role', (array) config('wallet_guard.alert_roles', ['super_admin', 'finance']))
            ->where('is_active', true)
            ->pluck('email')
            ->all();

        $extra = array_merge((array) config('wallet_guard.extra_emails', []), array_filter([config('vfd.alert_email')]));

        return array_values(array_unique(array_filter(array_map(
            fn ($e) => strtolower(trim((string) $e)),
            array_merge($admins, $extra),
        ), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    }

    /**
     * @param array<string, string|int|float|null> $facts   label => value, shown as a table
     * @param array<int, array<string, string>>     $rows    optional list (each row: column => value)
     */
    public function send(string $subject, string $intro, array $facts = [], array $rows = [], ?string $action = null): bool
    {
        $to = $this->recipients();

        if ($to === []) {
            Log::warning('Admin alert not sent: no recipients', ['subject' => $subject]);

            return false;
        }

        try {
            Mail::to($to)->send(new AdminAlertMail($subject, $this->html($subject, $intro, $facts, $rows, $action)));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function html(string $subject, string $intro, array $facts, array $rows, ?string $action): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $factRows = '';
        foreach ($facts as $label => $value) {
            $factRows .= '<tr><td style="padding:6px 12px 6px 0;color:#525252">' . $e($label) . '</td>'
                . '<td style="padding:6px 0;color:#0a0a0a;font-weight:600">' . $e($value ?? '–') . '</td></tr>';
        }

        $list = '';
        if ($rows !== []) {
            $head = '';
            foreach (array_keys($rows[0]) as $col) {
                $head .= '<th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e5e5e5;color:#525252;font-weight:500">' . $e($col) . '</th>';
            }
            $body = '';
            foreach (array_slice($rows, 0, 50) as $row) {
                $body .= '<tr>';
                foreach ($row as $cell) {
                    $body .= '<td style="padding:6px 10px;border-bottom:1px solid #f5f5f5;color:#0a0a0a">' . $e($cell) . '</td>';
                }
                $body .= '</tr>';
            }
            $more = count($rows) > 50 ? '<p style="color:#525252">… and ' . (count($rows) - 50) . ' more in the dashboard.</p>' : '';
            $list = '<table style="border-collapse:collapse;width:100%;font-size:13px;margin-top:16px"><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>' . $more;
        }

        $actionHtml = $action ? '<p style="margin-top:20px;padding:12px;border:1px solid #0a0a0a;color:#0a0a0a">' . $e($action) . '</p>' : '';

        return '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#fafafa;font-family:-apple-system,Segoe UI,Helvetica,Arial,sans-serif">'
            . '<div style="max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #e5e5e5;padding:24px">'
            . '<p style="margin:0 0 4px;color:#737373;font-size:12px">SecureVest admin</p>'
            . '<h1 style="margin:0 0 12px;font-size:20px;color:#0a0a0a">' . $e($subject) . '</h1>'
            . '<p style="color:#262626;font-size:14px;line-height:1.5">' . $e($intro) . '</p>'
            . ($factRows ? '<table style="border-collapse:collapse;font-size:14px;margin-top:8px">' . $factRows . '</table>' : '')
            . $list
            . $actionHtml
            . '<p style="margin-top:24px;color:#737373;font-size:12px">Sent ' . $e(now()->timezone('Africa/Lagos')->format('j M Y, H:i')) . ' (Lagos). Details: dashboard &gt; Reconciliation.</p>'
            . '</div></body></html>';
    }
}
