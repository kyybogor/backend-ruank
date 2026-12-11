<?php

namespace Tests\Feature;

use App\Mail\DesignerPendingMail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RegisterDesignerTest extends TestCase
{
    /** @var array<int, string> */
    private array $uploadedTestPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'verifikasi_portofolio_files',
            'verifikasi_portofolio',
            'professional_verifications',
            'professional_profiles',
            'professional_profesi',
            'jenis_profesi',
            'kategori_proyek',
            'kategori_gaya_desain',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 100);
            $table->string('email', 100)->unique();
            $table->string('password', 255);
            $table->string('telepon', 20)->nullable();
            $table->string('lokasi', 150)->nullable();
            $table->string('role', 20)->default('client');
            $table->string('nama_bank', 50)->nullable();
            $table->string('nomor_rekening', 50)->nullable();
            $table->string('nama_pemilik_rekening', 100)->nullable();
            $table->tinyInteger('is_verified')->default(0);
            $table->string('referral_code', 100)->default('');
            $table->integer('referred_user_id')->default(0);
            $table->timestamps();
        });

        Schema::create('jenis_profesi', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kode', 30);
            $table->string('label', 60);
        });
        DB::table('jenis_profesi')->insert([
            ['id' => 1, 'kode' => 'architect', 'label' => 'Arsitek'],
            ['id' => 2, 'kode' => 'designer', 'label' => 'Interior Designer'],
        ]);

        Schema::create('professional_profesi', function (Blueprint $table) {
            $table->integer('user_id');
            $table->integer('profesi_id');
        });

        Schema::create('professional_profiles', function (Blueprint $table) {
            $table->integer('user_id');
            $table->string('sertifikasi', 150)->nullable();
            $table->string('pendidikan', 150)->nullable();
            $table->string('kota', 120);
            $table->integer('tahun_mulai')->nullable();
            $table->text('tentang')->nullable();
            $table->text('spesialisasi');
            $table->text('software');
            $table->text('gaya_desain');
            $table->string('status_kurasi', 20)->default('pending');
        });

        Schema::create('professional_verifications', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('file_ktp', 255);
            $table->string('file_selfie', 255);
            $table->string('file_sertifikat', 255)->nullable();
            $table->string('catatan_admin', 255)->nullable();
        });

        Schema::create('verifikasi_portofolio', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('project_nama', 150);
            $table->string('project_bg', 150);
            $table->string('project_lokasi', 150);
            $table->string('project_luas', 60);
        });

        Schema::create('verifikasi_portofolio_files', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('project_id');
            $table->string('file_path', 255);
            $table->string('file_name', 150);
            $table->string('file_type', 20);
            $table->integer('urutan');
        });

        Schema::create('kategori_proyek', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 80);
            $table->string('slug', 80);
            $table->string('sumber', 20)->default('admin');
        });
        DB::table('kategori_proyek')->insert([
            ['nama' => 'Residensial', 'slug' => 'residensial', 'sumber' => 'admin'],
            ['nama' => 'Komersial', 'slug' => 'komersial', 'sumber' => 'admin'],
        ]);

        Schema::create('kategori_gaya_desain', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 80);
            $table->string('slug', 80);
            $table->string('sumber', 20)->default('admin');
        });
        DB::table('kategori_gaya_desain')->insert([
            ['nama' => 'Japandi', 'slug' => 'japandi', 'sumber' => 'admin'],
            ['nama' => 'Minimalis', 'slug' => 'minimalis', 'sumber' => 'admin'],
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->uploadedTestPaths as $relPath) {
            $full = public_path($relPath);
            if (is_file($full)) {
                @unlink($full);
            }
        }
        parent::tearDown();
    }

    public function test_options_returns_spesialisasi_and_gaya_desain(): void
    {
        $response = $this->getJson('/api/register/designer/options');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.spesialisasi.0', 'Komersial')
            ->assertJsonPath('data.gaya_desain.0', 'Japandi');
    }

    public function test_register_validates_atomic_bank_fields_and_required_documents(): void
    {
        $response = $this->post('/api/register/designer', [
            'nama' => 'Budi Santoso',
            'email' => 'budi.designer@example.com',
            'telepon' => '081234567890',
            'password' => 'rahasia123',
            'konfirmasi' => 'rahasia123',
            'nama_bank' => 'BCA',
            'profesi' => ['architect'],
            'kota' => 'Kota Bandung',
            'spesialisasi' => ['Residensial'],
            'gaya_desain' => ['Minimalis'],
            'terms_agreed' => '1',
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'validation_error');

        $msg = (string) $response->json('message');
        $this->assertStringContainsString('rekening bank', $msg);
        $this->assertStringContainsString('Foto KTP', $msg);
        $this->assertStringContainsString('Selfie', $msg);
    }

    public function test_register_designer_persists_profile_portfolio_documents_and_sends_curation_mail(): void
    {
        Mail::fake();

        $ktp = UploadedFile::fake()->create('ktp.jpg', 120, 'image/jpeg');
        $selfie = UploadedFile::fake()->create('selfie.png', 150, 'image/png');
        $sertifikat = UploadedFile::fake()->create('ska.pdf', 200, 'application/pdf');
        $portFile = UploadedFile::fake()->create('villa-layout.pdf', 300, 'application/pdf');

        $response = $this->post('/api/register/designer', [
            'nama' => 'Raka Arsitek',
            'email' => 'raka.arsitek@example.com',
            'telepon' => '+6281234567890',
            'password' => 'password123',
            'konfirmasi' => 'password123',
            'nama_bank' => 'BCA',
            'nomor_rekening' => '1234567890',
            'nama_pemilik_rekening' => 'Raka Arsitek',
            'profesi' => ['architect', 'designer'],
            'sertifikasi' => 'STRA-99881',
            'kota' => 'Kota Bandung',
            'tahun_mulai' => '2018',
            'spesialisasi' => ['Residensial'],
            'gaya_desain' => ['Minimalis', 'Biofilik Nusantara'],
            'project_nama' => ['Villa Dago Pakar'],
            'project_bg' => ['Hunian Tropis'],
            'project_lokasi' => ['Kota Bandung'],
            'project_luas' => ['320'],
            'project_file_0' => [$portFile],
            'file_ktp' => $ktp,
            'file_selfie' => $selfie,
            'file_sertifikat' => $sertifikat,
            'terms_agreed' => '1',
        ], ['Accept' => 'application/json']);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'pending_curation')
            ->assertJsonPath('data.status_kurasi', 'pending')
            ->assertJsonPath('data.profesi', 'Arsitek, Interior Designer')
            ->assertJsonPath('data.portofolio_count', 1);

        $user = DB::table('users')->where('email', 'raka.arsitek@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('professional', $user->role);
        $this->assertSame('081234567890', $user->telepon);
        $this->assertSame(0, (int) $user->is_verified);
        $this->assertSame('BCA', $user->nama_bank);

        $profile = DB::table('professional_profiles')->where('user_id', $user->id)->first();
        $this->assertNotNull($profile);
        $this->assertSame('pending', $profile->status_kurasi);
        $this->assertSame('Kota Bandung', $profile->kota);
        $this->assertSame(2018, (int) $profile->tahun_mulai);
        $this->assertStringContainsString('Biofilik Nusantara', $profile->gaya_desain);

        // Custom gaya desain harus masuk ke kategori_gaya_desain
        $this->assertTrue(
            DB::table('kategori_gaya_desain')->where('nama', 'Biofilik Nusantara')->exists()
        );

        $verif = DB::table('professional_verifications')->where('user_id', $user->id)->first();
        $this->assertNotNull($verif);
        $this->uploadedTestPaths[] = $verif->file_ktp;
        $this->uploadedTestPaths[] = $verif->file_selfie;
        if ($verif->file_sertifikat) {
            $this->uploadedTestPaths[] = $verif->file_sertifikat;
        }
        $this->assertFileExists(public_path($verif->file_ktp));

        $port = DB::table('verifikasi_portofolio')->where('user_id', $user->id)->first();
        $this->assertNotNull($port);
        $this->assertSame('320 m²', $port->project_luas);

        $portFiles = DB::table('verifikasi_portofolio_files')->where('project_id', $port->id)->get();
        $this->assertCount(1, $portFiles);
        $this->uploadedTestPaths[] = $portFiles[0]->file_path;

        Mail::assertSent(DesignerPendingMail::class, function (DesignerPendingMail $mail): bool {
            $rendered = $mail->render();

            return $mail->hasTo('raka.arsitek@example.com')
                && str_contains($rendered, 'Raka Arsitek')
                && str_contains($rendered, 'Arsitek, Interior Designer');
        });

        $statusRes = $this->getJson('/api/register/designer/status?email=raka.arsitek@example.com');
        $statusRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status_kurasi', 'pending')
            ->assertJsonPath('data.profesi', 'Arsitek, Interior Designer');
    }
}

