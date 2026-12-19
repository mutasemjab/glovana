<?php

namespace App\Http\Controllers\Api\v1\Provider;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use Illuminate\Http\Request;
use App\Traits\Responses;
use Illuminate\Support\Facades\Hash;

class ForgotPasswordProviderController extends Controller
{

    use Responses;

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:6|different:current_password',
        ]);
        $account = $request->user();
        if (!Hash::check($data['current_password'], $account->password)) {
            return $this->error_response('Incorrect current password', []);
        }
        $account->password = Hash::make($data['password']);
        $account->save();
        return $this->success_response('Password updated', []);
    }

    public function checkPhone(Request $request)
    {
        return app(\App\Services\PhoneVerification::class)->handle($request, Provider::class);
    }

    public function updatePassword(Request $request)
    {
        return app(\App\Services\PhoneVerification::class)->handle($request, Provider::class, true);
    }
}
