<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Penyimpanan file registrasi Mitra (KTP, Selfie, Sertifikat, Portofolio, NPWP, Logo)
 * ke direktori web RUANK agar langsung terbaca oleh dashboard admin web.
 *
 * - Lokal sekarang: langsung menulis ke RUANK_WEB_ROOT_PATH (C:/xampp3/htdocs/ruank).
 * - Production (ruank.co): set RUANK_WEB_UPLOAD_URL=https://ruank.co/api_upload_mobile.php di .env
 *   bila server API dan server web ruank.co terpisah (jika 1 server, cukup arahkan RUANK_WEB_ROOT_PATH).
 */
final class RuankWebStorage
{
    /**
     * Simpan file ke folder web (atau forward multipart ke ruank.co bila RUANK_WEB_UPLOAD_URL diisi).
     *
     * @param  array<int, string>  $cleanupList
     * @return string Path relatif (mis. 'uploads/verifikasi/ktp_1.jpg') atau hanya nama file jika $returnFileNameOnly = true
     */
    public static function store(
        UploadedFile $file,
        string $relativeDir,
        string $fileName,
        array &$cleanupList,
        bool $returnFileNameOnly = false,
    ): string {
        $relativeDir = trim(str_replace('\\', '/', $relativeDir), '/');
        $uploadUrl = trim((string) config('services.ruank_web.upload_url', ''));

        // Mode Production (server terpisah): kirim file lewat HTTP ke https://ruank.co/api_upload_mobile.php
        if ($uploadUrl !== '') {
            $token = (string) config('services.ruank_web.upload_token', '');
            $contents = @file_get_contents($file->getRealPath() ?: $file->getPathname());
            if ($contents === false) {
                throw new RuntimeException("Gagal membaca isi berkas {$fileName}.");
            }

            $response = Http::timeout(20)
                ->withHeaders(array_filter(['X-Ruank-Upload-Token' => $token]))
                ->attach('file', $contents, $fileName)
                ->post($uploadUrl, [
                    'dir' => $relativeDir,
                    'filename' => $fileName,
                ]);

            if (! $response->successful() || ! ($response->json('success') === true)) {
                throw new RuntimeException('Gagal meneruskan berkas ke server web RUANK.');
            }

            return $returnFileNameOnly ? $fileName : "{$relativeDir}/{$fileName}";
        }

        // Mode Lokal / Same-Host: simpan langsung ke root web C:/xampp3/htdocs/ruank/uploads/...
        $webRoot = trim((string) config('services.ruank_web.root_path', ''));
        $basePath = $webRoot !== '' ? rtrim(str_replace('\\', '/', $webRoot), '/') : public_path();
        $targetDir = $basePath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativeDir);

        if (! is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $file->move($targetDir, $fileName);
        $cleanupList[] = $targetDir.DIRECTORY_SEPARATOR.$fileName;

        return $returnFileNameOnly ? $fileName : "{$relativeDir}/{$fileName}";
    }
}

