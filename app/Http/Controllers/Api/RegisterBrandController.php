<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\RuankWebStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class RegisterBrandController extends Controller
{
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const ALLOWED_CATEGORIES = [
        'Furnitur & Living',
        'Pencahayaan & Lampu',
        'Dekorasi & Soft Furnishing',
        'Sanitari & Perlengkapan Kamar Mandi',
        'Material & Finishing Arsitektur',
    ];
    private const ALLOWED_DOC_EXT = ['jpg', 'jpeg', 'png', 'pdf'];
    private const ALLOWED_LOGO_EXT = ['jpg', 'jpeg', 'png'];

    public function checkEmail(Request $request): JsonResponse
    {
        // ponytail: reuse existing email availability endpoint
        return app(RegisterClientController::class)->checkEmail($request);
    }

    /**
     * Pendaftaran multi-step Mitra Brand / Toko mengikuti proses_register_multistep.php (role = brand).
     */
    public function register(Request $request): JsonResponse
    {
        $nama = trim((string) $request->input('nama', ''));
        $email = trim((string) $request->input('email', ''));
        $teleponInput = trim((string) $request->input('telepon', ''));
        $password = (string) $request->input('password', '');
        $konfirmasi = (string) ($request->input('konfirmasi') ?? $request->input('password_confirmation', ''));

        $namaBank = trim((string) $request->input('nama_bank', ''));
        $nomorRekening = trim((string) $request->input('nomor_rekening', ''));
        $namaPemilikRekening = trim((string) $request->input('nama_pemilik_rekening', ''));

        $namaBrand = trim((string) $request->input('nama_brand', ''));
        $namaPerusahaan = trim((string) $request->input('nama_perusahaan', ''));
        $kategoriProduk = trim((string) $request->input('kategori_produk', ''));
        $teleponBisnis = trim((string) $request->input('telepon_bisnis', ''));
        $alamatBisnis = trim((string) $request->input('alamat_bisnis', ''));
        $provinsi = trim((string) $request->input('provinsi', ''));
        $kota = trim((string) ($request->input('brand_kota') ?? $request->input('kota', '')));
        $kecamatan = trim((string) $request->input('kecamatan', ''));
        $kodePos = trim((string) $request->input('kode_pos', ''));

        $rawLat = $request->input('origin_lat');
        $rawLng = $request->input('origin_lng');
        $originLat = is_numeric($rawLat) ? (float) $rawLat : null;
        $originLng = is_numeric($rawLng) ? (float) $rawLng : null;
        $isAddrVerified = ($originLat !== null && $originLng !== null) ? 1 : 0;

        $termsAgreed = filter_var($request->input('terms_agreed', '1'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($request->has('terms_agreed') && $termsAgreed !== true) {
            return $this->validationError('Anda wajib menyetujui Ketentuan Kemitraan Penjual RUANK.');
        }

        $errors = [];
        $telepon = $teleponInput;

        if ($nama === '') {
            $errors[] = 'Nama lengkap penanggung jawab wajib diisi.';
        } elseif (! $this->validatePersonName($nama)) {
            $errors[] = 'Format nama penanggung jawab tidak valid (hanya huruf, 3-60 karakter).';
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Format email tidak valid.';
        }

        if (! $this->validatePhoneNumber($teleponInput)) {
            $errors[] = 'Nomor telepon penanggung jawab tidak valid. Gunakan format nomor HP Indonesia aktif (contoh: 08123456789).';
        } else {
            $telepon = $this->normalizePhoneNumber($teleponInput);
        }

        if ($kodePos !== '' && ! preg_match('/^[1-9][0-9]{4}$/', $kodePos)) {
            $errors[] = 'Kode pos toko / gudang harus berupa 5 digit angka yang valid.';
        }

        if ($namaBank === '' || $nomorRekening === '' || $namaPemilikRekening === '') {
            $errors[] = 'Informasi rekening bank (Nama Bank, Nomor Rekening, dan Atas Nama) wajib diisi untuk pencairan saldo penjualan.';
        } else {
            $cleanRek = preg_replace('/[^0-9]/', '', $nomorRekening) ?? '';
            if (! preg_match('/^[0-9]{8,18}$/', $cleanRek)) {
                $errors[] = 'Nomor rekening bank penarikan saldo harus berupa 8 hingga 18 digit angka.';
            } else {
                $nomorRekening = $cleanRek;
            }
            if (! $this->validatePersonName($namaPemilikRekening)) {
                $errors[] = 'Nama pemilik rekening bank harus berupa nama yang valid (minimal 3 karakter).';
            }
        }

        if (strlen($password) < 6) {
            $errors[] = 'Password minimal 6 karakter.';
        }
        if ($password !== $konfirmasi) {
            $errors[] = 'Konfirmasi password tidak cocok.';
        }

        if ($namaBrand === '') {
            $errors[] = 'Nama Brand / Toko wajib diisi pada langkah 2.';
        }
        if ($kategoriProduk === '' || ! in_array($kategoriProduk, self::ALLOWED_CATEGORIES, true)) {
            $errors[] = 'Kategori produk utama wajib dipilih dari daftar resmi.';
        }

        $fileKtp = $request->file('brand_file_ktp') ?? $request->file('file_ktp');
        $fileNpwp = $request->file('file_npwp');
        $fileLogo = $request->file('file_logo');

        if (! $fileKtp instanceof UploadedFile) {
            $errors[] = 'Dokumen KTP penanggung jawab wajib diunggah.';
        } elseif ($msg = $this->validateUploadedFile($fileKtp, 'KTP Penanggung Jawab', self::ALLOWED_DOC_EXT)) {
            $errors[] = $msg;
        }

        if ($fileNpwp instanceof UploadedFile) {
            if ($msg = $this->validateUploadedFile($fileNpwp, 'NPWP', self::ALLOWED_DOC_EXT)) {
                $errors[] = $msg;
            }
        }

        if ($fileLogo instanceof UploadedFile) {
            if ($msg = $this->validateUploadedFile($fileLogo, 'Logo Brand', self::ALLOWED_LOGO_EXT)) {
                $errors[] = $msg;
            }
        }

        if (! empty($errors)) {
            return $this->validationError(implode(' ', $errors));
        }

        $existing = DB::table('users')->select(['id', 'is_verified'])->where('email', $email)->first();
        if ($existing) {
            return response()->json([
                'success' => false,
                'status' => 'email_exists',
                'message' => 'Email sudah terdaftar. Silakan login atau gunakan email lain.',
            ], 422);
        }

        $savedPaths = [];

        try {
            $userId = DB::transaction(function () use (
                $nama,
                $email,
                $telepon,
                $password,
                $namaBank,
                $nomorRekening,
                $namaPemilikRekening,
                $namaBrand,
                $namaPerusahaan,
                $kategoriProduk,
                $teleponBisnis,
                $alamatBisnis,
                $provinsi,
                $kota,
                $kecamatan,
                $kodePos,
                $originLat,
                $originLng,
                $isAddrVerified,
                $fileKtp,
                $fileNpwp,
                $fileLogo,
                &$savedPaths,
            ): int {
                $newUserId = (int) DB::table('users')->insertGetId([
                    'nama' => $nama,
                    'email' => $email,
                    'telepon' => $telepon,
                    'lokasi' => $kota !== '' ? $kota : null,
                    'password' => password_hash($password, PASSWORD_BCRYPT),
                    'nama_bank' => $namaBank,
                    'nomor_rekening' => $nomorRekening,
                    'nama_pemilik_rekening' => $namaPemilikRekening,
                    'role' => 'brand',
                    'is_verified' => 0,
                    'referral_code' => '',
                    'referred_user_id' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $storeBrandDoc = static function (UploadedFile $file, string $prefix) use (&$savedPaths): string {
                    $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
                    $fileName = $prefix.'_'.time().'_'.bin2hex(random_bytes(4)).'.'.$ext;

                    return RuankWebStorage::store(
                        $file,
                        'uploads/brand_verif',
                        $fileName,
                        $savedPaths,
                        returnFileNameOnly: true,
                    );
                };

                $ktpFileName = $storeBrandDoc($fileKtp, 'ktp');
                $npwpFileName = $fileNpwp instanceof UploadedFile ? $storeBrandDoc($fileNpwp, 'npwp') : null;
                $logoFileName = $fileLogo instanceof UploadedFile ? $storeBrandDoc($fileLogo, 'logo') : null;

                DB::table('brand_profiles')->insert([
                    'user_id' => $newUserId,
                    'nama_brand' => $namaBrand,
                    'nama_perusahaan' => $namaPerusahaan,
                    'kategori_produk' => $kategoriProduk,
                    'deskripsi' => '',
                    'telepon_bisnis' => $teleponBisnis,
                    'alamat_bisnis' => $alamatBisnis,
                    'provinsi' => $provinsi,
                    'kota' => $kota,
                    'kecamatan' => $kecamatan,
                    'kode_pos' => $kodePos,
                    'origin_lat' => $originLat,
                    'origin_lng' => $originLng,
                    'is_address_verified' => $isAddrVerified,
                    'file_ktp' => $ktpFileName,
                    'file_npwp' => $npwpFileName,
                    'file_logo' => $logoFileName,
                    'status_verifikasi' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $newUserId;
            });
        } catch (\Throwable $e) {
            foreach ($savedPaths as $path) {
                @unlink($path);
            }
            Log::error('Registrasi mitra brand gagal', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Terjadi kesalahan sistem saat menyimpan pendaftaran brand.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'status' => 'pending_verification',
            'message' => 'Pendaftaran brand berhasil dikirim dan sedang ditinjau tim RUANK (maks. 1x24 jam kerja).',
            'data' => [
                'user_id' => $userId,
                'nama' => $nama,
                'email' => $email,
                'nama_brand' => $namaBrand,
                'kategori_produk' => $kategoriProduk,
                'status_verifikasi' => 'pending',
            ],
        ], 201);
    }

    /**
     * Status verifikasi mitra brand mengikuti menunggu_verifikasi_brand.php.
     */
    public function status(Request $request): JsonResponse
    {
        $email = trim((string) $request->query('email', ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->validationError('Email tidak valid.');
        }

        if (! Schema::hasTable('brand_profiles')) {
            return response()->json(['success' => false, 'message' => 'Data brand tidak tersedia.'], 404);
        }

        $row = DB::table('users as u')
            ->join('brand_profiles as bp', 'bp.user_id', '=', 'u.id')
            ->select([
                'u.id as user_id',
                'u.nama',
                'u.email',
                'bp.nama_brand',
                'bp.kategori_produk',
                'bp.status_verifikasi',
                'bp.catatan_admin',
            ])
            ->where('u.email', $email)
            ->first();

        if (! $row) {
            return response()->json([
                'success' => false,
                'message' => 'Data pendaftaran mitra brand tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'user_id' => (int) $row->user_id,
                'nama' => (string) $row->nama,
                'email' => (string) $row->email,
                'nama_brand' => (string) $row->nama_brand,
                'kategori_produk' => (string) ($row->kategori_produk ?? 'Furnitur & Living'),
                'status_verifikasi' => (string) $row->status_verifikasi,
                'catatan_admin' => $row->catatan_admin ? (string) $row->catatan_admin : null,
            ],
        ]);
    }

    /**
     * @param  array<int, string>  $allowedExtensions
     */
    private function validateUploadedFile(UploadedFile $file, string $label, array $allowedExtensions): ?string
    {
        if (! $file->isValid()) {
            return "{$label}: File gagal diupload.";
        }

        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, $allowedExtensions, true)) {
            return "{$label}: Ekstensi .{$ext} tidak diizinkan.";
        }

        if ($file->getSize() > self::MAX_FILE_BYTES) {
            return "{$label}: Ukuran file melebihi 5 MB.";
        }

        return null;
    }

    private function validatePersonName(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z\s\.\,\']{3,60}$/', trim($name));
    }

    private function validatePhoneNumber(string $phone): bool
    {
        $clean = preg_replace('/[\s\-\(\)]+/', '', trim($phone)) ?? '';

        return (bool) preg_match('/^(?:\+62|62|0)8[1-9][0-9]{7,10}$/', $clean);
    }

    private function normalizePhoneNumber(string $phone): string
    {
        $clean = preg_replace('/[^0-9]/', '', $phone) ?? '';
        if (str_starts_with($clean, '62')) {
            return '0'.substr($clean, 2);
        }
        if (str_starts_with($clean, '8')) {
            return '0'.$clean;
        }

        return $clean;
    }

    private function validationError(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'status' => 'validation_error',
            'message' => $message,
        ], 422);
    }
}

