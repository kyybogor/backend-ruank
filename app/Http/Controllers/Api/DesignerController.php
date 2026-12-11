<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DesignerController extends Controller
{
    /**
     * Daftar Arsitek & Desainer Terkurasi (`C:\xampp3\htdocs\ruank\designer.php`).
     */
    public function index(Request $request): JsonResponse
    {
        $webUrl = rtrim((string) config('services.ruank_web.web_url', 'https://ruank.co'), '/');
        $webRoot = rtrim(str_replace('\\', '/', (string) config('services.ruank_web.root_path', '')), '/');

        if (! Schema::hasTable('users') || ! Schema::hasTable('professional_profiles')) {
            return response()->json([
                'success' => true,
                'web_base_url' => $webUrl,
                'data' => [
                    'stats' => [
                        'total_designers' => 0,
                        'total_kota' => 0,
                        'total_portfolios' => 0,
                    ],
                    'cities' => [],
                    'specializations' => [],
                    'styles' => [],
                    'designers' => [],
                ],
            ]);
        }

        $selectCols = [
            'u.id as designer_id',
            'u.nama',
            'u.email',
            'u.avatar',
            'pp.sertifikasi',
            'pp.pendidikan',
            'pp.kota',
            'pp.tahun_mulai',
            'pp.tentang',
            'pp.spesialisasi',
            'pp.software',
            'pp.gaya_desain',
            'pp.status_kurasi',
        ];
        if (Schema::hasColumn('users', 'lokasi')) {
            $selectCols[] = 'u.lokasi as user_lokasi';
        }
        if (Schema::hasColumn('users', 'foto_profile')) {
            $selectCols[] = 'u.foto_profile';
        }
        if (Schema::hasColumn('users', 'created_at')) {
            $selectCols[] = 'u.created_at as member_since';
        }

        $rows = DB::table('users as u')
            ->join('professional_profiles as pp', 'pp.user_id', '=', 'u.id')
            ->select($selectCols)
            ->where('u.role', 'professional')
            ->where('u.is_verified', 1)
            ->where('pp.status_kurasi', 'approved')
            ->orderByDesc('u.id')
            ->get();

        $designerIds = $rows->pluck('designer_id')->map(static fn ($id): int => (int) $id)->all();

        // Portofolio per desainer
        $portfolioMap = [];
        $totalPortfolios = 0;
        if (! empty($designerIds) && Schema::hasTable('portfolio_projects')) {
            $hasFilesTable = Schema::hasTable('portfolio_project_files');
            $hasAfterImage = Schema::hasColumn('portfolio_projects', 'after_image');
            $pCols = ['id', 'user_id', 'project_nama', 'project_kategori'];
            if ($hasAfterImage) {
                $pCols[] = 'after_image';
            }

            $portoRows = DB::table('portfolio_projects')
                ->select($pCols)
                ->whereIn('user_id', $designerIds)
                ->where(function ($q): void {
                    $q->where('status_kurasi', 'approved')
                        ->orWhereNull('status_kurasi')
                        ->orWhere('status_kurasi', '');
                })
                ->orderByDesc('id')
                ->get();

            $portoIds = $portoRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $coverMap = [];
            if (! empty($portoIds) && $hasFilesTable) {
                $fileRows = DB::table('portfolio_project_files')
                    ->whereIn('project_id', $portoIds)
                    ->whereRaw("LOWER(file_path) NOT LIKE '%.pdf'")
                    ->orderBy('urutan')
                    ->get(['project_id', 'file_path']);
                foreach ($fileRows as $fr) {
                    $pid = (int) $fr->project_id;
                    if (! isset($coverMap[$pid])) {
                        $coverMap[$pid] = (string) ($fr->file_path ?? '');
                    }
                }
            }

            foreach ($portoRows as $p) {
                $uid = (int) $p->user_id;
                $coverUrl = $this->resolvePortfolioImageUrl(
                    $webUrl,
                    $webRoot,
                    $coverMap[(int) $p->id] ?? '',
                    (string) ($p->after_image ?? '')
                );
                $portfolioMap[$uid][] = [
                    'id' => (int) $p->id,
                    'project_nama' => trim((string) ($p->project_nama ?? '')) ?: 'Portofolio',
                    'project_kategori' => trim((string) ($p->project_kategori ?? '')) ?: 'Interior',
                    'image_url' => $coverUrl,
                ];
                $totalPortfolios++;
            }
        }

        // Profesi per desainer (sesuai profil-data.php)
        $profesiMap = [];
        if (! empty($designerIds) && Schema::hasTable('professional_profesi') && Schema::hasTable('jenis_profesi')) {
            $profRows = DB::table('professional_profesi as ppf')
                ->join('jenis_profesi as jp', 'jp.id', '=', 'ppf.profesi_id')
                ->whereIn('ppf.user_id', $designerIds)
                ->orderBy('jp.urutan')
                ->get(['ppf.user_id', 'jp.label']);
            foreach ($profRows as $pr) {
                $profesiMap[(int) $pr->user_id][] = trim((string) $pr->label);
            }
        }

        // Rating per desainer (jika tabel reviews tersedia)
        $ratingsMap = [];
        if (! empty($designerIds) && Schema::hasTable('reviews') && Schema::hasColumn('reviews', 'professional_id')) {
            $revRows = DB::table('reviews')
                ->selectRaw('professional_id, AVG(rating) as avg_rating, COUNT(*) as total_reviews')
                ->whereIn('professional_id', $designerIds)
                ->groupBy('professional_id')
                ->get();
            foreach ($revRows as $rv) {
                $ratingsMap[(int) $rv->professional_id] = [
                    'avg_rating' => round((float) $rv->avg_rating, 1),
                    'total_reviews' => (int) $rv->total_reviews,
                ];
            }
        }

        $filterCity = strtolower(trim((string) $request->query('kota', '')));
        $filterSpec = strtolower(trim((string) $request->query('spesialisasi', '')));
        $filterStyle = strtolower(trim((string) $request->query('gaya', '')));
        $searchQuery = strtolower(trim((string) $request->query('q', '')));

        $allCities = [];
        $allSpecs = [];
        $allStyles = [];
        $designers = [];

        foreach ($rows as $row) {
            $uid = (int) $row->designer_id;
            $city = trim((string) ($row->kota ?? ''));
            if ($city === '') {
                $city = trim((string) ($row->user_lokasi ?? ''));
            }
            if ($city === '') {
                $city = 'Indonesia';
            }
            $allCities[strtolower($city)] = $city;

            $specs = self::parseJsonArray($row->spesialisasi ?? '');
            foreach ($specs as $sp) {
                $allSpecs[strtolower($sp)] = $sp;
            }
            $styles = self::parseJsonArray($row->gaya_desain ?? '');
            foreach ($styles as $st) {
                $allStyles[strtolower($st)] = $st;
            }
            $softwares = self::parseJsonArray($row->software ?? '');

            $yearsExp = 0;
            if (! empty($row->tahun_mulai) && is_numeric($row->tahun_mulai)) {
                $yearsExp = max(1, (int) date('Y') - (int) $row->tahun_mulai);
            }

            $avatarRaw = trim((string) ($row->foto_profile ?? ''));
            if ($avatarRaw === '') {
                $avatarRaw = trim((string) ($row->avatar ?? ''));
            }

            $userPortos = $portfolioMap[$uid] ?? [];
            $ratingInfo = $ratingsMap[$uid] ?? ['avg_rating' => 5.0, 'total_reviews' => 0];

            $item = [
                'id' => $uid,
                'nama' => trim((string) ($row->nama ?? '')) ?: 'Desainer RUANK',
                'email' => trim((string) ($row->email ?? '')),
                'profesi' => $profesiMap[$uid] ?? [],
                'city' => $city,
                'pendidikan' => trim((string) ($row->pendidikan ?? '')),
                'sertifikasi' => trim((string) ($row->sertifikasi ?? '')),
                'tentang' => trim((string) ($row->tentang ?? '')),
                'years_exp' => $yearsExp,
                'avg_rating' => (float) $ratingInfo['avg_rating'],
                'total_reviews' => (int) $ratingInfo['total_reviews'],
                'spesialisasi' => $specs,
                'gaya_desain' => $styles,
                'software' => $softwares,
                'avatar_url' => $this->resolveAvatarUrl($webUrl, $webRoot, $avatarRaw),
                'porto_count' => count($userPortos),
                'portfolios' => array_slice($userPortos, 0, 4),
                'member_since' => ! empty($row->member_since)
                    ? date('M Y', strtotime((string) $row->member_since))
                    : null,
            ];

            if ($filterCity !== '' && strtolower($city) !== $filterCity) {
                continue;
            }
            if ($filterSpec !== '' && ! in_array($filterSpec, array_map('strtolower', $specs), true)) {
                continue;
            }
            if ($filterStyle !== '' && ! in_array($filterStyle, array_map('strtolower', $styles), true)) {
                continue;
            }
            if ($searchQuery !== '') {
                $haystack = strtolower(implode(' ', array_merge(
                    [$item['nama'], $city, $item['pendidikan'], $item['tentang']],
                    $specs,
                    $styles
                )));
                if (! str_contains($haystack, $searchQuery)) {
                    continue;
                }
            }

            $designers[] = $item;
        }

        $cities = array_values($allCities);
        sort($cities);
        $specsList = array_values($allSpecs);
        sort($specsList);
        $stylesList = array_values($allStyles);
        sort($stylesList);

        return response()->json([
            'success' => true,
            'web_base_url' => $webUrl,
            'data' => [
                'stats' => [
                    'total_designers' => count($designers),
                    'total_kota' => max(1, count($cities)),
                    'total_portfolios' => $totalPortfolios,
                ],
                'cities' => $cities,
                'specializations' => $specsList,
                'styles' => $stylesList,
                'designers' => $designers,
            ],
        ]);
    }

    /**
     * @return array<int, string>
     */
    public static function parseJsonArray(mixed $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        if (is_array($raw)) {
            return array_values(array_filter(array_map('trim', $raw)));
        }
        $str = trim((string) $raw);
        $decoded = json_decode($str, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return array_values(array_filter(array_map('trim', $decoded)));
        }

        return array_values(array_filter(array_map('trim', explode(',', $str))));
    }

    private function resolveAvatarUrl(string $webUrl, string $webRoot, string $rawAvatar): ?string
    {
        $clean = trim($rawAvatar);
        if ($clean === '') {
            return null;
        }
        if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://')) {
            return $clean;
        }
        foreach (['uploads/avatar/', 'uploads/profile/', 'uploads/', ''] as $prefix) {
            $rel = ltrim($prefix.$clean, '/');
            if ($this->webFileExists($webRoot, $rel)) {
                return $webUrl.'/'.$rel;
            }
        }

        return null;
    }

    private function resolvePortfolioImageUrl(
        string $webUrl,
        string $webRoot,
        string $coverFile,
        string $afterImage
    ): string {
        foreach ([$coverFile, $afterImage] as $candidate) {
            $clean = trim($candidate);
            if ($clean === '') {
                continue;
            }
            if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://')) {
                return $clean;
            }
            foreach (['uploads/portofolio/', 'uploads/portfolio/', 'uploads/', ''] as $prefix) {
                $rel = ltrim($prefix.$clean, '/');
                if ($this->webFileExists($webRoot, $rel)) {
                    return $webUrl.'/'.$rel;
                }
            }
        }

        return $webUrl.'/assets/img/hero_japandi_luxury.jpg';
    }

    private function webFileExists(string $webRoot, string $relativePath): bool
    {
        if ($webRoot === '') {
            return true;
        }

        return is_file($webRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, ltrim($relativePath, '/')));
    }
}

