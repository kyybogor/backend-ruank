<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DesignBuildController extends Controller
{
    private const DEFAULT_PROJECT_IMAGES = [
        'assets/img/hero_japandi_luxury.jpg',
        'assets/img/cat_kitchen.jpg',
        'assets/img/hero_luxury_architectural.jpg',
        'assets/img/dining_warm_luxury.jpg',
        'assets/img/cat_office.jpg',
        'assets/img/cat_cafe.jpg',
    ];

    /**
     * Endpoint beranda Design & Build (`C:\xampp3\htdocs\ruank\index.php`):
     * mengembalikan statistik, mitra brand, portofolio desainer, dan proyek tersedia dari database web.
     */
    public function home(): JsonResponse
    {
        $webUrl = rtrim((string) config('services.ruank_web.web_url', 'https://ruank.co'), '/');
        $webRoot = rtrim(str_replace('\\', '/', (string) config('services.ruank_web.root_path', '')), '/');

        $totalDesigners = 500;
        if (Schema::hasTable('users')) {
            $query = DB::table('users as u');
            if (Schema::hasTable('professional_profiles')) {
                $query->leftJoin('professional_profiles as pp', 'pp.user_id', '=', 'u.id')
                    ->where(function ($q): void {
                        $q->where('pp.status_kurasi', 'approved')->orWhere('u.is_verified', 1);
                    });
            } else {
                $query->where('u.is_verified', 1);
            }
            $count = (int) $query->where('u.role', 'professional')->count();
            if ($count > 0) {
                $totalDesigners = max(500, $count);
            }
        }

        $totalOpenProjects = 1200;
        if (Schema::hasTable('atelier_projects')) {
            $count = (int) DB::table('atelier_projects')
                ->where(function ($q): void {
                    $q->where('is_draft', 0)->orWhereNull('is_draft');
                })
                ->count();
            if ($count > 0) {
                $totalOpenProjects = max(1200, $count);
            }
        }

        return response()->json([
            'success' => true,
            'web_base_url' => $webUrl,
            'data' => [
                'stats' => [
                    'total_designers' => $totalDesigners,
                    'total_projects' => $totalOpenProjects,
                    'rating' => 4.8,
                    'recommendation_percent' => 95,
                ],
                'hero' => [
                    'image_url' => $this->toWebUrl($webUrl, 'assets/img/hero_japandi_luxury.jpg'),
                ],
                'brand_partners' => $this->loadBrandPartners($webUrl, $webRoot),
                'portfolios' => $this->loadPortfolios($webUrl, $webRoot),
                'projects' => $this->loadOpenProjects($webUrl, $webRoot),
            ],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadBrandPartners(string $webUrl, string $webRoot): array
    {
        if (Schema::hasTable('brand_partners')) {
            $rows = DB::table('brand_partners')
                ->where('is_active', 1)
                ->orderBy('urutan')
                ->orderByDesc('id')
                ->get();

            if ($rows->isNotEmpty()) {
                return $rows->map(function ($row) use ($webUrl, $webRoot): array {
                    $logoRel = trim((string) ($row->logo_gambar ?? ''));
                    $logoUrl = ($logoRel !== '' && $this->webFileExists($webRoot, $logoRel))
                        ? $this->toWebUrl($webUrl, $logoRel)
                        : null;

                    return [
                        'id' => (int) $row->id,
                        'nama_brand' => (string) $row->nama_brand,
                        'logo_url' => $logoUrl,
                    ];
                })->all();
            }
        }

        return [
            ['id' => 1, 'nama_brand' => 'NICOS Interior', 'logo_url' => $this->toWebUrl($webUrl, 'assets/img/NICOS.png')],
            ['id' => 2, 'nama_brand' => 'PRIMAX', 'logo_url' => $this->toWebUrl($webUrl, 'assets/img/PRIMAX.png')],
            ['id' => 3, 'nama_brand' => 'STEVSOFT', 'logo_url' => $this->toWebUrl($webUrl, 'assets/img/STEVSOFT_dark.png')],
            ['id' => 4, 'nama_brand' => 'VIMMA Atelier', 'logo_url' => $this->toWebUrl($webUrl, 'assets/img/VIMMA_dark.png')],
            ['id' => 5, 'nama_brand' => 'Architect Studio', 'logo_url' => $this->toWebUrl($webUrl, 'assets/img/architect.png')],
            ['id' => 6, 'nama_brand' => 'Echo Water', 'logo_url' => $this->toWebUrl($webUrl, 'assets/img/echowater.png')],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadPortfolios(string $webUrl, string $webRoot): array
    {
        if (! Schema::hasTable('portfolio_projects') || ! Schema::hasTable('users')) {
            return [];
        }

        $hasFilesTable = Schema::hasTable('portfolio_project_files');
        $rows = DB::table('portfolio_projects as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->select([
                'p.id',
                'p.project_nama',
                'p.project_kategori',
                'p.project_lokasi',
                'p.project_luas',
                'p.project_tahun',
                'u.id as designer_id',
                'u.nama as designer_nama',
                'u.avatar as designer_avatar',
            ])
            ->where(function ($q): void {
                $q->where('p.status_kurasi', 'approved')
                    ->orWhereNull('p.status_kurasi')
                    ->orWhere('p.status_kurasi', '');
            })
            ->orderByDesc('p.id')
            ->limit(12)
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $coverRel = null;
            if ($hasFilesTable) {
                $files = DB::table('portfolio_project_files')
                    ->where('project_id', $row->id)
                    ->whereRaw("LOWER(file_path) NOT LIKE '%.pdf'")
                    ->orderBy('urutan')
                    ->get(['file_path', 'tipe_file']);

                $picked = $files->sortBy(static function ($f): int {
                    return match ((string) ($f->tipe_file ?? '')) {
                        'cover' => 1,
                        'after' => 2,
                        'gallery' => 3,
                        'before' => 4,
                        default => 5,
                    };
                })->first();

                if ($picked) {
                    $fName = trim((string) $picked->file_path);
                    if ($fName !== '') {
                        if ($this->webFileExists($webRoot, 'uploads/portofolio/'.$fName)) {
                            $coverRel = 'uploads/portofolio/'.$fName;
                        } elseif ($this->webFileExists($webRoot, 'uploads/portfolio/'.$fName)) {
                            $coverRel = 'uploads/portfolio/'.$fName;
                        } elseif ($this->webFileExists($webRoot, $fName)) {
                            $coverRel = $fName;
                        } elseif ($webRoot === '') {
                            $coverRel = str_starts_with($fName, 'uploads/') ? $fName : 'uploads/portofolio/'.$fName;
                        }
                    }
                }
            }

            if ($coverRel === null) {
                continue;
            }

            $avatarRel = $this->resolveUserAvatar($webRoot, (string) ($row->designer_avatar ?? ''));
            $metaParts = array_filter([
                trim((string) ($row->project_lokasi ?? '')),
                trim((string) ($row->project_luas ?? '')),
                trim((string) ($row->project_tahun ?? '')),
            ]);

            $result[] = [
                'id' => (int) $row->id,
                'project_nama' => (string) $row->project_nama,
                'kategori' => trim((string) ($row->project_kategori ?? '')) ?: 'Desain Interior',
                'meta' => ! empty($metaParts) ? implode(' · ', $metaParts) : 'Karya Desainer',
                'designer_id' => (int) $row->designer_id,
                'designer_nama' => (string) $row->designer_nama,
                'designer_avatar_url' => $avatarRel !== null ? $this->toWebUrl($webUrl, $avatarRel) : null,
                'image_url' => $this->toWebUrl($webUrl, $coverRel),
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadOpenProjects(string $webUrl, string $webRoot): array
    {
        if (! Schema::hasTable('atelier_projects')) {
            return [];
        }

        $hasFilesTable = Schema::hasTable('atelier_project_files');
        $rows = DB::table('atelier_projects as ap')
            ->select([
                'ap.id',
                'ap.project_title',
                'ap.kategori',
                'ap.lokasi',
                'ap.project_city',
                'ap.project_budget',
                'ap.budget_min',
                'ap.budget_max',
                'ap.project_thumbnail',
                'ap.project_status',
                'ap.luas',
            ])
            ->where(function ($q): void {
                $q->where('ap.is_draft', 0)->orWhereNull('ap.is_draft');
            })
            ->orderByDesc('ap.id')
            ->limit(6)
            ->get();

        $list = [];
        foreach ($rows as $idx => $row) {
            $imgRel = self::DEFAULT_PROJECT_IMAGES[$idx % count(self::DEFAULT_PROJECT_IMAGES)];
            $thumb = trim((string) ($row->project_thumbnail ?? ''));

            if ($thumb !== '' && ($webRoot === '' || $this->webFileExists($webRoot, 'uploads/project/'.$thumb))) {
                $imgRel = str_starts_with($thumb, 'uploads/') ? $thumb : 'uploads/project/'.$thumb;
            } elseif ($hasFilesTable) {
                $fileRow = DB::table('atelier_project_files')
                    ->where('project_id', $row->id)
                    ->orderBy('urutan')
                    ->value('file_path');
                $fileName = trim((string) ($fileRow ?? ''));
                if ($fileName !== '' && ($webRoot === '' || $this->webFileExists($webRoot, 'uploads/project/'.$fileName))) {
                    $imgRel = str_starts_with($fileName, 'uploads/') ? $fileName : 'uploads/project/'.$fileName;
                }
            }

            $budgetText = 'Estimasi Terbuka';
            if (! empty($row->project_budget)) {
                $budgetText = (string) $row->project_budget;
            } elseif (! empty($row->budget_min) && ! empty($row->budget_max)) {
                $budgetText = 'Rp '.number_format((float) $row->budget_min, 0, ',', '.').' – '.number_format((float) $row->budget_max, 0, ',', '.');
            } elseif (! empty($row->budget_min)) {
                $budgetText = 'Rp '.number_format((float) $row->budget_min, 0, ',', '.');
            }

            $city = trim((string) ($row->lokasi ?? '')) ?: (trim((string) ($row->project_city ?? '')) ?: 'Indonesia');
            $kat = trim((string) ($row->kategori ?? '')) ?: 'Arsitektur';

            $list[] = [
                'id' => (int) $row->id,
                'project_title' => (string) $row->project_title,
                'kategori' => ucwords($kat),
                'city' => $city,
                'budget_display' => $budgetText,
                'status' => (string) ($row->project_status ?? 'open'),
                'luas' => $row->luas ? (string) $row->luas : null,
                'image_url' => $this->toWebUrl($webUrl, $imgRel),
            ];
        }

        return $list;
    }

    private function resolveUserAvatar(string $webRoot, string $avatar): ?string
    {
        $clean = trim($avatar);
        if ($clean === '') {
            return null;
        }
        foreach (['uploads/avatar/', 'uploads/profile/'] as $dir) {
            if ($this->webFileExists($webRoot, $dir.$clean)) {
                return $dir.$clean;
            }
        }

        return null;
    }

    private function webFileExists(string $webRoot, string $relativePath): bool
    {
        if ($webRoot === '') {
            return true;
        }

        return is_file($webRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, ltrim($relativePath, '/')));
    }

    private function toWebUrl(string $webUrl, string $relativePath): string
    {
        $clean = ltrim(str_replace('\\', '/', $relativePath), '/');
        if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://')) {
            return $clean;
        }

        return $webUrl.'/'.$clean;
    }
}

