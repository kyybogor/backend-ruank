<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ResetPasswordOtpMail;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class ForgotPasswordController extends Controller
{
    private const RESEND_COOLDOWN_SECONDS = 50;
    private const RESET_TOKEN_TTL_MINUTES = 10;

    public function sendOtp(Request $request): JsonResponse
    {
        $email = trim((string) $request->input('email', ''));
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->errorResponse('Format email tidak valid.', 422);
        }

        // Rate limit per IP: maksimal 5 permintaan dalam 10 menit seperti web
        $recentIpSends = (int) DB::table('otp_logs')
            ->where('ip_address', $ip)
            ->where('action', 'send')
            ->where('created_at', '>=', now()->subMinutes(10)->format('Y-m-d H:i:s'))
            ->count();

        if ($recentIpSends >= 5) {
            return $this->errorResponse('Terlalu banyak permintaan. Coba lagi dalam beberapa menit.', 429);
        }

        $user = DB::table('users')
            ->select(['id', 'nama', 'email', 'is_verified'])
            ->where('email', $email)
            ->first();

        // Jangan bocorkan keberadaan akun seperti proses_forgot_password.php
        if (! $user || (int) $user->is_verified !== 1) {
            return response()->json([
                'success' => true,
                'message' => 'Jika email tersebut terdaftar, kode OTP akan dikirim.',
                'email' => $email,
                'resend_cooldown_seconds' => self::RESEND_COOLDOWN_SECONDS,
            ]);
        }

        $userId = (int) $user->id;
        $nama = (string) $user->nama;

        DB::table('password_reset_otps')->where('user_id', $userId)->delete();

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpExpired = now()->addMinutes(5)->format('Y-m-d H:i:s');

        DB::table('password_reset_otps')->insert([
            'user_id' => $userId,
            'email' => $email,
            'otp_code' => $otp,
            'otp_expired' => $otpExpired,
            'otp_attempt' => 0,
            'created_at' => now(),
        ]);

        try {
            Mail::to($email, $nama)->send(new ResetPasswordOtpMail($nama, $otp));
        } catch (\Throwable $e) {
            DB::table('password_reset_otps')->where('user_id', $userId)->delete();
            Log::warning('Forgot password email gagal', ['email' => $email, 'error' => $e->getMessage()]);

            return $this->errorResponse('Gagal mengirim email OTP. Silakan coba lagi.', 500);
        }

        DB::table('otp_logs')->insert([
            'email' => $email,
            'ip_address' => $ip,
            'action' => 'send',
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Kode OTP berhasil dikirim.',
            'email' => $email,
            'resend_cooldown_seconds' => self::RESEND_COOLDOWN_SECONDS,
        ]);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $email = trim((string) $request->input('email', ''));
        $otp = trim((string) $request->input('otp', ''));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->errorResponse('Email tidak valid.', 422);
        }

        if (! preg_match('/^\d{6}$/', $otp)) {
            return $this->errorResponse('Kode OTP harus 6 digit angka.', 422);
        }

        $resetData = DB::table('password_reset_otps')
            ->where('email', $email)
            ->orderByDesc('id')
            ->first();

        if (! $resetData) {
            return $this->errorResponse('Kode OTP tidak ditemukan. Silakan minta kode baru.', 422);
        }

        if ((int) $resetData->otp_attempt >= 5) {
            return $this->errorResponse('Terlalu banyak percobaan OTP. Silakan minta kode baru.', 422);
        }

        if (Carbon::parse((string) $resetData->otp_expired)->isPast()) {
            return $this->errorResponse('Kode OTP sudah kedaluwarsa. Silakan minta kode baru.', 422);
        }

        if (! hash_equals((string) $resetData->otp_code, $otp)) {
            DB::table('password_reset_otps')
                ->where('id', $resetData->id)
                ->increment('otp_attempt');

            $attemptLeft = max(4 - (int) $resetData->otp_attempt, 0);

            return $this->errorResponse("Kode OTP salah. Sisa percobaan: {$attemptLeft}", 422);
        }

        DB::table('password_reset_otps')->where('id', $resetData->id)->delete();

        $resetToken = Str::random(48);
        Cache::put(
            "ruank_pwd_reset:{$resetToken}",
            [
                'user_id' => (int) $resetData->user_id,
                'email' => (string) $resetData->email,
            ],
            now()->addMinutes(self::RESET_TOKEN_TTL_MINUTES),
        );

        return response()->json([
            'success' => true,
            'message' => 'OTP berhasil diverifikasi.',
            'reset_token' => $resetToken,
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $email = trim((string) $request->input('email', ''));
        $resetToken = trim((string) $request->input('reset_token', ''));
        $password = (string) $request->input('password', '');
        $konfirmasi = (string) ($request->input('konfirmasi') ?? $request->input('password_confirmation', ''));

        if ($resetToken === '') {
            return $this->errorResponse('Sesi reset password sudah berakhir.', 422);
        }

        $session = Cache::get("ruank_pwd_reset:{$resetToken}");
        if (! is_array($session) || strcasecmp((string) ($session['email'] ?? ''), $email) !== 0) {
            return $this->errorResponse('Sesi reset password sudah berakhir atau tidak valid.', 422);
        }

        if (strlen($password) < 8) {
            return $this->errorResponse('Password minimal 8 karakter.', 422);
        }
        if ($password !== $konfirmasi) {
            return $this->errorResponse('Konfirmasi password tidak cocok.', 422);
        }

        $userId = (int) $session['user_id'];
        $affected = DB::table('users')
            ->where('id', $userId)
            ->where('email', (string) $session['email'])
            ->update([
                'password' => password_hash($password, PASSWORD_BCRYPT),
                'updated_at' => now(),
            ]);

        if ($affected < 1) {
            return $this->errorResponse('Akun tidak ditemukan.', 404);
        }

        DB::table('password_reset_otps')->where('user_id', $userId)->delete();
        Cache::forget("ruank_pwd_reset:{$resetToken}");

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diubah. Silakan login kembali.',
        ]);
    }

    private function errorResponse(string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }
}

