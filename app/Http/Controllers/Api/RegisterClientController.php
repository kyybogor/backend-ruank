<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ClientOtpMail;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class RegisterClientController extends Controller
{
    private const DEFAULT_TOMTOM_API_KEY = '8UanPWBomYANtMKWFRvmRf1QGdB9HGwv';

    private const RESEND_COOLDOWN_SECONDS = 50;

    private const CITY_ALIASES = [
        'solo' => 'surakarta',
        'jogja' => 'yogyakarta',
        'yogya' => 'yogyakarta',
        'sby' => 'surabaya',
        'bdg' => 'bandung',
        'jkt' => 'jakarta',
        'smg' => 'semarang',
        'mdn' => 'medan',
        'mks' => 'makassar',
        'dps' => 'denpasar',
        'tgr' => 'tangerang',
        'bks' => 'bekasi',
        'plg' => 'palembang',
        'bpn' => 'balikpapan',
    ];

    /** @var array<int, array<string, string>>|null */
    private static ?array $cachedRegencies = null;

    /**
     * Pencarian seluruh kota/kabupaten domisili di Indonesia (514 Kab/Kota di 34 provinsi)
     * untuk dropdown registrasi client, dengan fallback ke api_address geocoding
     * bila pengguna mengetik nama kecamatan/jalan spesifik.
     */
    public function locations(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $regencies = $this->loadIndonesianRegencies();

        if ($q === '') {
            $all = array_map(static fn (array $item): array => [
                'id' => $item['id'],
                'province_id' => $item['province_id'],
                'label' => $item['label'],
                'name' => $item['city'],
                'city' => $item['city'],
                'province' => $item['province'],
                'display_title' => $item['city'],
            ], $regencies);

            return response()->json([
                'success' => true,
                'total' => count($all),
                'data' => $all,
            ]);
        }

        $matched = $this->searchIndonesianRegencies($q, $regencies);
        if (! empty($matched)) {
            return response()->json([
                'success' => true,
                'total' => count($matched),
                'data' => $matched,
            ]);
        }

        if (mb_strlen($q) < 2) {
            return response()->json([
                'success' => true,
                'total' => 0,
                'data' => [],
            ]);
        }

        // Jika tidak cocok dengan daftar Kab/Kota (mis. nama kecamatan/daerah),
        // fallback ke geocoding provider seperti api_address.php?action=search_location
        $expandedQ = $this->expandIndonesianQuery($q);
        $userLat = (float) $request->query('lat', 0);
        $userLng = (float) $request->query('lng', 0);
        $biasLat = $userLat !== 0.0 ? $userLat : -6.2088;
        $biasLng = $userLng !== 0.0 ? $userLng : 106.8456;

        $cacheKey = 'ruank_geo_'.md5(strtolower($expandedQ).'|'.round($biasLat, 2).'|'.round($biasLng, 2));

        $results = Cache::remember($cacheKey, now()->addHours(24), function () use ($expandedQ, $biasLat, $biasLng): array {
            $results = [];
            $seenCoords = [];
            $seenDisplay = [];

            $addResult = static function (array $item) use (&$results, &$seenCoords, &$seenDisplay): void {
                $coordKey = round((float) ($item['lat'] ?? 0), 4).'_'.round((float) ($item['lng'] ?? 0), 4);
                if (isset($seenCoords[$coordKey])) {
                    return;
                }

                $name = trim((string) ($item['name'] ?? ''));
                $road = trim((string) ($item['road'] ?? ''));
                $district = trim((string) ($item['district'] ?? ''));
                $subdistrict = trim((string) ($item['subdistrict'] ?? ''));
                $city = trim((string) ($item['city'] ?? ''));
                $province = trim((string) ($item['province'] ?? ''));
                $postcode = trim((string) ($item['postcode'] ?? ''));

                $displayTitle = $name;
                if ($road !== '' && $name !== '' && strcasecmp($name, $road) !== 0) {
                    if (
                        strcasecmp($name, $district) === 0
                        || strcasecmp($name, $subdistrict) === 0
                        || ($subdistrict !== '' && stripos($subdistrict, $name) !== false)
                        || strcasecmp($name, $city) === 0
                    ) {
                        $displayTitle = $name.' ('.$road.')';
                    }
                }
                if ($displayTitle === '') {
                    $displayTitle = $road !== '' ? $road : ($district !== '' ? $district : $city);
                }

                $item['display_title'] = $displayTitle;

                $dispKey = strtolower(trim($displayTitle).'|'.trim($city).'|'.trim($province).'|'.trim($postcode));
                if (isset($seenDisplay[$dispKey])) {
                    return;
                }

                $seenCoords[$coordKey] = true;
                $seenDisplay[$dispKey] = true;
                $results[] = $item;
            };

            $this->fetchTomTomLocations($expandedQ, $biasLat, $biasLng, $addResult);

            if (count($results) < 2) {
                $this->fetchPhotonLocations($expandedQ, $biasLat, $biasLng, $addResult);
            }

            if (count($results) < 2) {
                $this->fetchEsriLocations($expandedQ, $results, $addResult);
            }

            if (empty($results)) {
                $this->fetchNominatimLocations($expandedQ, $addResult);
            }

            return array_values($results);
        });

        return response()->json([
            'success' => true,
            'total' => count($results),
            'data' => $results,
        ]);
    }

    /**
     * Cek ketersediaan email sebelum register seperti api_check_email.php.
     */
    public function checkEmail(Request $request): JsonResponse
    {
        $email = trim((string) ($request->query('email') ?? $request->input('email', '')));

        if ($email === '') {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Email wajib diisi',
            ], 422);
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Format email tidak valid',
            ], 422);
        }

        $user = DB::table('users')
            ->select(['id', 'role', 'is_verified'])
            ->where('email', $email)
            ->first();

        if ($user && (int) $user->is_verified === 1) {
            return response()->json([
                'success' => true,
                'status' => 'success',
                'exists' => true,
                'role' => $user->role,
                'message' => 'Email sudah terdaftar dan aktif.',
            ]);
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'exists' => false,
            'message' => 'Email tersedia.',
        ]);
    }

    /**
     * Pendaftaran akun client baru -> simpan ke pending_users & kirim OTP email
     * mengikuti alur proses_register.php.
     */
    public function register(Request $request): JsonResponse
    {
        $nama = trim((string) $request->input('nama', ''));
        $email = trim((string) $request->input('email', ''));
        $teleponInput = trim((string) $request->input('telepon', ''));
        $password = (string) $request->input('password', '');
        $konfirmasi = (string) ($request->input('konfirmasi') ?? $request->input('password_confirmation', ''));
        $lokasi = trim((string) $request->input('lokasi', ''));
        $role = 'client';
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        $errors = [];
        $telepon = $teleponInput;

        if ($nama === '') {
            $errors[] = 'Nama wajib diisi.';
        } elseif (! $this->validatePersonName($nama)) {
            $errors[] = 'Format nama tidak valid (hanya huruf, titik, koma, petik, 3-60 karakter).';
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Format email tidak valid.';
        }

        if (! $this->validatePhoneNumber($teleponInput)) {
            $errors[] = 'Nomor telepon tidak valid. Gunakan format nomor HP Indonesia (contoh: 08123456789 atau +628123456789).';
        } else {
            $telepon = $this->normalizePhoneNumber($teleponInput, '08');
        }

        if (strlen($password) < 8) {
            $errors[] = 'Password minimal 8 karakter.';
        }

        if ($password !== $konfirmasi) {
            $errors[] = 'Konfirmasi password tidak cocok.';
        }

        if ($lokasi === '') {
            $errors[] = 'Lokasi wajib diisi.';
        } elseif (mb_strlen($lokasi) > 150) {
            $errors[] = 'Nama kota domisili maksimal 150 karakter.';
        }

        if (! empty($errors)) {
            return response()->json([
                'success' => false,
                'status' => 'validation_error',
                'message' => implode(' ', $errors),
            ], 422);
        }

        // Rate limit: maksimal 5 permintaan kirim OTP per IP dalam 10 menit
        $recentIpSends = (int) DB::table('otp_logs')
            ->where('ip_address', $ip)
            ->where('action', 'send')
            ->where('created_at', '>=', now()->subMinutes(10)->format('Y-m-d H:i:s'))
            ->count();

        if ($recentIpSends >= 5) {
            return response()->json([
                'success' => false,
                'status' => 'ratelimit',
                'message' => 'Terlalu banyak permintaan. Coba lagi 10 menit lagi.',
            ], 429);
        }

        // Cek apakah email atau telepon sudah dipakai akun yang sudah terverifikasi
        $existingUsers = DB::table('users')
            ->select(['id', 'is_verified', 'email', 'telepon'])
            ->where('email', $email)
            ->orWhere('telepon', $telepon)
            ->get();

        foreach ($existingUsers as $existingUser) {
            if ((int) $existingUser->is_verified === 1) {
                $isSameEmail = strcasecmp((string) $existingUser->email, $email) === 0;

                return response()->json([
                    'success' => false,
                    'status' => $isSameEmail ? 'email_exists' : 'phone_exists',
                    'message' => $isSameEmail
                        ? 'Email sudah terdaftar. Silakan login.'
                        : 'Nomor telepon sudah terdaftar pada akun lain.',
                ], 422);
            }
        }

        // Bersihkan pendaftaran pending sebelumnya untuk email ini
        DB::table('pending_users')->where('email', $email)->delete();

        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpExpired = now()->addMinutes(5)->format('Y-m-d H:i:s');
        $passHash = password_hash($password, PASSWORD_BCRYPT);

        DB::table('pending_users')->insert([
            'nama' => $nama,
            'email' => $email,
            'password' => $passHash,
            'telepon' => $telepon,
            'lokasi' => $lokasi,
            'nama_bank' => null,
            'nomor_rekening' => null,
            'nama_pemilik_rekening' => null,
            'role' => $role,
            'otp_code' => $otp,
            'otp_expired' => $otpExpired,
            'otp_attempt' => 0,
            'otp_locked_until' => null,
            'created_at' => now(),
        ]);

        try {
            Mail::to($email, $nama)->send(new ClientOtpMail($nama, $otp, false));
        } catch (\Throwable $e) {
            DB::table('pending_users')->where('email', $email)->delete();

            return response()->json([
                'success' => false,
                'status' => 'email_failed',
                'message' => 'Gagal mengirim email verifikasi: '.$e->getMessage(),
            ], 500);
        }

        DB::table('otp_logs')->insert([
            'email' => $email,
            'ip_address' => $ip,
            'action' => 'send',
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'status' => 'otp_sent',
            'message' => 'Kode OTP berhasil dikirim ke email kamu.',
            'email' => $email,
            'nama' => $nama,
            'role' => $role,
            'resend_cooldown_seconds' => self::RESEND_COOLDOWN_SECONDS,
        ]);
    }

    /**
     * Validasi OTP email client -> pindahkan data dari pending_users ke users
     * mengikuti alur proses_verifikasi.php.
     */
    public function verifyOtp(Request $request): JsonResponse
    {
        $email = trim((string) $request->input('email', ''));
        $otp = trim((string) $request->input('otp', ''));
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'success' => false,
                'error_code' => 'sesi_habis',
                'message' => 'Sesi pendaftaran habis. Silakan daftar ulang.',
            ], 422);
        }

        if ($otp === '') {
            return response()->json([
                'success' => false,
                'error_code' => 'kosong',
                'message' => 'Kode OTP tidak boleh kosong.',
            ], 422);
        }

        $pending = DB::table('pending_users')
            ->where('email', $email)
            ->first();

        if (! $pending) {
            return response()->json([
                'success' => false,
                'error_code' => 'sesi_habis',
                'message' => 'Sesi pendaftaran habis. Silakan daftar ulang.',
            ], 404);
        }

        // Cek status kunci jika sebelumnya salah 5x
        if (! empty($pending->otp_locked_until)) {
            $lockedUntil = Carbon::parse($pending->otp_locked_until);
            if (now()->lt($lockedUntil)) {
                $sisaMenit = (int) ceil(now()->diffInSeconds($lockedUntil) / 60);

                return response()->json([
                    'success' => false,
                    'error_code' => 'terkunci',
                    'message' => "Terlalu banyak percobaan salah. Coba lagi {$sisaMenit} menit lagi.",
                    'menit' => $sisaMenit,
                ], 429);
            }

            DB::table('pending_users')
                ->where('email', $email)
                ->update([
                    'otp_attempt' => 0,
                    'otp_locked_until' => null,
                ]);
            $pending->otp_attempt = 0;
            $pending->otp_locked_until = null;
        }

        // Cek kedaluwarsa OTP (5 menit)
        if (Carbon::parse($pending->otp_expired)->lt(now())) {
            DB::table('otp_logs')->insert([
                'email' => $email,
                'ip_address' => $ip,
                'action' => 'expired',
                'created_at' => now(),
            ]);

            return response()->json([
                'success' => false,
                'error_code' => 'expired',
                'message' => 'Kode OTP sudah kadaluarsa. Silakan kirim ulang.',
            ], 422);
        }

        // Bandingkan kode OTP
        if ($otp !== (string) $pending->otp_code) {
            $attempt = (int) $pending->otp_attempt + 1;

            if ($attempt >= 5) {
                $lockUntil = now()->addMinutes(15)->format('Y-m-d H:i:s');
                DB::table('pending_users')
                    ->where('email', $email)
                    ->update([
                        'otp_attempt' => $attempt,
                        'otp_locked_until' => $lockUntil,
                    ]);

                DB::table('otp_logs')->insert([
                    'email' => $email,
                    'ip_address' => $ip,
                    'action' => 'verify_fail',
                    'created_at' => now(),
                ]);

                return response()->json([
                    'success' => false,
                    'error_code' => 'terkunci',
                    'message' => 'Terlalu banyak percobaan salah. Coba lagi 15 menit lagi.',
                    'menit' => 15,
                ], 429);
            }

            DB::table('pending_users')
                ->where('email', $email)
                ->update(['otp_attempt' => $attempt]);

            DB::table('otp_logs')->insert([
                'email' => $email,
                'ip_address' => $ip,
                'action' => 'verify_fail',
                'created_at' => now(),
            ]);

            $sisa = 5 - $attempt;

            return response()->json([
                'success' => false,
                'error_code' => 'otp',
                'message' => "Kode OTP salah. Sisa percobaan: {$sisa} kali.",
                'sisa' => $sisa,
            ], 422);
        }

        // Pastikan email belum diaktifkan oleh request paralel
        $alreadyActive = DB::table('users')
            ->where('email', $pending->email)
            ->where('is_verified', 1)
            ->exists();

        if ($alreadyActive) {
            DB::table('pending_users')->where('email', $email)->delete();

            return response()->json([
                'success' => false,
                'error_code' => 'sudah_terdaftar',
                'message' => 'Email sudah terdaftar. Silakan login.',
            ], 409);
        }

        // OTP valid -> pindahkan data ke tabel users
        try {
            $newUserId = DB::transaction(function () use ($pending, $email, $ip): int {
                $id = (int) DB::table('users')->insertGetId([
                    'nama' => $pending->nama,
                    'email' => $pending->email,
                    'password' => $pending->password,
                    'telepon' => $pending->telepon,
                    'lokasi' => $pending->lokasi,
                    'nama_bank' => $pending->nama_bank,
                    'nomor_rekening' => $pending->nomor_rekening,
                    'nama_pemilik_rekening' => $pending->nama_pemilik_rekening,
                    'role' => $pending->role,
                    'is_verified' => 1,
                    'referral_code' => '',
                    'referred_user_id' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('pending_users')->where('email', $email)->delete();

                DB::table('otp_logs')->insert([
                    'email' => $email,
                    'ip_address' => $ip,
                    'action' => 'verify_success',
                    'created_at' => now(),
                ]);

                return $id;
            });
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'error_code' => 'sistem',
                'message' => 'Terjadi kesalahan sistem saat menyimpan data akun.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'status' => 'verified',
            'message' => 'Email berhasil diverifikasi.',
            'nama' => (string) $pending->nama,
            'role' => (string) $pending->role,
            'session' => [
                'user_id' => $newUserId,
                'nama' => (string) $pending->nama,
                'email' => (string) $pending->email,
                'role' => (string) $pending->role,
                'avatar' => null,
                'remember_token' => null,
            ],
        ]);
    }

    /**
     * Kirim ulang kode OTP verifikasi email mengikuti alur resend_otp.php.
     */
    public function resendOtp(Request $request): JsonResponse
    {
        $email = trim((string) $request->input('email', ''));
        $ip = (string) ($request->ip() ?: '127.0.0.1');

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'success' => false,
                'error_code' => 'sesi_habis',
                'message' => 'Sesi pendaftaran habis. Silakan daftar ulang.',
            ], 422);
        }

        // Rate limit per IP: max 5x kirim dalam 30 menit
        $ipCount = (int) DB::table('otp_logs')
            ->where('ip_address', $ip)
            ->where('action', 'send')
            ->where('created_at', '>=', now()->subMinutes(30)->format('Y-m-d H:i:s'))
            ->count();

        if ($ipCount >= 5) {
            return response()->json([
                'success' => false,
                'error_code' => 'ratelimit',
                'message' => 'Terlalu banyak permintaan OTP. Coba lagi 30 menit lagi.',
            ], 429);
        }

        // Rate limit per email: minimal 1 menit antar kirim
        $emailCount = (int) DB::table('otp_logs')
            ->where('email', $email)
            ->where('action', 'send')
            ->where('created_at', '>=', now()->subMinute()->format('Y-m-d H:i:s'))
            ->count();

        if ($emailCount >= 1) {
            return response()->json([
                'success' => false,
                'error_code' => 'toofast',
                'message' => 'Tunggu 1 menit sebelum meminta kode OTP baru.',
            ], 429);
        }

        $pending = DB::table('pending_users')
            ->select(['id', 'nama'])
            ->where('email', $email)
            ->first();

        if (! $pending) {
            return response()->json([
                'success' => false,
                'error_code' => 'sesi_habis',
                'message' => 'Sesi pendaftaran habis. Silakan daftar ulang.',
            ], 404);
        }

        $nama = (string) $pending->nama;
        $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpExpired = now()->addMinutes(5)->format('Y-m-d H:i:s');

        DB::table('pending_users')
            ->where('email', $email)
            ->update([
                'otp_code' => $otp,
                'otp_expired' => $otpExpired,
                'otp_attempt' => 0,
                'otp_locked_until' => null,
            ]);

        try {
            Mail::to($email, $nama)->send(new ClientOtpMail($nama, $otp, true));
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'error_code' => 'email_gagal',
                'message' => 'Gagal mengirim email. Periksa koneksi dan coba lagi.',
            ], 500);
        }

        DB::table('otp_logs')->insert([
            'email' => $email,
            'ip_address' => $ip,
            'action' => 'send',
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'status' => 'otp_resent',
            'message' => 'Kode OTP baru berhasil dikirim ulang.',
            'email' => $email,
            'resend_cooldown_seconds' => self::RESEND_COOLDOWN_SECONDS,
        ]);
    }

    /**
     * Memuat seluruh 514 Kabupaten/Kota Indonesia dari resources/data/indonesia_regencies.json.
     *
     * @return array<int, array<string, string>>
     */
    private function loadIndonesianRegencies(): array
    {
        if (self::$cachedRegencies !== null) {
            return self::$cachedRegencies;
        }

        $path = resource_path('data/indonesia_regencies.json');
        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            return [];
        }

        self::$cachedRegencies = $decoded;

        return self::$cachedRegencies;
    }

    /**
     * Cari Kabupaten/Kota Indonesia yang cocok beserta peringkat relevansi.
     *
     * @param  array<int, array<string, string>>  $regencies
     * @return array<int, array<string, string>>
     */
    private function searchIndonesianRegencies(string $query, array $regencies): array
    {
        $needle = strtolower(trim($query));
        $normalizedNeedle = self::CITY_ALIASES[$needle] ?? $needle;

        $scored = [];
        foreach ($regencies as $index => $item) {
            $city = (string) ($item['city'] ?? '');
            $province = (string) ($item['province'] ?? '');
            $label = (string) ($item['label'] ?? '');

            $cityLower = strtolower($city);
            $cityClean = strtolower((string) preg_replace('/^(?:kota|kab\.?)\s+(?:adm\.\s+)?/i', '', $city));
            $provLower = strtolower($province);

            $score = null;
            if ($cityLower === $normalizedNeedle || $cityClean === $normalizedNeedle) {
                $score = 0;
            } elseif (str_starts_with($cityClean, $normalizedNeedle) || str_starts_with($cityLower, $normalizedNeedle)) {
                $score = 1;
            } elseif (str_contains($cityLower, $normalizedNeedle)) {
                $score = 2;
            } elseif (str_contains($provLower, $normalizedNeedle)) {
                $score = 3;
            }

            if ($score !== null) {
                $scored[] = [
                    'score' => $score,
                    'order' => $index,
                    'item' => [
                        'id' => (string) ($item['id'] ?? ''),
                        'province_id' => (string) ($item['province_id'] ?? ''),
                        'label' => $label,
                        'name' => $city,
                        'city' => $city,
                        'province' => $province,
                        'display_title' => $city,
                    ],
                ];
            }
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $a['score'] <=> $b['score'];
            }

            return $a['order'] <=> $b['order'];
        });

        return array_map(static fn (array $entry): array => $entry['item'], $scored);
    }

    private function validatePersonName(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z\s\.\,\']{3,60}$/', trim($name));
    }

    private function validatePhoneNumber(string $phone): bool
    {
        $trimmed = trim($phone);
        $hasPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/[^0-9]/', '', $trimmed) ?? '';
        $cleaned = $hasPlus ? '+'.$digits : $digits;

        return (bool) preg_match('/^(?:\+62|62|0)8[1-9][0-9]{7,10}$/', $cleaned);
    }

    private function normalizePhoneNumber(string $phone, string $targetPrefix = '08'): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '62')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if ($targetPrefix === '+62') {
            return '+62'.$digits;
        }
        if ($targetPrefix === '62') {
            return '62'.$digits;
        }

        return '0'.$digits;
    }

    private function expandIndonesianQuery(string $query): string
    {
        $replacements = [
            '/\bsmkn\s*(\d+)/i' => 'SMK Negeri $1',
            '/\bsman\s*(\d+)/i' => 'SMA Negeri $1',
            '/\bsmpn\s*(\d+)/i' => 'SMP Negeri $1',
            '/\bsdn\s*(\d+)/i' => 'SD Negeri $1',
            '/\bsmkn\b/i' => 'SMK Negeri',
            '/\bsman\b/i' => 'SMA Negeri',
            '/\bsmpn\b/i' => 'SMP Negeri',
            '/\bsdn\b/i' => 'SD Negeri',
            '/\bjl\b\.?/i' => 'Jalan',
            '/\bjln\b\.?/i' => 'Jalan',
            '/\bgg\b\.?/i' => 'Gang',
            '/\brs\b\.?/i' => 'Rumah Sakit',
            '/\brsud\b\.?/i' => 'RSUD',
            '/\bperum\b\.?/i' => 'Perumahan',
            '/\bkomp\b\.?/i' => 'Komplek',
            '/\bkav\b\.?/i' => 'Kavling',
            '/\bkp\b\.?/i' => 'Kampung',
        ];

        return (string) preg_replace(array_keys($replacements), array_values($replacements), $query);
    }

    private function fetchTomTomLocations(string $expandedQ, float $biasLat, float $biasLng, callable $addResult): void
    {
        $apiKey = (string) env('TOMTOM_API_KEY', self::DEFAULT_TOMTOM_API_KEY);
        if ($apiKey === '') {
            return;
        }

        try {
            $response = Http::timeout(3)
                ->withHeaders(['User-Agent' => 'RUANK-Marketplace/1.0'])
                ->get('https://api.tomtom.com/search/2/search/'.rawurlencode($expandedQ).'.json', [
                    'key' => $apiKey,
                    'countrySet' => 'ID',
                    'lat' => $biasLat,
                    'lon' => $biasLng,
                    'limit' => 8,
                ]);

            if (! $response->successful()) {
                return;
            }

            $items = $response->json('results', []);
            if (! is_array($items)) {
                return;
            }

            foreach ($items as $item) {
                $poi = $item['poi'] ?? [];
                $addr = $item['address'] ?? [];
                $pos = $item['position'] ?? [];

                $name = trim((string) ($poi['name'] ?? ($addr['streetNameAndNumber'] ?? ($addr['streetName'] ?? ''))));
                $road = trim((string) ($addr['streetNameAndNumber'] ?? ($addr['streetName'] ?? '')));
                $subdistrict = trim((string) ($addr['municipalitySecondarySubdivision'] ?? ''));
                $district = trim((string) ($addr['municipalitySubdivision'] ?? $subdistrict));
                $city = trim((string) ($addr['municipality'] ?? ''));
                $province = trim((string) ($addr['countrySubdivision'] ?? ($addr['countrySubdivisionName'] ?? '')));
                $postcode = trim((string) ($addr['postalCode'] ?? ''));
                $label = trim((string) ($addr['freeformAddress'] ?? implode(', ', array_filter([$name, $road, $district, $city, $province]))));

                $addResult([
                    'label' => $label,
                    'name' => $name !== '' ? $name : $label,
                    'road' => $road !== '' ? $road : $name,
                    'subdistrict' => $subdistrict,
                    'district' => $district !== '' ? $district : $name,
                    'city' => $city,
                    'province' => $province,
                    'postcode' => $postcode,
                    'lat' => (float) ($pos['lat'] ?? 0),
                    'lng' => (float) ($pos['lon'] ?? 0),
                ]);
            }
        } catch (\Throwable) {
            // Lanjut ke provider cadangan bila timeout/offline
        }
    }

    private function fetchPhotonLocations(string $expandedQ, float $biasLat, float $biasLng, callable $addResult): void
    {
        try {
            $response = Http::timeout(2)
                ->withHeaders(['User-Agent' => 'RUANK-Marketplace/1.0'])
                ->get('https://photon.komoot.io/api/', [
                    'q' => $expandedQ,
                    'limit' => 8,
                    'lat' => $biasLat,
                    'lon' => $biasLng,
                ]);

            if (! $response->successful()) {
                return;
            }

            $features = $response->json('features', []);
            if (! is_array($features)) {
                return;
            }

            foreach ($features as $feature) {
                $prop = $feature['properties'] ?? [];
                $geom = $feature['geometry']['coordinates'] ?? [0, 0];
                $country = strtolower((string) ($prop['countrycode'] ?? $prop['country'] ?? ''));
                if ($country !== '' && $country !== 'id' && $country !== 'indonesia') {
                    continue;
                }

                $name = trim((string) ($prop['name'] ?? ''));
                $street = trim((string) ($prop['street'] ?? ''));
                $district = trim((string) ($prop['district'] ?? ($prop['locality'] ?? '')));
                $city = trim((string) ($prop['city'] ?? ($prop['county'] ?? '')));
                $state = trim((string) ($prop['state'] ?? ''));
                $postcode = trim((string) ($prop['postcode'] ?? ''));

                $mainTitle = $name !== '' ? $name : ($street !== '' ? $street : $district);
                $labelParts = array_filter([$name, $street, $district, $city, $state, $postcode]);
                $label = implode(', ', array_unique($labelParts));

                $addResult([
                    'label' => $label,
                    'name' => $mainTitle,
                    'road' => $street !== '' ? $street : $name,
                    'district' => $district !== '' ? $district : $name,
                    'city' => $city,
                    'province' => $state,
                    'postcode' => $postcode,
                    'lat' => (float) ($geom[1] ?? 0),
                    'lng' => (float) ($geom[0] ?? 0),
                ]);
            }
        } catch (\Throwable) {
            // Lanjut ke provider cadangan
        }
    }

    private function fetchEsriLocations(string $expandedQ, array &$results, callable $addResult): void
    {
        try {
            $response = Http::timeout(2)
                ->withHeaders(['User-Agent' => 'RUANK-Marketplace/1.0'])
                ->get('https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates', [
                    'SingleLine' => $expandedQ,
                    'sourceCountry' => 'IDN',
                    'maxLocations' => 6,
                    'outFields' => 'Match_addr,PlaceName,Address,City,Subregion,Region,Postal,District,Neighborhood',
                    'f' => 'json',
                ]);

            if (! $response->successful()) {
                return;
            }

            $candidates = $response->json('candidates', []);
            if (! is_array($candidates)) {
                return;
            }

            foreach ($candidates as $candidate) {
                $score = (float) ($candidate['score'] ?? 0);
                if ($score < 85 && ! empty($results)) {
                    continue;
                }

                $attrs = $candidate['attributes'] ?? [];
                $loc = $candidate['location'] ?? [];

                $name = trim((string) ($attrs['PlaceName'] ?? ($attrs['Address'] ?? ($attrs['Match_addr'] ?? ''))));
                $road = trim((string) ($attrs['Address'] ?? ''));
                $district = trim((string) ($attrs['City'] ?? ($attrs['District'] ?? ($attrs['Neighborhood'] ?? ''))));
                $city = trim((string) ($attrs['Subregion'] ?? ''));
                $province = trim((string) ($attrs['Region'] ?? ''));
                $postcode = trim((string) ($attrs['Postal'] ?? ''));
                $fullAddress = trim((string) ($candidate['address'] ?? $name));

                $labelParts = array_filter([$name, $district, $city, $province, $postcode]);
                $label = implode(', ', array_unique($labelParts));
                if ($label === '') {
                    $label = $fullAddress;
                }

                $addResult([
                    'label' => $label,
                    'name' => $name !== '' ? $name : $fullAddress,
                    'road' => $road,
                    'district' => $district,
                    'city' => $city,
                    'province' => $province,
                    'postcode' => $postcode,
                    'lat' => (float) ($loc['y'] ?? 0),
                    'lng' => (float) ($loc['x'] ?? 0),
                ]);
            }
        } catch (\Throwable) {
            // Lanjut ke provider cadangan
        }
    }

    private function fetchNominatimLocations(string $expandedQ, callable $addResult): void
    {
        try {
            $response = Http::timeout(3)
                ->withHeaders(['User-Agent' => 'RUANK-Marketplace/1.0'])
                ->get('https://nominatim.openstreetmap.org/search', [
                    'countrycodes' => 'id',
                    'format' => 'json',
                    'addressdetails' => 1,
                    'limit' => 8,
                    'q' => $expandedQ,
                ]);

            if (! $response->successful()) {
                return;
            }

            $items = $response->json();
            if (! is_array($items)) {
                return;
            }

            foreach ($items as $item) {
                $addr = $item['address'] ?? [];
                $district = (string) ($addr['suburb'] ?? ($addr['city_district'] ?? ($addr['district'] ?? ($addr['village'] ?? ''))));
                $city = (string) ($addr['city'] ?? ($addr['county'] ?? ($addr['municipality'] ?? '')));
                $province = (string) ($addr['state'] ?? '');
                $postcode = (string) ($addr['postcode'] ?? '');
                $road = (string) ($addr['road'] ?? ($addr['pedestrian'] ?? ''));

                $addResult([
                    'label' => (string) ($item['display_name'] ?? $expandedQ),
                    'name' => (string) ($item['name'] ?? $district),
                    'road' => $road !== '' ? $road : (string) ($item['name'] ?? ''),
                    'district' => $district,
                    'city' => $city,
                    'province' => $province,
                    'postcode' => $postcode,
                    'lat' => (float) ($item['lat'] ?? 0),
                    'lng' => (float) ($item['lon'] ?? 0),
                ]);
            }
        } catch (\Throwable) {
            // Abaikan bila offline
        }
    }
}
