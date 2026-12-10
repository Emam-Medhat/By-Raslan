<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MobileAuthController
{
    public function sendOtp(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:30']]);
        $phone = $this->normalizePhone($data['phone']);
        if (! $phone) {
            return response()->json(['message' => 'رقم الموبايل غير صحيح'], 422);
        }

        $code = (string) random_int(100000, 999999);
        DB::table('customer_otps')->where('phone', $phone)->whereNull('used_at')->delete();
        DB::table('customer_otps')->insert([
            'phone' => $phone,
            'code_hash' => hash('sha256', $code),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->dispatchOtp($phone, $code);

        $payload = ['ok' => true];
        if (config('app.debug') || env('SMS_DRIVER', 'log') === 'log') {
            $payload['dev_code'] = $code;
        }
        return response()->json($payload);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'token' => ['required', 'string', 'max:10'],
        ]);
        $phone = $this->normalizePhone($data['phone']);
        if (! $phone) {
            return response()->json(['message' => 'رقم الموبايل غير صحيح'], 422);
        }

        $row = DB::table('customer_otps')
            ->where('phone', $phone)
            ->whereNull('used_at')
            ->where('expires_at', '>=', now())
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return response()->json(['message' => 'الكود غلط أو انتهى — اطلب كود جديد'], 422);
        }
        if ((int) $row->attempts >= 5) {
            return response()->json(['message' => 'محاولات كتير — اطلب كود جديد'], 429);
        }
        if (! hash_equals($row->code_hash, hash('sha256', trim($data['token'])))) {
            DB::table('customer_otps')->where('id', $row->id)->increment('attempts');
            return response()->json(['message' => 'الكود غلط أو انتهى — اطلب كود جديد'], 422);
        }

        DB::table('customer_otps')->where('id', $row->id)->update(['used_at' => now(), 'updated_at' => now()]);

        $customer = Customer::firstOrCreate(['phone' => $phone], ['name' => '']);
        $token = $this->issueToken($customer->id, $request->userAgent());

        return response()->json([
            'token' => $token,
            'customer' => ['id' => $customer->id, 'phone' => $customer->phone, 'name' => $customer->name],
        ]);
    }

    public function anonymous(Request $request): JsonResponse
    {
        $phone = $this->normalizePhone((string) $request->input('phone', ''));
        if (! $phone) {
            return response()->json(['message' => 'رقم الموبايل غير صحيح'], 422);
        }
        $customer = Customer::firstOrCreate(['phone' => $phone], ['name' => '']);
        $token = $this->issueToken($customer->id, $request->userAgent());
        return response()->json(['token' => $token, 'customer' => ['id' => $customer->id, 'phone' => $customer->phone, 'name' => $customer->name]]);
    }

    public function session(Request $request): JsonResponse
    {
        $customer = $this->customerFromRequest($request);
        if (! $customer) {
            return response()->json(['message' => 'غير مسجل'], 401);
        }
        return response()->json(['customer' => ['id' => $customer->id, 'phone' => $customer->phone, 'name' => $customer->name]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $bearer = $request->bearerToken();
        if ($bearer) {
            DB::table('customer_auth_tokens')->where('token_hash', hash('sha256', $bearer))->delete();
        }
        return response()->json(['ok' => true]);
    }

    public static function customerFromRequest(Request $request): ?Customer
    {
        $bearer = $request->bearerToken();
        if (! $bearer) return null;
        $row = DB::table('customer_auth_tokens')
            ->where('token_hash', hash('sha256', $bearer))
            ->where(function ($q) { $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()); })
            ->first();
        if (! $row) return null;
        DB::table('customer_auth_tokens')->where('id', $row->id)->update(['last_used_at' => now()]);
        return Customer::find($row->customer_id);
    }

    private function issueToken(int $customerId, ?string $device): string
    {
        $plain = Str::random(80);
        DB::table('customer_auth_tokens')->insert([
            'customer_id' => $customerId,
            'token_hash' => hash('sha256', $plain),
            'device' => $device ? Str::limit($device, 255, '') : null,
            'last_used_at' => now(),
            'expires_at' => now()->addDays(90),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return $plain;
    }

    private function normalizePhone(string $p): ?string
    {
        $d = preg_replace('/\D/', '', $p) ?? '';
        if (str_starts_with($d, '20')) $d = '0' . substr($d, 2);
        if (preg_match('/^01[0125]\d{8}$/', $d)) return $d;
        return null;
    }

    private function dispatchOtp(string $phone, string $code): void
    {
        $driver = env('SMS_DRIVER', 'log');
        $msg = "رمز التحقق من باي رسلان: {$code}";
        if ($driver === 'log') {
            Log::info('OTP', ['phone' => $phone, 'code' => $code]);
            return;
        }
        // Extend here for real SMS providers (vodafone/whatsapp/etc).
        Log::warning('SMS driver not implemented, falling back to log', ['driver' => $driver, 'phone' => $phone, 'code' => $code]);
    }
}
