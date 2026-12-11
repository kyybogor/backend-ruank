<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProyekApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'proposals',
            'atelier_project_rooms',
            'atelier_project_files',
            'atelier_projects',
            'professional_profiles',
            'kategori',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 100);
            $table->string('email', 100)->unique();
            $table->string('role', 20)->default('client');
            $table->string('avatar', 255)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('kategori', function (Blueprint $table) {
            $table->increments('id_kategori');
            $table->string('nama_kategori', 100);
        });

        Schema::create('professional_profiles', function (Blueprint $table) {
            $table->integer('user_id');
            $table->string('pendidikan', 150)->nullable();
            $table->text('tentang')->nullable();
        });

        Schema::create('atelier_projects', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('project_title', 255);
            $table->string('grade', 50)->nullable();
            $table->string('jenis_jasa', 100)->nullable();
            $table->text('deskripsi')->nullable();
            $table->text('project_description')->nullable();
            $table->string('kategori', 100)->nullable();
            $table->string('lokasi', 255)->nullable();
            $table->string('project_city', 100)->nullable();
            $table->string('project_budget', 100)->nullable();
            $table->bigInteger('budget_min')->nullable();
            $table->bigInteger('budget_max')->nullable();
            $table->bigInteger('budget_min_design')->nullable();
            $table->bigInteger('budget_max_design')->nullable();
            $table->bigInteger('harga_project')->nullable();
            $table->bigInteger('harga_build')->nullable();
            $table->string('project_thumbnail', 255)->nullable();
            $table->string('project_status', 50)->default('open');
            $table->string('luas', 50)->nullable();
            $table->integer('jumlah_lantai')->default(1);
            $table->integer('jumlah_ruangan')->default(1);
            $table->string('design_style', 100)->nullable();
            $table->string('durasi_estimasi', 100)->nullable();
            $table->timestamp('deadline_apply')->nullable();
            $table->integer('total_views')->default(0);
            $table->tinyInteger('is_draft')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('atelier_project_files', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('project_id');
            $table->string('file_path', 255);
            $table->integer('urutan')->default(0);
        });

        Schema::create('atelier_project_rooms', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('project_id');
            $table->string('nama_ruangan', 120);
            $table->float('panjang')->nullable();
            $table->float('lebar')->nullable();
            $table->float('tinggi')->nullable();
            $table->float('luas')->default(0);
            $table->string('gaya_desain', 100)->nullable();
            $table->text('deskripsi')->nullable();
            $table->integer('urutan')->default(0);
        });

        Schema::create('proposals', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('project_id');
            $table->integer('professional_id');
            $table->bigInteger('harga_penawaran')->default(0);
            $table->string('durasi_pengerjaan', 100)->nullable();
            $table->string('status', 30)->default('pending');
            $table->text('pesan')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function test_proyek_index_groups_open_ongoing_finished_and_excludes_drafts(): void
    {
        config(['services.ruank_web.web_url' => 'http://192.168.1.19/ruank']);
        config(['services.ruank_web.root_path' => '']);

        $clientId = DB::table('users')->insertGetId([
            'nama' => 'Tania Wijaya',
            'email' => 'tania@ruank.co',
            'role' => 'client',
        ]);

        $openId = DB::table('atelier_projects')->insertGetId([
            'user_id' => $clientId,
            'project_title' => 'Villa Japandi Ubud',
            'kategori' => 'Interior',
            'jenis_jasa' => 'design and build',
            'project_city' => 'Gianyar, Bali',
            'harga_project' => 120000000,
            'luas' => '40',
            'project_status' => 'open',
            'is_draft' => 0,
        ]);

        DB::table('atelier_projects')->insert([
            'user_id' => $clientId,
            'project_title' => 'Renovasi Cafe Kemang',
            'kategori' => 'Sipil',
            'jenis_jasa' => 'build',
            'project_city' => 'Jakarta Selatan',
            'budget_min' => 250000000,
            'budget_max' => 250000000,
            'project_status' => 'waiting down payment',
            'is_draft' => 0,
        ]);

        DB::table('atelier_projects')->insert([
            'user_id' => $clientId,
            'project_title' => 'Apartemen Sudirman Selesai',
            'kategori' => 'Interior',
            'jenis_jasa' => 'build',
            'project_city' => 'Jakarta Pusat',
            'budget_min' => 90000000,
            'project_status' => 'finished',
            'is_draft' => 0,
        ]);

        DB::table('atelier_projects')->insert([
            'user_id' => $clientId,
            'project_title' => 'Draft Hidden',
            'project_status' => 'open',
            'is_draft' => 1,
        ]);

        DB::table('atelier_project_files')->insert([
            'project_id' => $openId,
            'file_path' => 'villa_ubud.jpg',
            'urutan' => 1,
        ]);

        $res = $this->getJson('/api/proyek');

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stats.total_proyek', 3)
            ->assertJsonPath('data.stats.total_open', 1)
            ->assertJsonPath('data.stats.total_ongoing', 1)
            ->assertJsonPath('data.stats.total_finished', 1)
            ->assertJsonPath('data.open.0.project_title', 'Villa Japandi Ubud')
            ->assertJsonPath('data.open.0.owner_name', 'T****')
            ->assertJsonPath('data.open.0.bucket', 'open')
            ->assertJsonPath('data.open.0.image_url', 'http://192.168.1.19/ruank/uploads/project/villa_ubud.jpg')
            ->assertJsonPath('data.ongoing.0.status_label', 'Menunggu DP')
            ->assertJsonPath('data.finished.0.status_label', 'Selesai');
    }

    public function test_detail_proyek_returns_gallery_rooms_proposals_and_404_when_missing(): void
    {
        config(['services.ruank_web.web_url' => 'http://192.168.1.19/ruank']);
        config(['services.ruank_web.root_path' => '']);

        $clientId = DB::table('users')->insertGetId([
            'nama' => 'Budi Santoso',
            'email' => 'budi@ruank.co',
            'role' => 'client',
            'created_at' => now(),
        ]);

        $designerId = DB::table('users')->insertGetId([
            'nama' => 'Studio Nadia',
            'email' => 'nadia@ruank.co',
            'role' => 'professional',
            'avatar' => 'nadia.jpg',
        ]);

        DB::table('professional_profiles')->insert([
            'user_id' => $designerId,
            'pendidikan' => 'S1 Arsitektur ITB',
            'tentang' => 'Spesialis Japandi Cream',
        ]);

        $projectId = DB::table('atelier_projects')->insertGetId([
            'user_id' => $clientId,
            'project_title' => 'Rumah Minimalis BSD',
            'deskripsi' => 'Renovasi ruang tamu dan dapur nuansa soft cream.',
            'kategori' => 'Interior',
            'jenis_jasa' => 'design and build',
            'project_city' => 'Tangerang Selatan',
            'harga_project' => 146000000,
            'luas' => '40',
            'design_style' => 'Japandi Warm',
            'durasi_estimasi' => '60 Hari',
            'project_status' => 'open',
            'total_views' => 10,
            'is_draft' => 0,
            'created_at' => now(),
        ]);

        DB::table('atelier_project_files')->insert([
            'project_id' => $projectId,
            'file_path' => 'bsd_1.jpg',
            'urutan' => 1,
        ]);

        DB::table('atelier_project_rooms')->insert([
            'project_id' => $projectId,
            'nama_ruangan' => 'Ruang Tamu',
            'panjang' => 6,
            'lebar' => 4,
            'tinggi' => 3.2,
            'luas' => 24,
            'gaya_desain' => 'Japandi',
            'urutan' => 1,
        ]);

        DB::table('proposals')->insert([
            'project_id' => $projectId,
            'professional_id' => $designerId,
            'harga_penawaran' => 142000000,
            'durasi_pengerjaan' => '55 Hari',
            'status' => 'pending',
            'pesan' => 'Siap mulai survei minggu ini.',
            'created_at' => now(),
        ]);

        $res = $this->getJson("/api/proyek/{$projectId}");

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.project_title', 'Rumah Minimalis BSD')
            ->assertJsonPath('data.owner.censored_name', 'B****')
            ->assertJsonPath('data.total_views', 11)
            ->assertJsonPath('data.gallery.0', 'http://192.168.1.19/ruank/uploads/project/bsd_1.jpg')
            ->assertJsonPath('data.rooms.0.nama_ruangan', 'Ruang Tamu')
            ->assertJsonPath('data.proposals.0.designer_nama', 'Studio Nadia')
            ->assertJsonPath('data.proposals.0.harga_display', 'Rp 142 Jt');

        $this->getJson('/api/proyek/999999')
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }
}

