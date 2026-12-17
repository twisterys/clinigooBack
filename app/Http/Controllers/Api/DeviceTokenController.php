<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class DeviceTokenController extends Controller
{
    /**
     * Register the device for push notifications.
     * A token identifies one installation, so it always follows the last user who signed in.
     */
    public function store(Request $request): Response
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'locale' => ['required', Rule::in(DeviceToken::LOCALES)],
        ]);

        DeviceToken::updateOrCreate(
            ['token' => $validated['token']],
            ['user_id' => (int) auth()->id(), 'locale' => $validated['locale']],
        );

        return response()->noContent();
    }

    /**
     * Stop sending push notifications to the device.
     */
    public function destroy(Request $request): Response
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
        ]);

        DeviceToken::where('user_id', (int) auth()->id())
            ->where('token', $validated['token'])
            ->delete();

        return response()->noContent();
    }
}
