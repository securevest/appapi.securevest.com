<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * My Profile (read-only).
 *
 *   GET profile   what the profile screen shows
 *
 * Nothing here can be changed in the app: name, date of birth and phone
 * come from the BVN, and the email is fixed once the account is opened.
 */
class ProfileController extends Controller
{
    public function show(Request $request)
    {
        $u = $request->user();

        return response()->json([
            'profile' => [
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'username' => $u->username,
                'email' => $u->email,
                'phone_number' => $u->phone_number,
                'date_of_birth' => $u->date_of_birth,
                'gender' => $u->gender,
                'tier' => (int) $u->tier,
                'account_number' => $u->vfd_account_number,
                'account_name' => $u->vfd_account_name,
                'address' => $u->address_verified_at
                    ? trim(implode(', ', array_filter([$u->address_line, $u->city, $u->state])))
                    : null,
                'member_since' => $u->created_at?->toIso8601String(),
                'bvn_verified' => $u->bvn_verified_at !== null,
            ],
        ]);
    }
}
