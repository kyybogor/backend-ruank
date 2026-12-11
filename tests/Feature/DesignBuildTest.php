<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DesignBuildTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'portfolio_project_files',
            'portfolio_projects',
            'atelier_project_files',
            'atelier_projects',
            'brand_partners',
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
            $table->string('avatar', 255)->nullable();
        });

        Schema::create('professional_profiles', function (Blueprint $table) {
            $table->integer('user_id');
            $table->string('status_kurasi', 20)->default('pending');
        });

        Schema::create('brand_partners', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama_brand', 150);
            $table->string('logo_gambar', 255);
            $table->integer('urutan')->default(1);
            $table->tinyInteger('is_active')->default(1);
        });

        Schema::create('atelier_projects', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('project_title', 255);
            $table->string('kategori', 100)->nullable();
            $table->string('lokasi', 255)->nullable();
            $table->string('project_city', 100)->nullable();
            $table->string('project_budget', 100)->nullable();
            $table->bigInteger('budget_min')->nullable();
            $table->bigInteger('budget_max')->nullable();
            $table->string('project_thumbnail', 255)->nullable();
            $table->string('project_status', 50)->default('open');
            $table->string('luas', 50)->nullable();
            $table->tinyInteger('is_draft')->default(0);
        });

        Schema::create('atelier_project_files', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('project_id');
            $table->string('file_path', 255);
            $table->integer('urutan')->default(0);
        });

        Schema::create('portfolio_projects', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('project_nama', 255);
            $table->string('project_kategori', 100)->nullable();
            $table->string('project_lokasi', 255)->nullable();
            $table->string('project_luas', 50)->nullable();
            $table->integer('project_tahun')->nullable();
            $table->string('status_kurasi', 20)->default('approved');
        });

        Schema::create('portfolio_project_files', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('project_id');
            $table->string('file_path', 255);
            $table->string('tipe_file', 30)->default('cover');
            $table->integer('urutan')->default(1);
        });
    }

    public function test_design_build_home_returns_projects_portfolios_partners_and_web_urls(): void
    {
        config(['services.ruank_web.web_url' => 'http://192.168.1.19/ruank']);
        config(['services.ruank_web.root_path' => '']);

        $designerId = DB::table('users')->insertGetId([
            'nama' => 'Arsitek Andi',
            'email' => 'andi@ruank.co',
            'role' => 'professional',
            'is_verified' => 1,
        ]);

        DB::table('brand_partners')->insert([
            'nama_brand' => 'NICOS Interior',
            'logo_gambar' => 'assets/img/NICOS.png',
            'urutan' => 1,
            'is_active' => 1,
        ]);

        DB::table('atelier_projects')->insert([
            'user_id' => 1,
            'project_title' => 'Rumah Haetami',
            'kategori' => 'interior',
            'project_city' => 'Lebak, Banten',
            'project_budget' => 'Rp 73.000.000',
            'project_thumbnail' => 'existing_6a9921541763a.jpg',
            'project_status' => 'open',
            'is_draft' => 0,
        ]);

        // Draft project must be excluded
        DB::table('atelier_projects')->insert([
            'user_id' => 1,
            'project_title' => 'Draft Rahasia',
            'kategori' => 'interior',
            'is_draft' => 1,
        ]);

        $portoId = DB::table('portfolio_projects')->insertGetId([
            'user_id' => $designerId,
            'project_nama' => 'Desain Kitchen Modern',
            'project_kategori' => 'Apartemen',
            'project_lokasi' => 'Tangerang',
            'project_luas' => '45 m²',
            'project_tahun' => 2026,
            'status_kurasi' => 'approved',
        ]);

        DB::table('portfolio_project_files')->insert([
            'project_id' => $portoId,
            'file_path' => 'kitchen.jpg',
            'tipe_file' => 'cover',
            'urutan' => 1,
        ]);

        $res = $this->getJson('/api/design-build/home');

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('web_base_url', 'http://192.168.1.19/ruank')
            ->assertJsonPath('data.stats.total_designers', 500)
            ->assertJsonPath('data.stats.total_projects', 1200)
            ->assertJsonPath('data.brand_partners.0.nama_brand', 'NICOS Interior')
            ->assertJsonPath('data.projects.0.project_title', 'Rumah Haetami')
            ->assertJsonPath('data.projects.0.image_url', 'http://192.168.1.19/ruank/uploads/project/existing_6a9921541763a.jpg')
            ->assertJsonCount(1, 'data.projects')
            ->assertJsonPath('data.portfolios.0.project_nama', 'Desain Kitchen Modern');
    }
}

