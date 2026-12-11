<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DetailProyekController extends Controller
{
    /**
     * Detail lengkap proyek (`C:\xampp3\htdocs\ruank\detail-proyek.php?id=...`):
     * galeri, estimasi budget (desain/build), spesifikasi ruangan, pemilik, & penawaran desainer.
     */
    public function show(int $id): JsonResponse
    {
        $webUrl = rtrim((string) config('services.ruank_web.web_url', 'https://ruank.co'), '/');
        $webRoot = rtrim(str_replace('\\', '/', (string) config('services.ruank_web.root_path', '')), '/');

        if (! Schema::hasTable('atelier_projects')) {
            return response()->json([
                'success' => false,
                'message' => 'Proyek tidak ditemukan.',
            ], 404);
        }

        $query = DB::table('atelier_projects as ap')
            ->select(['ap.*'])
            ->where('ap.id', $id);

        if (Schema::hasTable('users')) {
            $query->leftJoin('users as u', 'u.id', '=', 'ap.user_id')
                ->addSelect([
                    'u.id as owner_user_id',
                    'u.nama as owner_nama',
                    'u.avatar as owner_avatar',
                ]);
            if (Schema::hasColumn('users', 'foto_profile')) {
                $query->addSelect(['u.foto_profile as owner_foto_profile']);
            }
            if (Schema::hasColumn('users', 'created_at')) {
                $query->addSelect(['u.created_at as owner_member_since']);
            }
        }

        if (Schema::hasTable('kategori')) {
            $query->leftJoin('kategori as k', 'ap.kategori', '=', 'k.id_kategori')
                ->addSelect(['k.nama_kategori as kategori_ref_name']);
        }

        $project = $query->first();
        if (! $project) {
            return response()->json([
                'success' => false,
                'message' => 'Proyek tidak ditemukan.',
            ], 404);
        }

        // Increment view counter safely (matches detail-proyek.php line 189)
        if (Schema::hasColumn('atelier_projects', 'total_views')) {
            DB::table('atelier_projects')->where('id', $id)->increment('total_views');
        }

        // Gallery images
        $gallery = [];
        if (Schema::hasTable('atelier_project_files')) {
            $fileRows = DB::table('atelier_project_files')
                ->where('project_id', $id)
                ->orderBy('urutan')
                ->orderBy('id')
                ->get(['file_path']);

            foreach ($fileRows as $fileRow) {
                $url = $this->resolveProjectFileUrl($webUrl, $webRoot, (string) ($fileRow->file_path ?? ''));
                if ($url !== null && ! in_array($url, $gallery, true)) {
                    $gallery[] = $url;
                }
            }
        }

        $thumbUrl = $this->resolveProjectFileUrl($webUrl, $webRoot, (string) ($project->project_thumbnail ?? ''));
        if ($thumbUrl !== null && ! in_array($thumbUrl, $gallery, true)) {
            array_unshift($gallery, $thumbUrl);
        }
        if (empty($gallery)) {
            $gallery[] = $webUrl.'/assets/img/interior_ruank.jpeg';
        }

        // Multi-room specifications
        $rooms = [];
        $totalLuas = 0.0;
        if (Schema::hasTable('atelier_project_rooms')) {
            $roomRows = DB::table('atelier_project_rooms')
                ->where('project_id', $id)
                ->orderBy('urutan')
                ->orderBy('id')
                ->get();

            foreach ($roomRows as $r) {
                $luasRoom = (float) ($r->luas ?? 0);
                $totalLuas += $luasRoom;
                $rooms[] = [
                    'id' => (int) $r->id,
                    'nama_ruangan' => trim((string) ($r->nama_ruangan ?? '')) ?: 'Ruangan',
                    'panjang' => isset($r->panjang) ? (float) $r->panjang : null,
                    'lebar' => isset($r->lebar) ? (float) $r->lebar : null,
                    'tinggi' => isset($r->tinggi) ? (float) $r->tinggi : null,
                    'luas' => $luasRoom,
                    'gaya_desain' => trim((string) ($r->gaya_desain ?? '')),
                    'deskripsi' => trim((string) ($r->deskripsi ?? '')),
                ];
            }
        }

        if ($totalLuas <= 0) {
            $luasRaw = trim((string) ($project->luas ?? ''));
            if (str_contains(strtolower($luasRaw), 'x')) {
                $parts = explode('x', strtolower($luasRaw));
                $totalLuas = (float) trim($parts[0]) * (float) trim($parts[1] ?? '1');
            } else {
                $totalLuas = (float) str_replace(',', '.', $luasRaw);
            }
        }
        if ($totalLuas <= 0) {
            $totalLuas = 1.0;
        }

        // Incoming designer proposals
        $proposals = [];
        if (Schema::hasTable('proposals')) {
            $propQuery = DB::table('proposals as p')
                ->select([
                    'p.id',
                    'p.professional_id',
                    'p.harga_penawaran',
                    'p.durasi_pengerjaan',
                    'p.status',
                    'p.pesan',
                    'p.created_at',
                ])
                ->where('p.project_id', $id)
                ->orderByDesc('p.created_at');

            if (Schema::hasTable('users')) {
                $hasFotoProfile = Schema::hasColumn('users', 'foto_profile');
                $propQuery->leftJoin('users as u', 'u.id', '=', 'p.professional_id')
                    ->addSelect(['u.nama as designer_nama', 'u.avatar as designer_avatar']);
                if ($hasFotoProfile) {
                    $propQuery->addSelect(['u.foto_profile as designer_foto_profile']);
                }
            }

            if (Schema::hasTable('professional_profiles')) {
                $propQuery->leftJoin('professional_profiles as pp', 'pp.user_id', '=', 'p.professional_id')
                    ->addSelect(['pp.pendidikan as designer_pendidikan', 'pp.tentang as designer_tentang']);
            }

            foreach ($propQuery->get() as $pRow) {
                $avatarRaw = trim((string) ($pRow->designer_avatar ?? ''));
                if ($avatarRaw === '') {
                    $avatarRaw = trim((string) ($pRow->designer_foto_profile ?? ''));
                }
                $harga = (float) ($pRow->harga_penawaran ?? 0);
                $proposals[] = [
                    'id' => (int) $pRow->id,
                    'professional_id' => (int) ($pRow->professional_id ?? 0),
                    'designer_nama' => trim((string) ($pRow->designer_nama ?? '')) ?: 'Desainer RUANK',
                    'designer_avatar_url' => $this->resolveAvatarUrl($webUrl, $webRoot, $avatarRaw),
                    'designer_pendidikan' => trim((string) ($pRow->designer_pendidikan ?? '')),
                    'designer_tentang' => trim((string) ($pRow->designer_tentang ?? '')),
                    'harga_penawaran' => $harga,
                    'harga_display' => $harga > 0 ? 'Rp '.ProyekController::formatRupiahRingkas($harga) : 'Sesuai Kesepakatan',
                    'durasi_pengerjaan' => trim((string) ($pRow->durasi_pengerjaan ?? '')),
                    'status' => strtolower(trim((string) ($pRow->status ?? 'pending'))) ?: 'pending',
                    'pesan' => trim((string) ($pRow->pesan ?? '')),
                    'posted_ago' => ProyekController::formatRelativeTime($pRow->created_at ?? null),
                ];
            }
        }

        // Budget breakdown (mirrors detail-proyek.php lines 333-382)
        $jenisJasaClean = strtolower(trim((string) ($project->jenis_jasa ?? '')));
        $isDesignAndBuild = in_array($jenisJasaClean, ['design and build', 'design & build', 'desain & bangun', 'desain dan bangun'], true);
        $grade = trim((string) ($project->grade ?? '')) ?: 'Grade A';
        $rateBuildNum = strtolower($grade) === 'grade b' ? 3_100_000 : 3_650_000;
        $buildTotalVal = (float) ($project->harga_project ?: ($project->harga_build ?: round($rateBuildNum * $totalLuas)));
        $designMinVal = (float) ($project->budget_min_design ?? 0);
        $designMaxVal = (float) ($project->budget_max_design ?? 0);
        if ($designMinVal <= 0 && $designMaxVal <= 0 && $isDesignAndBuild) {
            $designMinVal = round(80_000 * $totalLuas);
            $designMaxVal = round(120_000 * $totalLuas);
        }

        $budgetDisplay = ProyekController::formatProjectBudget($project);
        $budgetPerMeter = null;
        if ($isDesignAndBuild) {
            $totalMaxVal = $buildTotalVal + ($designMaxVal > 0 ? $designMaxVal : $designMinVal);
            if ($totalMaxVal > 0 && $totalLuas > 0) {
                $budgetPerMeter = 'Rp '.ProyekController::formatRupiahRingkas($totalMaxVal / $totalLuas).' / m²';
            }
        } else {
            $budgetNum = (float) ($project->budget_max ?: ($project->budget_min ?: ($project->harga_project ?? 0)));
            if ($budgetNum > 0 && $totalLuas > 0) {
                $budgetPerMeter = 'Rp '.ProyekController::formatRupiahRingkas($budgetNum / $totalLuas).' / m²';
            }
        }

        $designBudgetText = 'Rate by Designer';
        if ($designMinVal > 0 && $designMaxVal > 0) {
            $fMin = ProyekController::formatRupiahRingkas($designMinVal);
            $fMax = ProyekController::formatRupiahRingkas($designMaxVal);
            $designBudgetText = ($fMin === $fMax) ? 'Rp '.$fMin : 'Rp '.$fMin.' – '.$fMax;
        } elseif ($designMinVal > 0) {
            $designBudgetText = 'Rp '.ProyekController::formatRupiahRingkas($designMinVal);
        }

        $rawStatus = strtolower(trim((string) ($project->project_status ?? 'open'))) ?: 'open';
        $kategoriName = trim((string) ($project->kategori_ref_name ?? '')) ?: trim((string) ($project->kategori ?? ''));
        $kategoriLabel = $kategoriName !== '' ? ucwords(strtolower($kategoriName)) : 'Interior';
        $city = trim((string) ($project->project_city ?? '')) ?: (trim((string) ($project->lokasi ?? '')) ?: 'Indonesia');
        $deskripsi = trim((string) ($project->deskripsi ?? '')) ?: (trim((string) ($project->project_description ?? '')) ?: 'Belum ada deskripsi proyek.');

        $ownerAvatarRaw = trim((string) ($project->owner_avatar ?? ''));
        if ($ownerAvatarRaw === '') {
            $ownerAvatarRaw = trim((string) ($project->owner_foto_profile ?? ''));
        }

        $deadlineRaw = $project->deadline_apply ?? ($project->apply_deadline ?? null);
        $deadlineDisplay = $deadlineRaw
            ? date('d M Y', strtotime((string) $deadlineRaw))
            : date('d M Y', strtotime('+7 days', strtotime((string) ($project->created_at ?? 'now'))));

        $memberSince = ! empty($project->owner_member_since)
            ? date('M Y', strtotime((string) $project->owner_member_since))
            : null;

        return response()->json([
            'success' => true,
            'web_base_url' => $webUrl,
            'data' => [
                'id' => (int) $project->id,
                'project_title' => trim((string) ($project->project_title ?? '')) ?: 'Proyek Tanpa Judul',
                'deskripsi' => $deskripsi,
                'kategori' => $kategoriLabel,
                'jenis_jasa' => trim((string) ($project->jenis_jasa ?? '')) ?: 'Design & Build',
                'grade' => $grade,
                'is_design_and_build' => $isDesignAndBuild,
                'city' => $city,
                'status' => $rawStatus,
                'bucket' => ProyekController::resolveBucket($rawStatus),
                'status_label' => ProyekController::resolveStatusLabel($rawStatus),
                'budget_display' => $budgetDisplay,
                'budget_per_meter' => $budgetPerMeter,
                'design_budget_display' => $designBudgetText,
                'build_budget_display' => 'Rp '.ProyekController::formatRupiahRingkas($buildTotalVal),
                'total_luas' => round($totalLuas, 2),
                'luas_display' => rtrim(rtrim(number_format($totalLuas, 2, ',', '.'), '0'), ',').' m²',
                'jumlah_lantai' => (int) ($project->jumlah_lantai ?? 1),
                'jumlah_ruangan' => count($rooms) > 0 ? count($rooms) : (int) ($project->jumlah_ruangan ?? 1),
                'design_style' => trim((string) ($project->design_style ?? '')) ?: 'Modern Japandi',
                'durasi_estimasi' => trim((string) ($project->durasi_estimasi ?? '')) ?: 'Fleksibel',
                'deadline_display' => $deadlineDisplay,
                'total_views' => (int) ($project->total_views ?? ($project->total_view ?? 0)) + 1,
                'proposal_count' => count($proposals),
                'posted_ago' => ProyekController::formatRelativeTime($project->created_at ?? null),
                'gallery' => $gallery,
                'rooms' => $rooms,
                'proposals' => $proposals,
                'owner' => [
                    'id' => (int) ($project->owner_user_id ?? $project->user_id ?? 0),
                    'censored_name' => ProyekController::censorName((string) ($project->owner_nama ?? '')),
                    'avatar_url' => $this->resolveAvatarUrl($webUrl, $webRoot, $ownerAvatarRaw),
                    'member_since' => $memberSince,
                ],
            ],
        ]);
    }

    private function resolveProjectFileUrl(string $webUrl, string $webRoot, string $rawPath): ?string
    {
        $clean = trim($rawPath);
        if ($clean === '') {
            return null;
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

        return null;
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
        foreach (['uploads/avatar/', 'uploads/profile/', ''] as $prefix) {
            $rel = ltrim($prefix.$clean, '/');
            if ($this->webFileExists($webRoot, $rel)) {
                return $webUrl.'/'.$rel;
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
}
