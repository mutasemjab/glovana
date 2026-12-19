<?php

namespace App\Services;

use App\Traits\Responses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Hash, Http, RateLimiter};

class PhoneVerification
{
    use Responses;

    public function handle(Request $request, string $model, bool $reset = false)
    {
        $phone = $request->input('phone');
        $purpose = $reset ? 'reset' : $request->input('purpose', 'reset');
        $action = $reset ? 'reset' : $request->input('action', 'check');
        if (!is_string($phone) || !preg_match('/^7[0-9]{8}$/D', $phone)
            || !in_array($purpose, ['reset', 'auth'], true)
            || !in_array($action, $reset ? ['reset'] : ['send', 'verify', 'check'], true)) {
            return $this->error_response('Invalid request', []);
        }
        $id = $model::where('phone', $phone)->value('id');
        if ($purpose === 'reset' && !$id) {
            return $this->error_response('This phone is not registered', []);
        }
        if ($action === 'check') {
            return $this->success_response('Phone exists', []);
        }
        $key = 'phone-otp:'.hash('sha256', "$model:$id:$phone:$purpose");
        try {
            return Cache::lock($key.':lock', 35)->block(2, function () use ($request, $model, $id, $phone, $key, $action, $purpose) {
                if ($action === 'send') {
                    $limits = ['sms:ip:'.$request->ip() => 30, 'sms:phone:'.$phone => 8];
                    foreach ($limits as $limit => $max) {
                        if (RateLimiter::tooManyAttempts($limit, $max)) {
                            return $this->error_response('Too many requests. Try later.', []);
                        }
                    }
                    if (!Cache::add($key.':cooldown', 1, 45)) {
                        return $this->error_response('Wait 45 seconds before resending', []);
                    }
                    foreach ($limits as $limit => $max) {
                        RateLimiter::hit($limit, 3600);
                    }
                    $code = (string) random_int(1000, 9999);
                    $challenge = bin2hex(random_bytes(16));
                    $this->sendSms($phone, $code);
                    Cache::put($key, [
                        'challenge' => $challenge, 'hash' => Hash::make($code),
                        'tries' => 5, 'until' => time() + 300,
                    ], 300);
                    return $this->success_response('Code sent', ['challenge' => $challenge]);
                }
                $state = Cache::get($key);
                $invalid = fn () => $this->error_response('Invalid or expired verification', []);
                if (!$state || $state['until'] <= time()) {
                    return $invalid();
                }
                if ($action === 'verify') {
                    $code = $request->input('code');
                    if (!isset($state['challenge']) || $state['challenge'] !== $request->input('challenge')
                        || !is_string($code) || !preg_match('/^[0-9]{4}$/D', $code)) {
                        return $invalid();
                    }
                    if (!Hash::check($code, $state['hash'])) {
                        if (--$state['tries'] <= 0) {
                            Cache::forget($key);
                        } else {
                            Cache::put($key, $state, $state['until'] - time());
                        }
                        return $invalid();
                    }
                    Cache::forget($key);
                    $data = [];
                    if ($purpose === 'reset') {
                        $proof = bin2hex(random_bytes(32));
                        Cache::put($key, ['proof' => hash('sha256', $proof), 'until' => time() + 300], 300);
                        $data['reset_token'] = $proof;
                    }
                    return $this->success_response('Verified', $data);
                }
                $proof = $request->input('reset_token');
                if (!isset($state['proof']) || !is_string($proof) || !hash_equals($state['proof'], hash('sha256', $proof))) {
                    return $invalid();
                }
                $password = $request->input('password');
                if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
                    return $this->error_response('Invalid password length', []);
                }
                Cache::forget($key);
                DB::transaction(function () use ($model, $id, $phone, $password) {
                    $account = $model::where('phone', $phone)->lockForUpdate()->findOrFail($id);
                    $account->password = Hash::make($password);
                    $account->saveOrFail();
                });
                return $this->success_response('Password updated successfully', []);
            });
        } catch (\Throwable $e) {
            return $this->error_response('Could not complete verification. Please try again.', []);
        }
    }

    protected function sendSms(string $phone, string $code): void
    {
        $settings = config('services.josms') ?? [];
        if (!$settings && is_file(dirname(base_path()).'/.glovana-sms.php')) {
            $settings = require dirname(base_path()).'/.glovana-sms.php';
        }
        if (empty($settings['accname']) || empty($settings['accpass'])) {
            throw new \RuntimeException('Missing SMS configuration');
        }
        $http = fn () => Http::withoutRedirecting()->connectTimeout(4)->timeout(10);
        $response = $http()->get('https://www.josms.net/sms/api/GenerateToken.cfm', [
            'accname' => $settings['accname'], 'accpass' => $settings['accpass'],
        ]);
        if (!$response->successful() || !preg_match('~Bearer\s+([A-Za-z0-9+/=._-]+)~i', $response->body(), $match)) {
            throw new \RuntimeException('SMS authentication failed');
        }
        $data = ['senderid' => 'Glovana', 'numbers' => '962'.$phone, 'msg' => 'Your OTP code is '.$code];
        $result = $http()->withToken($match[1])->asForm()->post(
            'https://www.josms.net/SMSServices/Clients/Prof/SingleSMS3/SMSService.asmx/SendSMS?'.http_build_query($data),
            $data + ['id' => (string) floor(microtime(true) * 1000)]
        );
        if (!$result->successful() || preg_match('/error|invalid|failed|unauthorized/i', $result->body())) {
            throw new \RuntimeException('SMS delivery failed');
        }
    }
}
