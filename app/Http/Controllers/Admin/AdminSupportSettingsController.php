<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Support\SupportContacts;
use Illuminate\Http\Request;

/**
 * Support contacts shown in the app.
 *
 *   GET admin/support-settings   super admin, finance, support
 *   PUT admin/support-settings   super admin only {email?, phone?, whatsapp?, hours?}
 *
 * Empty hides that contact in the app. Every change emails the admins.
 */
class AdminSupportSettingsController extends Controller
{
    public function __construct(private SupportContacts $contacts) {}

    public function show()
    {
        return response()->json($this->contacts->forAdmin());
    }

    public function update(Request $request)
    {
        $phone = ['nullable', 'string', 'regex:/^(\+?234|0)[789][01]\d{8}$/'];

        $data = $request->validate([
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'phone' => $phone,
            'whatsapp' => $phone,
            'hours' => ['nullable', 'string', 'max:60'],
        ], [
            'phone.regex' => 'Enter a Nigerian phone number, like 08012345678.',
            'whatsapp.regex' => 'Enter a Nigerian phone number, like 08012345678.',
        ]);

        // At least one way to reach support must stay.
        $after = array_merge($this->contacts->values(), $request->only(SupportContacts::KEYS));
        if (blank($after['email']) && blank($after['phone']) && blank($after['whatsapp'])) {
            return response()->json([
                'message' => 'Keep at least one of email, phone or WhatsApp.',
                'errors' => ['email' => ['Keep at least one of email, phone or WhatsApp.']],
            ], 422);
        }

        $changed = $this->contacts->save($data, $request->user());

        return response()->json([
            'message' => $changed ? 'Support contacts saved. Customers see them straight away.' : 'Nothing changed.',
        ] + $this->contacts->forAdmin());
    }
}
