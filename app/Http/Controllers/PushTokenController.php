<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\DeviceTrust;
use Illuminate\Http\Request;

/**
 * The phone's Firebase push token.
 *
 *   POST   device/push-token  {token}   save it for this phone
 *   DELETE device/push-token            stop pushes to this phone
 */
class PushTokenController extends Controller
{
    public function __construct(private DeviceTrust $trust) {}

    public function store(Request $request)
    {
        $data = $request->validate(['token' => ['required', 'string', 'min:20', 'max:255']]);
        $device = $this->trust->current($request);

        if (!$device) {
            return response()->json(['message' => 'This phone is not recognised. Please sign in again.'], 409);
        }

        // A token belongs to one phone: if someone else signed in on it before, they stop getting its pushes.
        Device::where('push_token', $data['token'])->whereKeyNot($device->id)
            ->update(['push_token' => null, 'push_token_updated_at' => now()]);

        $device->forceFill(['push_token' => $data['token'], 'push_token_updated_at' => now()])->save();

        return response()->json(['message' => 'Saved.']);
    }

    public function destroy(Request $request)
    {
        $this->trust->current($request)?->forceFill(['push_token' => null, 'push_token_updated_at' => now()])->save();

        return response()->json(['message' => 'Removed.']);
    }
}
