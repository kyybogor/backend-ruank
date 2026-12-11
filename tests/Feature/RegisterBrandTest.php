<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RegisterBrandTest extends TestCase
{
    /** @var array<int, string> */
    private array $uploadedTestPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('brand_profiles');
        Schema::dropIfExists('users');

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

        Schema::create('brand_profiles', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('nama_brand', 150);
            $table->string('nama_perusahaan', 150)->nullable();
            $table->string('kategori_produk', 100)->nullable();
            $table->text('deskripsi')->nullable();
            $table->string('telepon_bisnis', 30)->nullable();
            $table->text('alamat_bisnis')->nullable();
            $table->string('provinsi', 100)->nullable();
            $table->string('kota', 100)->nullable();
            $table->string('kecamatan', 100)->nullable();
            $table->string('kode_pos', 10)->nullable();
            $table->decimal('origin_lat', 10, 8)->nullable();
            $table->decimal('origin_lng', 11, 8)->nullable();
            $table->tinyInteger('is_address_verified')->default(0);
            $table->string('file_ktp', 255);
            $table->string('file_npwp', 255)->nullable();
            $table->string('file_logo', 255)->nullable();
            $table->string('status_verifikasi', 20)->default('pending');
            $table->text('catatan_admin')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->uploadedTestPaths as $fileName) {
            $full = public_path('uploads/brand_verif/'.$fileName);
            if (is_file($full)) {
                @unlink($full);
            }
        }
        parent::tearDown();
    }

    public function test_register_brand_validates_mandatory_bank_category_and_ktp(): void
    {
        $res = $this->post('/api/register/brand', [
            'nama' => 'Hendra Wijaya',
            'email' => 'hendra@vivere.co.id',
            'telepon' => '081234567890',
            'password' => 'rahasia123',
            'konfirmasi' => 'rahasia123',
            'nama_brand' => 'Vivere Studio',
        ], ['Accept' => 'application/json']);

        $res->assertStatus(422)
            ->assertJsonPath('success', false);
        $msg = (string) $res->json('message');
        $this->assertStringContainsString('rekening bank', $msg);
        $this->assertStringContainsString('Kategori produk', $msg);
        $this->assertStringContainsString('KTP', $msg);
    }

    public function test_register_brand_persists_user_profile_documents_and_status(): void
    {
        $ktp = UploadedFile::fake()->create('ktp.jpg', 120, 'image/jpeg');
        $npwp = UploadedFile::fake()->create('npwp.pdf', 150, 'application/pdf');
        $logo = UploadedFile::fake()->create('logo.png', 90, 'image/png');

        $res = $this->post('/api/register/brand', [
            'nama' => 'Sinta Marlina',
            'email' => 'sinta@dekoru.id',
            'telepon' => '+6281298765432',
            'password' => 'brandpass123',
            'konfirmasi' => 'brandpass123',
            'nama_bank' => 'BCA',
            'nomor_rekening' => '8877665544',
            'nama_pemilik_rekening' => 'PT Dekoru Living',
            'nama_brand' => 'Dekoru Living',
            'nama_perusahaan' => 'PT Dekoru Living Indonesia',
            'kategori_produk' => 'Furnitur & Living',
            'telepon_bisnis' => '081298765432',
            'alamat_bisnis' => 'Jl. Raya Industri No. 12, Cikarang',
            'provinsi' => 'Jawa Barat',
            'brand_kota' => 'Kab. Bekasi',
            'kecamatan' => 'Cikarang Barat',
            'kode_pos' => '17530',
            'origin_lat' => '-6.2889',
            'origin_lng' => '107.1145',
            'brand_file_ktp' => $ktp,
            'file_npwp' => $npwp,
            'file_logo' => $logo,
            'terms_agreed' => '1',
        ], ['Accept' => 'application/json']);

        $res->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'pending_verification')
            ->assertJsonPath('data.nama_brand', 'Dekoru Living')
            ->assertJsonPath('data.status_verifikasi', 'pending');

        $user = DB::table('users')->where('email', 'sinta@dekoru.id')->first();
        $this->assertNotNull($user);
        $this->assertSame('brand', $user->role);
        $this->assertSame('081298765432', $user->telepon);
        $this->assertSame('BCA', $user->nama_bank);
        $this->assertSame(0, (int) $user->is_verified);

        $profile = DB::table('brand_profiles')->where('user_id', $user->id)->first();
        $this->assertNotNull($profile);
        $this->assertSame('Dekoru Living', $profile->nama_brand);
        $this->assertSame('Furnitur & Living', $profile->kategori_produk);
        $this->assertSame('17530', $profile->kode_pos);
        $this->assertSame(1, (int) $profile->is_address_verified);
        $this->uploadedTestPaths[] = $profile->file_ktp;
        if ($profile->file_npwp) $this->uploadedTestPaths[] = $profile->file_npwp;
        if ($profile->file_logo) $this->uploadedTestPaths[] = $profile->file_logo;
        $this->assertFileExists(public_path('uploads/brand_verif/'.$profile->file_ktp));

        $statusRes = $this->getJson('/api/register/brand/status?email=sinta@dekoru.id');
        $statusRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nama_brand', 'Dekoru Living')
            ->assertJsonPath('data.status_verifikasi', 'pending');
    }

    public function test_web_storage_writes_to_configured_web_root_and_forwards_in_production(): void
    {
        $tempWebRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ruank_web_test_'.uniqid();
        config(['services.ruank_web.root_path' => $tempWebRoot]);
        config(['services.ruank_web.upload_url' => '']);

        $ktp = UploadedFile::fake()->create('ktp.jpg', 80, 'image/jpeg');
        $res = $this->post('/api/register/brand', [
            'nama' => 'Tania Kusuma',
            'email' => 'tania@webroot.id',
            'telepon' => '081234567899',
            'password' => 'rahasia123',
            'konfirmasi' => 'rahasia123',
            'nama_bank' => 'Mandiri',
            'nomor_rekening' => '1122334455',
            'nama_pemilik_rekening' => 'Tania Kusuma',
            'nama_brand' => 'Atelier Tania',
            'kategori_produk' => 'Dekorasi & Soft Furnishing',
            'brand_file_ktp' => $ktp,
            'terms_agreed' => '1',
        ], ['Accept' => 'application/json']);

        $res->assertStatus(201);
        $savedName = (string) DB::table('brand_profiles')
            ->where('nama_brand', 'Atelier Tania')
            ->value('file_ktp');
        $savedFull = $tempWebRoot.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'brand_verif'.DIRECTORY_SEPARATOR.$savedName;
        $this->assertFileExists($savedFull);
        @unlink($savedFull);
        @rmdir($tempWebRoot.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'brand_verif');
        @rmdir($tempWebRoot.DIRECTORY_SEPARATOR.'uploads');
        @rmdir($tempWebRoot);

        // Mode production ruank.co via HTTP upload_url
        config(['services.ruank_web.upload_url' => 'https://ruank.co/api_upload_mobile.php']);
        config(['services.ruank_web.upload_token' => 'prod-secret']);
        Http::fake([
            'https://ruank.co/api_upload_mobile.php' => Http::response(['success' => true], 200),
        ]);

        $resProd = $this->post('/api/register/brand', [
            'nama' => 'Bima Sakti',
            'email' => 'bima@prodruank.id',
            'telepon' => '081234567800',
            'password' => 'rahasia123',
            'konfirmasi' => 'rahasia123',
            'nama_bank' => 'BNI',
            'nomor_rekening' => '9988776655',
            'nama_pemilik_rekening' => 'Bima Sakti',
            'nama_brand' => 'Bima Woods',
            'kategori_produk' => 'Material & Finishing Arsitektur',
            'brand_file_ktp' => UploadedFile::fake()->create('ktp_prod.jpg', 80, 'image/jpeg'),
            'terms_agreed' => '1',
        ], ['Accept' => 'application/json']);

        $resProd->assertStatus(201);
        Http::assertSent(static function ($request): bool {
            return $request->url() === 'https://ruank.co/api_upload_mobile.php'
                && $request->hasHeader('X-Ruank-Upload-Token', 'prod-secret');
        });
    }
}

