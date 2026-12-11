<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\DesignerPendingMail;
use App\Support\RuankWebStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class RegisterDesignerController extends Controller
{
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;
    private const MAX_PORTFOLIO_PROJECTS = 3;
    private const MAX_FILES_PER_PROJECT = 5;

    private const ALLOWED_PROFESI = [
        'architect' => 'Arsitek',
        'designer' => 'Interior Designer',
        'contractor' => 'Kontraktor',
    ];

    private const DEFAULT_SPESIALISASI = [
        'Apartemen', 'Fasilitas Publik', 'Hotel', 'Industrial', 'Interior',
        'Komersial', 'Landscape', 'Mixed Use', 'Perkantoran', 'Renovasi',
        'Residensial', 'Restoran & Cafe', 'Retail', 'Villa',
    ];

    private const DEFAULT_GAYA_DESAIN = [
        'Classic', 'Industrial', 'Japandi', 'Kontemporer', 'Mediterania',
        'Minimalis', 'Modern', 'Skandinavia', 'Tropis',
    ];

    private const ALLOWED_VERIF_EXT = ['jpg', 'jpeg', 'png', 'pdf'];
    private const ALLOWED_PORTFOLIO_EXT = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx', 'ppt', 'pptx'];

    /**
     * Daftar pilihan Spesialisasi (kategori_proyek) & Gaya Desain (kategori_gaya_desain)
     * mengikuti query awal di C:\xampp3\htdocs\ruank\register.php.
     */
    public function options(): JsonResponse
    {
        $spesialisasi = $this->loadCategoryNames('kategori_proyek', self::DEFAULT_SPESIALISASI);
        $gayaDesain = $this->loadCategoryNames('kategori_gaya_desain', self::DEFAULT_GAYA_DESAIN);

        return response()->json([
            'success' => true,
            'data' => [
                'profesi' => [
                    ['kode' => 'architect', 'label' => 'Arsitek'],
                    ['kode' => 'designer', 'label' => 'Interior Designer'],
                ],
                'spesialisasi' => $spesialisasi,
                'gaya_desain' => $gayaDesain,
            ],
        ]);
    }

    /**
     * Cek ketersediaan email mengikuti logika web / client register.
     */
    public function checkEmail(Request $request): JsonResponse
    {
        // ponytail: reuse existing email availability endpoint
        return app(RegisterClientController::class)->checkEmail($request);
    }

    /**
     * Tambah kategori gaya desain custom seperti tambah_kategori.php.
     */
    public function addGayaDesain(Request $request): JsonResponse
    {
        $nama = trim((string) $request->input('nama', ''));
        if ($nama === '' || mb_strlen($nama) < 2 || mb_strlen($nama) > 80) {
            return response()->json([
                'success' => false,
                'message' => 'Nama gaya desain harus 2-80 karakter.',
            ], 422);
        }

        $canonical = $this->syncGayaDesainCategories([$nama])[0] ?? $nama;

        return response()->json([
            'success' => true,
            'nama' => $canonical,
        ]);
    }

    /**
     * Pendaftaran multi-step Arsitek & Interior Designer mengikuti proses_register_multistep.php.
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

        $sertifikasi = trim((string) $request->input('sertifikasi', ''));
        $kota = trim((string) $request->input('kota', ''));
        $tahunMulai = trim((string) $request->input('tahun_mulai', ''));

        $profesiRaw = $this->extractStringList($request->input('profesi'));
        $profesiValid = array_values(array_intersect(
            array_map('strtolower', $profesiRaw),
            array_keys(self::ALLOWED_PROFESI),
        ));

        $spesialisasiRaw = array_values(array_filter(
            $this->extractStringList($request->input('spesialisasi')),
            static fn (string $v): bool => strcasecmp($v, 'Lainnya') !== 0,
        ));
        $gayaDesainRaw = $this->extractStringList($request->input('gaya_desain'));

        $gayaLainnya = trim((string) $request->input('gaya_desain_lainnya', ''));
        if ($gayaLainnya !== '') {
            foreach ($this->extractStringList($gayaLainnya) as $extra) {
                $gayaDesainRaw[] = $extra;
            }
        }

        $termsAgreed = filter_var($request->input('terms_agreed', '1'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($request->has('terms_agreed') && $termsAgreed !== true) {
            return $this->validationError('Anda harus menyetujui Perjanjian Layanan Desain RUANK.');
        }

        $errors = [];
        $telepon = $teleponInput;

        if ($nama === '') {
            $errors[] = 'Nama wajib diisi.';
        } elseif (! $this->validatePersonName($nama)) {
            $errors[] = 'Format nama lengkap tidak valid (hanya huruf, 3-60 karakter).';
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Format email tidak valid.';
        }

        if (! $this->validatePhoneNumber($teleponInput)) {
            $errors[] = 'Nomor telepon tidak valid. Gunakan format nomor HP Indonesia aktif (contoh: 08123456789).';
        } else {
            $telepon = $this->normalizePhoneNumber($teleponInput);
        }

        if (strlen($password) < 8) {
            $errors[] = 'Password minimal 8 karakter.';
        }
        if ($password !== $konfirmasi) {
            $errors[] = 'Konfirmasi password tidak cocok.';
        }

        $bankFilled = ($namaBank !== '' ? 1 : 0) + ($nomorRekening !== '' ? 1 : 0) + ($namaPemilikRekening !== '' ? 1 : 0);
        if ($bankFilled > 0 && $bankFilled < 3) {
            $errors[] = 'Jika mengisi data rekening bank, mohon lengkapi Nama Bank, Nomor Rekening, dan Nama Pemilik Rekening.';
        } elseif ($bankFilled === 3) {
            $cleanRek = preg_replace('/[^0-9]/', '', $nomorRekening) ?? '';
            if (! preg_match('/^[0-9]{8,18}$/', $cleanRek)) {
                $errors[] = 'Nomor rekening bank harus berupa 8 hingga 18 digit angka.';
            } else {
                $nomorRekening = $cleanRek;
            }
            if (! $this->validatePersonName($namaPemilikRekening)) {
                $errors[] = 'Nama pemilik rekening bank harus berupa huruf alfabet yang valid.';
            }
        }

        if (empty($profesiValid)) {
            $errors[] = 'Pilih minimal 1 profesi.';
        }
        if ($kota === '') {
            $errors[] = 'Kota operasional wajib diisi.';
        }
        if ($tahunMulai !== '') {
            $yearInt = (int) $tahunMulai;
            if (! ctype_digit($tahunMulai) || $yearInt < 1970 || $yearInt > (int) date('Y')) {
                $errors[] = 'Tahun mulai karir tidak valid.';
            }
        }
        if (empty($spesialisasiRaw)) {
            $errors[] = 'Pilih minimal 1 spesialisasi.';
        }
        if (empty($gayaDesainRaw)) {
            $errors[] = 'Pilih minimal 1 gaya desain.';
        }

        $fileKtp = $request->file('file_ktp');
        $fileSelfie = $request->file('file_selfie');
        $fileSertifikat = $request->file('file_sertifikat');

        if (! $fileKtp instanceof UploadedFile) {
            $errors[] = 'Foto KTP wajib diupload.';
        } elseif ($msg = $this->validateUploadedFile($fileKtp, 'Foto KTP', self::ALLOWED_VERIF_EXT)) {
            $errors[] = $msg;
        }

        if (! $fileSelfie instanceof UploadedFile) {
            $errors[] = 'Selfie memegang KTP wajib diupload.';
        } elseif ($msg = $this->validateUploadedFile($fileSelfie, 'Selfie memegang KTP', self::ALLOWED_VERIF_EXT)) {
            $errors[] = $msg;
        }

        if ($fileSertifikat instanceof UploadedFile) {
            if ($msg = $this->validateUploadedFile($fileSertifikat, 'Sertifikat Keahlian', self::ALLOWED_VERIF_EXT)) {
                $errors[] = $msg;
            }
        }

        $projects = $this->extractPortfolioProjects($request, $errors);

        if (! empty($errors)) {
            return $this->validationError(implode(' ', $errors));
        }

        // Cek duplikat email (jika sudah verified tolak; jika belum verified hapus untuk daftar ulang)
        $existing = DB::table('users')->select(['id', 'is_verified'])->where('email', $email)->first();
        if ($existing && (int) $existing->is_verified === 1) {
            return response()->json([
                'success' => false,
                'status' => 'email_exists',
                'message' => 'Email sudah terdaftar dan aktif. Silakan login.',
            ], 422);
        }

        $gayaDesainCanonical = $this->syncGayaDesainCategories($gayaDesainRaw);
        $savedFilesToCleanup = [];

        try {
            $userId = DB::transaction(function () use (
                $existing,
                $nama,
                $email,
                $telepon,
                $password,
                $namaBank,
                $nomorRekening,
                $namaPemilikRekening,
                $profesiValid,
                $sertifikasi,
                $kota,
                $tahunMulai,
                $spesialisasiRaw,
                $gayaDesainCanonical,
                $projects,
                $fileKtp,
                $fileSelfie,
                $fileSertifikat,
                &$savedFilesToCleanup,
            ): int {
                if ($existing) {
                    $this->deleteUnverifiedUser((int) $existing->id);
                }

                $newUserId = (int) DB::table('users')->insertGetId([
                    'nama' => $nama,
                    'email' => $email,
                    'password' => password_hash($password, PASSWORD_BCRYPT),
                    'telepon' => $telepon,
                    'lokasi' => $kota,
                    'nama_bank' => $namaBank !== '' ? $namaBank : null,
                    'nomor_rekening' => $nomorRekening !== '' ? $nomorRekening : null,
                    'nama_pemilik_rekening' => $namaPemilikRekening !== '' ? $namaPemilikRekening : null,
                    'role' => 'professional',
                    'is_verified' => 0,
                    'referral_code' => '',
                    'referred_user_id' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (Schema::hasTable('jenis_profesi') && Schema::hasTable('professional_profesi')) {
                    $profesiIds = DB::table('jenis_profesi')
                        ->whereIn('kode', $profesiValid)
                        ->pluck('id');
                    foreach ($profesiIds as $profesiId) {
                        DB::table('professional_profesi')->insert([
                            'user_id' => $newUserId,
                            'profesi_id' => (int) $profesiId,
                        ]);
                    }
                }

                DB::table('professional_profiles')->insert([
                    'user_id' => $newUserId,
                    'sertifikasi' => $sertifikasi,
                    'pendidikan' => '',
                    'kota' => $kota,
                    'tahun_mulai' => $tahunMulai !== '' ? (int) $tahunMulai : null,
                    'tentang' => '',
                    'spesialisasi' => json_encode(array_values(array_unique($spesialisasiRaw)), JSON_UNESCAPED_UNICODE),
                    'software' => '[]',
                    'gaya_desain' => json_encode(array_values(array_unique($gayaDesainCanonical)), JSON_UNESCAPED_UNICODE),
                    'status_kurasi' => 'pending',
                ]);

                foreach ($projects as $project) {
                    $luas = $project['luas'];
                    if ($luas !== '' && ! preg_match('/m²|m2/i', $luas)) {
                        $luas .= ' m²';
                    }

                    $projectId = (int) DB::table('verifikasi_portofolio')->insertGetId([
                        'user_id' => $newUserId,
                        'project_nama' => $project['nama'],
                        'project_bg' => $project['bg'],
                        'project_lokasi' => $project['lokasi'],
                        'project_luas' => $luas,
                    ]);

                    foreach ($project['files'] as $fi => $file) {
                        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
                        $fileName = "port_{$newUserId}_{$projectId}_{$fi}_".time().".{$ext}";
                        $stored = RuankWebStorage::store(
                            $file,
                            'uploads/portfolio',
                            $fileName,
                            $savedFilesToCleanup,
                        );
                        $fileType = in_array($ext, ['jpg', 'jpeg', 'png'], true) ? 'image' : $ext;

                        DB::table('verifikasi_portofolio_files')->insert([
                            'project_id' => $projectId,
                            'file_path' => $stored,
                            'file_name' => $file->getClientOriginalName(),
                            'file_type' => $fileType,
                            'urutan' => $fi + 1,
                        ]);
                    }
                }

                $storeVerif = static function (UploadedFile $file, string $prefix) use ($newUserId, &$savedFilesToCleanup): string {
                    $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');

                    return RuankWebStorage::store(
                        $file,
                        'uploads/verifikasi',
                        "{$prefix}_{$newUserId}_".time().".{$ext}",
                        $savedFilesToCleanup,
                    );
                };

                $pathKtp = $storeVerif($fileKtp, 'ktp');
                $pathSelfie = $storeVerif($fileSelfie, 'selfie');
                $pathSertifikat = $fileSertifikat instanceof UploadedFile
                    ? $storeVerif($fileSertifikat, 'sertifikat')
                    : null;

                DB::table('professional_verifications')->insert([
                    'user_id' => $newUserId,
                    'file_ktp' => $pathKtp,
                    'file_selfie' => $pathSelfie,
                    'file_sertifikat' => $pathSertifikat,
                ]);

                return $newUserId;
            });
        } catch (\Throwable $e) {
            foreach ($savedFilesToCleanup as $path) {
                @unlink($path);
            }
            Log::error('Registrasi mitra profesional gagal', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Terjadi kesalahan saat menyimpan data pendaftaran. Silakan coba lagi.',
            ], 500);
        }

        $profesiLabels = array_map(
            static fn (string $k): string => self::ALLOWED_PROFESI[$k] ?? $k,
            $profesiValid,
        );
        $profesiStr = implode(', ', $profesiLabels);

        $mailSent = true;
        try {
            Mail::to($email, $nama)->send(new DesignerPendingMail($nama, $email, $profesiStr));
        } catch (\Throwable $e) {
            $mailSent = false;
            Log::warning('Email notifikasi kurasi gagal dikirim', ['email' => $email, 'error' => $e->getMessage()]);
        }

        return response()->json([
            'success' => true,
            'status' => 'pending_curation',
            'message' => 'Pendaftaran diterima dan sedang dalam proses kurasi tim RUANK (maks. 1x24 jam).',
            'mail_sent' => $mailSent,
            'data' => [
                'user_id' => $userId,
                'nama' => $nama,
                'email' => $email,
                'profesi' => $profesiStr,
                'profesi_codes' => $profesiValid,
                'kota' => $kota,
                'status_kurasi' => 'pending',
                'portofolio_count' => count($projects),
            ],
        ], 201);
    }

    /**
     * Status kurasi mitra profesional mengikuti menunggu_kurasi.php.
     */
    public function status(Request $request): JsonResponse
    {
        $email = trim((string) $request->query('email', ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->validationError('Email tidak valid.');
        }

        $row = DB::table('users as u')
            ->join('professional_profiles as p', 'p.user_id', '=', 'u.id')
            ->leftJoin('professional_verifications as v', 'v.user_id', '=', 'u.id')
            ->select([
                'u.id as user_id',
                'u.nama',
                'u.email',
                'p.kota',
                'p.status_kurasi',
                'v.catatan_admin',
            ])
            ->where('u.email', $email)
            ->where('u.role', 'professional')
            ->first();

        if (! $row) {
            return response()->json([
                'success' => false,
                'message' => 'Data pendaftaran profesional tidak ditemukan.',
            ], 404);
        }

        $profesiStr = '';
        if (Schema::hasTable('jenis_profesi') && Schema::hasTable('professional_profesi')) {
            $labels = DB::table('professional_profesi as pp')
                ->join('jenis_profesi as jp', 'jp.id', '=', 'pp.profesi_id')
                ->where('pp.user_id', $row->user_id)
                ->pluck('jp.label')
                ->all();
            $profesiStr = implode(', ', $labels);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'user_id' => (int) $row->user_id,
                'nama' => (string) $row->nama,
                'email' => (string) $row->email,
                'kota' => (string) $row->kota,
                'profesi' => $profesiStr,
                'status_kurasi' => (string) $row->status_kurasi,
                'catatan_admin' => $row->catatan_admin ? (string) $row->catatan_admin : null,
            ],
        ]);
    }

    /**
     * @param  array<int, string>  $fallback
     * @return array<int, string>
     */
    private function loadCategoryNames(string $table, array $fallback): array
    {
        if (! Schema::hasTable($table)) {
            return $fallback;
        }

        $rows = DB::table($table)->orderBy('nama')->pluck('nama')
            ->map(static fn ($v): string => trim((string) $v))
            ->filter(static fn (string $v): bool => $v !== '')
            ->values()
            ->all();

        return ! empty($rows) ? $rows : $fallback;
    }

    /**
     * @param  array<int, string>  $items
     * @return array<int, string>
     */
    private function syncGayaDesainCategories(array $items): array
    {
        $hasTable = Schema::hasTable('kategori_gaya_desain');
        $result = [];

        foreach ($items as $raw) {
            $name = trim($raw);
            if ($name === '') {
                continue;
            }
            if (! $hasTable) {
                $result[] = $name;
                continue;
            }

            $existing = DB::table('kategori_gaya_desain')
                ->whereRaw('LOWER(nama) = ?', [mb_strtolower($name)])
                ->value('nama');

            if ($existing) {
                $result[] = (string) $existing;
            } else {
                $slug = trim((string) preg_replace('/[^a-z0-9]+/i', '-', strtolower($name)), '-');
                DB::table('kategori_gaya_desain')->insert([
                    'nama' => $name,
                    'slug' => $slug !== '' ? $slug : uniqid('gaya-'),
                    'sumber' => 'mitra',
                ]);
                $result[] = $name;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @param  array<int, string>  $errors
     * @return array<int, array{nama: string, bg: string, lokasi: string, luas: string, files: array<int, UploadedFile>}>
     */
    private function extractPortfolioProjects(Request $request, array &$errors): array
    {
        $names = $request->input('project_nama', []);
        $bgs = $request->input('project_bg', []);
        $lokasis = $request->input('project_lokasi', []);
        $luass = $request->input('project_luas', []);

        if (! is_array($names)) {
            $names = [];
        }

        $count = min(
            self::MAX_PORTFOLIO_PROJECTS,
            max(count($names), count((array) $bgs), count((array) $lokasis), count((array) $luass)),
        );

        $nestedFiles = $request->file('project_file', []);
        $projects = [];

        for ($i = 0; $i < $count; $i++) {
            $pNama = trim((string) ($names[$i] ?? ''));
            $pBg = trim((string) ($bgs[$i] ?? ''));
            $pLokasi = trim((string) ($lokasis[$i] ?? ''));
            $pLuas = trim((string) ($luass[$i] ?? ''));

            // Terima baik `project_file[i][]` (browser FormData) maupun `project_file_i[]` (multipart mobile)
            $rawFiles = $request->file("project_file_{$i}");
            if (empty($rawFiles) && is_array($nestedFiles) && isset($nestedFiles[$i])) {
                $rawFiles = $nestedFiles[$i];
            }
            $files = [];
            if ($rawFiles instanceof UploadedFile) {
                $files = [$rawFiles];
            } elseif (is_array($rawFiles)) {
                foreach ($rawFiles as $f) {
                    if ($f instanceof UploadedFile) {
                        $files[] = $f;
                    }
                }
            }

            $anyText = $pNama !== '' || $pBg !== '' || $pLokasi !== '' || $pLuas !== '';
            $anyFile = ! empty($files);
            if (! $anyText && ! $anyFile) {
                continue;
            }

            $no = $i + 1;
            if ($pNama === '' || $pBg === '' || $pLokasi === '' || $pLuas === '') {
                $errors[] = "Project #{$no}: Lengkapi semua kolom proyek atau kosongkan semua untuk melewati.";
            }
            if (! $anyFile) {
                $errors[] = "Project #{$no}: Upload minimal 1 file portofolio.";
            }
            if (count($files) > self::MAX_FILES_PER_PROJECT) {
                $errors[] = "Project #{$no}: Maksimal ".self::MAX_FILES_PER_PROJECT.' file per proyek.';
            }

            foreach (array_slice($files, 0, self::MAX_FILES_PER_PROJECT) as $file) {
                if ($msg = $this->validateUploadedFile($file, "Project #{$no}", self::ALLOWED_PORTFOLIO_EXT)) {
                    $errors[] = $msg;
                }
            }

            $projects[] = [
                'nama' => $pNama,
                'bg' => $pBg,
                'lokasi' => $pLokasi,
                'luas' => $pLuas,
                'files' => array_slice($files, 0, self::MAX_FILES_PER_PROJECT),
            ];
        }

        return $projects;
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
            return "{$label}: Ukuran file {$file->getClientOriginalName()} melebihi 5 MB.";
        }

        return null;
    }

    private function deleteUnverifiedUser(int $userId): void
    {
        foreach (['professional_verifications', 'professional_profiles', 'professional_profesi'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('user_id', $userId)->delete();
            }
        }

        if (Schema::hasTable('verifikasi_portofolio')) {
            $projectIds = DB::table('verifikasi_portofolio')->where('user_id', $userId)->pluck('id')->all();
            if (! empty($projectIds) && Schema::hasTable('verifikasi_portofolio_files')) {
                DB::table('verifikasi_portofolio_files')->whereIn('project_id', $projectIds)->delete();
            }
            DB::table('verifikasi_portofolio')->where('user_id', $userId)->delete();
        }

        DB::table('users')->where('id', $userId)->delete();
    }

    /**
     * @return array<int, string>
     */
    private function extractStringList(mixed $input): array
    {
        if (is_array($input)) {
            $values = $input;
        } elseif (is_string($input) && trim($input) !== '') {
            $decoded = json_decode($input, true);
            $values = is_array($decoded) ? $decoded : explode(',', $input);
        } else {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn ($v): string => trim((string) $v), $values),
            static fn (string $v): bool => $v !== '',
        )));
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

