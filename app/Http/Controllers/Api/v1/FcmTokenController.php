<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use App\Models\User;
use App\Traits\Responses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FcmTokenController extends Controller
{
    use Responses;

    public function update(Request $request)
    {
        $data = $request->validate(['fcm_token' => 'required|string|max:4096']);
        $account = $request->user();
        DB::transaction(function () use ($data, $account) {
            // A device that changes accounts must stop receiving the old
            // account's notifications.
            User::where('fcm_token', $data['fcm_token'])->update(['fcm_token' => null]);
            Provider::where('fcm_token', $data['fcm_token'])->update(['fcm_token' => null]);
            $account->newQuery()->whereKey($account->id)->update(['fcm_token' => $data['fcm_token']]);
        });

        return $this->success_response('Notification token updated', []);
    }
}
