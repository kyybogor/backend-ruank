<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProyekController extends Controller
{
    private const DEFAULT_PROJECT_IMAGES = [
        'assets/img/hero_japandi_luxury.jpg',
        'assets/img/cat_kitchen.jpg',
        'assets/img/hero_luxury_architectural.jpg',
        'assets/img/dining_warm_luxury.jpg',
        'assets/img/cat_office.jpg',
        'assets/img/cat_cafe.jpg',
    ];

    private const ONGOING_STATUSES = [
        'ongoing',
        'waiting quotation',
        'waiting quotation approval',
        'waiting down payment',
        'waiting progress payment',
        'waiting final payment',
        'waiting closing approval',
    ];

    private const FINISHED_STATUSES = [
        'finished',
        'closed',
    ];

    /**
     * Daftar proyek Design & Build (`C:\xampp3\htdocs\ruank\proyek.php`),
     * dikelompokkan menjadi Buka Penawaran, Sedang Berjalan, dan Selesai.
     */
    public function index(Request $request): JsonResponse
    {
        $webUrl = rtrim((string) config('services.ruank_web.web_url', 'https://ruank.co'), '/');
        $webRoot = rtrim(str_replace('\\', '/', (string) config('services.ruank_web.root_path', '')), '/');

        if (! Schema::hasTable('atelier_projects')) {
            return response()->json([
                'success' => true,
                'web_base_url' => $webUrl,
                'data' => [
                    'stats' => [
                        'total_proyek' => 0,
                        'total_open' => 0,
                        'total_ongoing' => 0,
                        'total_finished' => 0,
                        'total_kota' => 0,
                        'total_profesional' => 0,
                    ],
                    'categories' => [],
                    'open' => [],
                    'ongoing' => [],
                    'finished' => [],
                    'projects' => [],
                ],
            ]);
        }

        $query = DB::table('atelier_projects as ap')
            ->select(['ap.*'])
            ->where(function ($q): void {
                $q->where('ap.is_draft', 0)->orWhereNull('ap.is_draft');
            })
            ->orderByDesc('ap.id');

        if (Schema::hasTable('users')) {
            $query->leftJoin('users as u', 'u.id', '=', 'ap.user_id')
                ->addSelect(['u.nama as owner_raw_name']);
        }

        if (Schema::hasTable('kategori')) {
            $query->leftJoin('kategori as k', 'ap.kategori', '=', 'k.id_kategori')
                ->addSelect(['k.nama_kategori as kategori_ref_name']);
        }

        $rows = $query->get();
        $projectIds = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $filesByProject = [];
        if (! empty($projectIds) && Schema::hasTable('atelier_project_files')) {
            $fileRows = DB::table('atelier_project_files')
                ->whereIn('project_id', $projectIds)
                ->orderBy('urutan')
                ->orderBy('id')
                ->get(['project_id', 'file_path']);
            foreach ($fileRows as $fileRow) {
                $pid = (int) $fileRow->project_id;
                if (! isset($filesByProject[$pid])) {
                    $filesByProject[$pid] = (string) ($fileRow->file_path ?? '');
                }
            }
        }

        $proposalCounts = [];
        if (! empty($projectIds) && Schema::hasTable('proposals')) {
            $counts = DB::table('proposals')
                ->selectRaw('project_id, COUNT(*) as total')
                ->whereIn('project_id', $projectIds)
                ->groupBy('project_id')
                ->get();
            foreach ($counts as $c) {
                $proposalCounts[(int) $c->project_id] = (int) $c->total;
            }
        }

        $filterStatus = strtolower(trim((string) $request->query('status', 'all')));
        $filterKategori = strtolower(trim((string) $request->query('kategori', '')));
        $searchQuery = strtolower(trim((string) $request->query('q', '')));

        $allMapped = [];
        $openList = [];
        $ongoingList = [];
        $finishedList = [];
        $citiesSet = [];
        $categoriesSet = [];

        foreach ($rows as $idx => $row) {
            $pid = (int) $row->id;
            $rawStatus = strtolower(trim((string) ($row->project_status ?? 'open')));
            if ($rawStatus === '') {
                $rawStatus = 'open';
            }
            $bucket = self::resolveBucket($rawStatus);
            $statusLabel = self::resolveStatusLabel($rawStatus);

            $kategoriName = trim((string) ($row->kategori_ref_name ?? ''));
            if ($kategoriName === '') {
                $kategoriName = trim((string) ($row->kategori ?? ''));
            }
            $kategoriLabel = $kategoriName !== '' ? ucwords(strtolower($kategoriName)) : 'Interior';
            $categoriesSet[strtolower($kategoriLabel)] = $kategoriLabel;

            $city = trim((string) ($row->project_city ?? ''));
            if ($city === '') {
                $city = trim((string) ($row->lokasi ?? ''));
            }
            if ($city === '') {
                $city = 'Indonesia';
            } else {
                $citiesSet[strtolower($city)] = true;
            }

            $imageUrl = $this->resolveProjectImage(
                $webUrl,
                $webRoot,
                $filesByProject[$pid] ?? '',
                (string) ($row->project_thumbnail ?? ''),
                $idx
            );

            $item = [
                'id' => $pid,
                'project_title' => trim((string) ($row->project_title ?? '')) ?: 'Proyek Tanpa Judul',
                'kategori' => $kategoriLabel,
                'jenis_jasa' => trim((string) ($row->jenis_jasa ?? '')) ?: 'Design & Build',
                'city' => $city,
                'luas' => trim((string) ($row->luas ?? '')),
                'design_style' => trim((string) ($row->design_style ?? '')),
                'durasi_estimasi' => trim((string) ($row->durasi_estimasi ?? '')),
                'status' => $rawStatus,
                'bucket' => $bucket,
                'status_label' => $statusLabel,
                'budget_display' => self::formatProjectBudget($row),
                'owner_name' => self::censorName((string) ($row->owner_raw_name ?? '')),
                'proposal_count' => $proposalCounts[$pid] ?? 0,
                'total_views' => (int) ($row->total_views ?? ($row->total_view ?? 0)),
                'posted_ago' => self::formatRelativeTime($row->created_at ?? null),
                'created_at' => $row->created_at ? (string) $row->created_at : null,
                'image_url' => $imageUrl,
            ];

            if ($filterKategori !== '' && $filterKategori !== 'all' && $filterKategori !== 'semua') {
                if (strtolower($kategoriLabel) !== $filterKategori) {
                    continue;
                }
            }

            if ($searchQuery !== '') {
                $haystack = strtolower(implode(' ', [
                    $item['project_title'],
                    $item['kategori'],
                    $item['city'],
                    $item['jenis_jasa'],
                    (string) ($row->deskripsi ?? ''),
                    (string) ($row->project_description ?? ''),
                ]));
                if (! str_contains($haystack, $searchQuery)) {
                    continue;
                }
            }

            if ($filterStatus !== '' && $filterStatus !== 'all' && $filterStatus !== 'semua') {
                if ($bucket !== $filterStatus) {
                    continue;
                }
            }

            $allMapped[] = $item;
            if ($bucket === 'open') {
                $openList[] = $item;
            } elseif ($bucket === 'ongoing') {
                $ongoingList[] = $item;
            } else {
                $finishedList[] = $item;
            }
        }

        $totalProfesional = 0;
        if (Schema::hasTable('users')) {
            $totalProfesional = (int) DB::table('users')
                ->whereIn('role', ['professional', 'arsitek'])
                ->count();
        }

        $categories = array_values($categoriesSet);
        sort($categories);

        return response()->json([
            'success' => true,
            'web_base_url' => $webUrl,
            'data' => [
                'stats' => [
                    'total_proyek' => count($allMapped),
                    'total_open' => count($openList),
                    'total_ongoing' => count($ongoingList),
                    'total_finished' => count($finishedList),
                    'total_kota' => max(1, count($citiesSet)),
                    'total_profesional' => max(12, $totalProfesional),
                ],
                'categories' => $categories,
                'open' => $openList,
                'ongoing' => $ongoingList,
                'finished' => $finishedList,
                'projects' => $allMapped,
            ],
        ]);
    }

    public static function resolveBucket(string $status): string
    {
        $s = strtolower(trim($status));
        if (in_array($s, self::FINISHED_STATUSES, true)) {
            return 'finished';
        }
        if (in_array($s, self::ONGOING_STATUSES, true)) {
            return 'ongoing';
        }

        return 'open';
    }

    public static function resolveStatusLabel(string $status): string
    {
        return match (strtolower(trim($status))) {
            'finished', 'closed' => 'Selesai',
            'ongoing' => 'Dalam Pengerjaan',
            'waiting quotation' => 'Menunggu Quotation',
            'waiting quotation approval' => 'Quotation Build',
            'waiting down payment' => 'Menunggu DP',
            'waiting progress payment' => 'Termin 2',
            'waiting final payment' => 'Pelunasan',
            'waiting closing approval' => 'Konfirmasi Selesai',
            default => 'Buka Penawaran',
        };
    }

    public static function formatRupiahRingkas(float $angka): string
    {
        if ($angka >= 1_000_000_000) {
            $val = $angka / 1_000_000_000;

            return (floor($val) == $val ? number_format($val, 0) : rtrim(rtrim(number_format($val, 2, ',', '.'), '0'), ',')).' M';
        }
        if ($angka >= 1_000_000) {
            $val = $angka / 1_000_000;

            return (floor($val) == $val ? number_format($val, 0) : rtrim(rtrim(number_format($val, 2, ',', '.'), '0'), ',')).' Jt';
        }
        if ($angka >= 1_000) {
            return number_format($angka / 1_000, 0, ',', '.').' Rb';
        }

        return number_format($angka, 0, ',', '.');
    }

    public static function formatProjectBudget(object $row): string
    {
        $jasa = strtolower(trim((string) ($row->jenis_jasa ?? '')));
        $isDB = in_array($jasa, ['design and build', 'design & build', 'desain & bangun', 'desain dan bangun'], true);

        $minB = (float) ($row->budget_min ?? 0);
        $maxB = (float) ($row->budget_max ?? 0);
        $hargaProj = (float) ($row->harga_project ?? 0);
        $projBudget = trim((string) ($row->project_budget ?? ''));

        if ($isDB) {
            $luas = max(1.0, (float) ($row->luas ?? 1));
            $grade = strtolower(trim((string) ($row->grade ?? 'grade a')));
            $rateBuild = $grade === 'grade b' ? 3_100_000 : 3_650_000;
            $buildTot = (float) ($hargaProj > 0 ? $hargaProj : ((float) ($row->harga_build ?? 0) ?: round($rateBuild * $luas)));
            $desMin = (float) ($row->budget_min_design ?? 0);
            $desMax = (float) ($row->budget_max_design ?? 0);
            if ($desMin <= 0 && $desMax <= 0) {
                $desMin = round(80_000 * $luas);
                $desMax = round(120_000 * $luas);
            }
            $tMin = $buildTot + $desMin;
            $tMax = $buildTot + ($desMax > 0 ? $desMax : $desMin);
            $fMin = self::formatRupiahRingkas($tMin);
            $fMax = self::formatRupiahRingkas($tMax);

            return ($tMin === $tMax || $fMin === $fMax) ? 'Rp '.$fMin : 'Rp '.$fMin.' – '.$fMax;
        }

        if ($minB <= 0 && $maxB <= 0 && $hargaProj > 0) {
            $minB = $hargaProj;
            $maxB = $hargaProj;
        }

        if ($minB > 0 && $maxB > 0) {
            $fMin = self::formatRupiahRingkas($minB);
            $fMax = self::formatRupiahRingkas($maxB);

            return ($minB === $maxB || $fMin === $fMax) ? 'Rp '.$fMin : 'Rp '.$fMin.' – '.$fMax;
        }
        if ($minB > 0) {
            return 'Rp '.self::formatRupiahRingkas($minB);
        }
        if ($maxB > 0) {
            return 'Rp '.self::formatRupiahRingkas($maxB);
        }
        if ($projBudget !== '' && $projBudget !== '-') {
            return $projBudget;
        }

        return 'Rate by Designer';
    }

    public static function censorName(string $name): string
    {
        $clean = trim($name);
        if ($clean === '') {
            return 'Pengguna****';
        }

        return strtoupper(mb_substr($clean, 0, 1)).'****';
    }

    public static function formatRelativeTime(mixed $datetime): string
    {
        if (empty($datetime)) {
            return 'Baru saja';
        }
        $ts = strtotime((string) $datetime);
        if ($ts === false) {
            return 'Baru saja';
        }
        $diff = time() - $ts;
        if ($diff < 60) {
            return 'Baru saja';
        }
        if ($diff < 3600) {
            return (int) floor($diff / 60).' menit lalu';
        }
        if ($diff < 86400) {
            return (int) floor($diff / 3600).' jam lalu';
        }
        if ($diff < 2_592_000) {
            return (int) floor($diff / 86400).' hari lalu';
        }

        return date('d M Y', $ts);
    }

    private function resolveProjectImage(
        string $webUrl,
        string $webRoot,
        string $firstFile,
        string $thumbnail,
        int $fallbackIdx
    ): string {
        foreach ([$firstFile, $thumbnail] as $candidate) {
            $clean = trim($candidate);
            if ($clean === '') {
                continue;
            }
            if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://')) {
                return $clean;
            }
            foreach (['uploads/project/', 'uploads/projects/', ''] as $prefix) {
                $rel = ltrim($prefix.$clean, '/');
                if ($this->webFileExists($webRoot, $rel)) {
                    return $webUrl.'/'.$rel;
                }
            }
        }

        $fallback = self::DEFAULT_PROJECT_IMAGES[$fallbackIdx % count(self::DEFAULT_PROJECT_IMAGES)];

        return $webUrl.'/'.$fallback;
    }

    private function webFileExists(string $webRoot, string $relativePath): bool
    {
        if ($webRoot === '') {
            return true;
        }

        return is_file($webRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, ltrim($relativePath, '/')));
    }
}

