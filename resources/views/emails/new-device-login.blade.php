<!DOCTYPE html>
<html>
<head><meta charset="utf-8"></head>
<body style="font-family: sans-serif; color: #0F2B22; padding: 24px;">
    <h2 style="color: #0F2B22;">New sign-in detected</h2>
    <p>Hi {{ $user->first_name ?? $user->username }},</p>
    <p>Your SecureVest account was just accessed from a new device we haven't seen before:</p>

    <table style="width: 100%; margin: 16px 0; border-collapse: collapse;">
        <tr>
            <td style="padding: 8px 0; color: #4A4A4A;">Device</td>
            <td style="padding: 8px 0; font-weight: bold;">{{ $deviceModel }}</td>
        </tr>
        <tr>
            <td style="padding: 8px 0; color: #4A4A4A;">Platform</td>
            <td style="padding: 8px 0; font-weight: bold;">{{ ucfirst($platform) }}</td>
        </tr>
        <tr>
            <td style="padding: 8px 0; color: #4A4A4A;">IP Address</td>
            <td style="padding: 8px 0; font-weight: bold;">{{ $ipAddress }}</td>
        </tr>
        <tr>
            <td style="padding: 8px 0; color: #4A4A4A;">Time</td>
            <td style="padding: 8px 0; font-weight: bold;">{{ $loginAt->format('M j, Y \a\t h:i A') }}</td>
        </tr>
    </table>

    <p>If this was you, no action is needed.</p>
    <p style="color: #B00020; font-weight: bold;">If you don't recognize this activity, please change your password and PIN immediately and contact support.</p>

    <p style="margin-top: 32px; font-size: 12px; color: #999;">— The SecureVest Team</p>
</body>
</html>