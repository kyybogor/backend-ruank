<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DesignerApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'portfolio_project_files',
            'portfolio_projects',
            'professional_profiles',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 100);
            $table->string('email', 100)->unique();
            $table->string('role', 20)->default('client');
            $table->tinyInteger('is_verified')->default(0);
            $table->string('lokasi', 150)->nullable();
            $table->string('avatar', 255)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('professional_profiles', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('sertifikasi', 150)->nullable();
            $table->string('pendidikan', 150)->nullable();
            $table->string('kota', 100)->nullable();
            $table->integer('tahun_mulai')->nullable();
            $table->text('tentang')->nullable();
            $table->text('spesialisasi')->nullable();
            $table->text('software')->nullable();
            $table->text('gaya_desain')->nullable();
            $table->string('status_kurasi', 30)->default('pending');
        });

        Schema::create('portfolio_projects', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('project_nama', 255);
            $table->string('project_kategori', 100)->nullable();
            $table->string('status_kurasi', 30)->default('approved');
        });

        Schema::create('portfolio_project_files', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('project_id');
            $table->string('file_path', 255);
            $table->integer('urutan')->default(1);
        });
    }

    public function test_designer_index_returns_only_approved_verified_professionals_with_portfolios(): void
    {
        config(['services.ruank_web.web_url' => 'http://192.168.1.19/ruank']);
        config(['services.ruank_web.root_path' => '']);

        $approvedId = DB::table('users')->insertGetId([
            'nama' => 'Studio Nadia',
            'email' => 'nadia@ruank.co',
            'role' => 'professional',
            'is_verified' => 1,
            'avatar' => 'nadia.jpg',
            'created_at' => now(),
        ]);

        DB::table('professional_profiles')->insert([
            'user_id' => $approvedId,
            'pendidikan' => 'S1 Arsitektur ITB',
            'kota' => 'Bandung',
            'tahun_mulai' => 2019,
            'tentang' => 'Spesialis hunian Soft Cream Japandi.',
            'spesialisasi' => json_encode(['Interior Design', 'Architecture']),
            'gaya_desain' => json_encode(['Japandi', 'Minimalis']),
            'software' => json_encode(['SketchUp', 'AutoCAD']),
            'status_kurasi' => 'approved',
        ]);

        $pendingId = DB::table('users')->insertGetId([
            'nama' => 'Pending Studio',
            'email' => 'pending@ruank.co',
            'role' => 'professional',
            'is_verified' => 1,
        ]);

        DB::table('professional_profiles')->insert([
            'user_id' => $pendingId,
            'kota' => 'Jakarta',
            'status_kurasi' => 'pending',
        ]);

        $portoId = DB::table('portfolio_projects')->insertGetId([
            'user_id' => $approvedId,
            'project_nama' => 'Villa Cream Lembang',
            'project_kategori' => 'Villa',
            'status_kurasi' => 'approved',
        ]);

        DB::table('portfolio_project_files')->insert([
            'project_id' => $portoId,
            'file_path' => 'lembang.jpg',
            'urutan' => 1,
        ]);

        $res = $this->getJson('/api/designer');

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stats.total_designers', 1)
            ->assertJsonPath('data.designers.0.nama', 'Studio Nadia')
            ->assertJsonPath('data.designers.0.city', 'Bandung')
            ->assertJsonPath('data.designers.0.porto_count', 1)
            ->assertJsonPath('data.designers.0.portfolios.0.image_url', 'http://192.168.1.19/ruank/uploads/portofolio/lembang.jpg')
            ->assertJsonCount(1, 'data.designers');
    }
}

