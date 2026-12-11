<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    /**
     * Cek kesehatan API dan koneksi database ruank.
     */
    public function health(): JsonResponse
    {
        try {
            DB::select('SELECT 1');

            return response()->json([
                'success' => true,
                'status' => 'ok',
                'database' => config('database.connections.mysql.database'),
                'port' => config('database.connections.mysql.port'),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Koneksi database gagal: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Login API mengikuti alur proses_login.php website RUANK.
     */
    public function login(Request $request): JsonResponse
    {
        $email = trim((string) $request->input('email', ''));
        $password = (string) $request->input('password', '');
        $remember = $request->boolean('remember');
        $ip = (string) ($request->ip() ?: '127.0.0.1');
        $userAgent = mb_substr((string) ($request->userAgent() ?? ''), 0, 255);

        if ($email === '' || $password === '') {
            return response()->json([
                'success' => false,
                'status' => 'validation_error',
                'message' => 'Email dan password wajib diisi.',
                'prefill_email' => $email,
            ], 422);
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'success' => false,
                'status' => 'validation_error',
                'message' => 'Format email tidak valid.',
                'prefill_email' => $email,
            ], 422);
        }

        $windowStart = now()->subMinutes(15)->format('Y-m-d H:i:s');

        // 1. Cek blokir IP (proteksi brute-force: maks 10x gagal per 15 menit)
        $blockedCount = (int) DB::table('login_attempts')
            ->where('ip_address', $ip)
            ->where('attempted_at', '>=', $windowStart)
            ->count();

        if ($blockedCount >= 10) {
            return response()->json([
                'success' => false,
                'status' => 'blocked',
                'message' => 'Terlalu banyak percobaan login. Coba lagi 15 menit lagi.',
                'prefill_email' => $email,
            ], 429);
        }

        // 2. Ambil data user dari database ruank
        $user = DB::table('users')
            ->select([
                'id',
                'nama',
                'email',
                'password',
                'role',
                'avatar',
                'foto_profile',
                'is_verified',
                'remember_token',
            ])
            ->where('email', $email)
            ->first();

        // 3. Cek keberadaan user & kecocokan password
        if (! $user || ! password_verify($password, (string) $user->password)) {
            DB::table('login_attempts')->insert([
                'email' => $email,
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'attempted_at' => now(),
            ]);

            $recentAttempts = (int) DB::table('login_attempts')
                ->where('ip_address', $ip)
                ->where('attempted_at', '>=', $windowStart)
                ->count();
            $sisaCoba = max(0, 10 - $recentAttempts);

            $errorMessage = ! $user
                ? 'Akun dengan email ini tidak ditemukan.'
                : "Password salah. Sisa percobaan: {$sisaCoba} kali.";

            return response()->json([
                'success' => false,
                'status' => 'invalid_credentials',
                'message' => $errorMessage,
                'sisa_percobaan' => $sisaCoba,
                'prefill_email' => $email,
            ], 401);
        }

        // 4. Cek status verifikasi & kurasi akun berdasarkan role
        if ($user->role === 'professional') {
            $kurasi = DB::table('professional_profiles')
                ->select('status_kurasi')
                ->where('user_id', $user->id)
                ->first();

            if (! $kurasi || $kurasi->status_kurasi !== 'approved') {
                return response()->json([
                    'success' => false,
                    'status' => 'pending_kurasi',
                    'message' => 'Akun profesional Anda masih menunggu proses kurasi berkas & portofolio.',
                    'session' => [
                        'pro_pending_email' => $user->email,
                        'pro_pending_nama' => $user->nama,
                        'status_kurasi' => $kurasi->status_kurasi ?? 'pending',
                    ],
                ], 403);
            }
        }

        if ($user->role === 'brand') {
            $brandProf = DB::table('brand_profiles')
                ->select([
                    'status_verifikasi',
                    'catatan_admin',
                    'nama_brand',
                    'kategori_produk',
                ])
                ->where('user_id', $user->id)
                ->first();

            if (! $brandProf || $brandProf->status_verifikasi !== 'approved') {
                return response()->json([
                    'success' => false,
                    'status' => 'pending_verifikasi_brand',
                    'message' => 'Akun brand Anda masih menunggu verifikasi dokumen usaha.',
                    'session' => [
                        'brand_pending_email' => $user->email,
                        'brand_pending_nama' => $user->nama,
                        'brand_pending_brand' => $brandProf->nama_brand ?? 'Brand',
                        'brand_pending_kategori' => $brandProf->kategori_produk ?? '',
                        'status_verifikasi' => $brandProf->status_verifikasi ?? 'pending',
                        'catatan_admin' => $brandProf->catatan_admin ?? null,
                    ],
                ], 403);
            }
        }

        if ($user->role === 'client' && (int) $user->is_verified !== 1) {
            return response()->json([
                'success' => false,
                'status' => 'unverified',
                'message' => 'Email belum diverifikasi. Silakan cek email kamu.',
                'session' => [
                    'verify_email' => $email,
                ],
            ], 403);
        }

        // 5. Login berhasil -> bersihkan riwayat login_attempts untuk IP ini
        DB::table('login_attempts')
            ->where('ip_address', $ip)
            ->delete();

        // 6. Remember me (token acak 64 karakter seperti proses_login.php)
        $rememberToken = null;
        if ($remember) {
            $rememberToken = bin2hex(random_bytes(32));
            DB::table('users')
                ->where('id', $user->id)
                ->update(['remember_token' => $rememberToken]);
        }

        $avatar = ! empty($user->avatar)
            ? $user->avatar
            : (! empty($user->foto_profile) ? $user->foto_profile : null);

        // 7. Data session persis seperti $_SESSION pada proses_login.php
        return response()->json([
            'success' => true,
            'status' => 'authenticated',
            'message' => 'Login berhasil.',
            'session' => [
                'user_id' => (int) $user->id,
                'nama' => (string) $user->nama,
                'email' => (string) $user->email,
                'role' => (string) $user->role,
                'avatar' => $avatar,
                'remember_token' => $rememberToken,
            ],
            'redirect' => 'dashboard',
        ]);
    }

    /**
     * Ambil ringkasan profil user (nama & role terbaru) seperti cover.php / dashboard_user.php.
     */
    public function profile(int $userId): JsonResponse
    {
        $user = DB::table('users')
            ->select(['id', 'nama', 'email', 'role', 'avatar', 'foto_profile'])
            ->where('id', $userId)
            ->first();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'User tidak ditemukan.',
            ], 404);
        }

        $avatar = ! empty($user->avatar)
            ? $user->avatar
            : (! empty($user->foto_profile) ? $user->foto_profile : null);

        return response()->json([
            'success' => true,
            'session' => [
                'user_id' => (int) $user->id,
                'nama' => (string) $user->nama,
                'email' => (string) $user->email,
                'role' => (string) $user->role,
                'avatar' => $avatar,
            ],
        ]);
    }

    /**
     * Logout aplikasi & hapus remember_token bila diminta.
     */
    public function logout(Request $request): JsonResponse
    {
        $userId = (int) $request->input('user_id', 0);
        if ($userId > 0) {
            DB::table('users')
                ->where('id', $userId)
                ->update(['remember_token' => null]);
        }

        return response()->json([
            'success' => true,
            'status' => 'logged_out',
            'message' => 'Berhasil keluar.',
        ]);
    }
}
