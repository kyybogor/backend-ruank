<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthLoginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('brand_profiles');
        Schema::dropIfExists('professional_profiles');
        Schema::dropIfExists('login_attempts');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 100);
            $table->string('email', 100)->unique();
            $table->string('password', 255);
            $table->string('role', 20)->default('client');
            $table->string('avatar', 255)->nullable();
            $table->string('foto_profile', 255)->nullable();
            $table->tinyInteger('is_verified')->default(0);
            $table->string('remember_token', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('login_attempts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 100)->nullable();
            $table->string('ip_address', 45);
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('attempted_at')->useCurrent();
        });

        Schema::create('professional_profiles', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('status_kurasi', 20)->default('pending');
        });

        Schema::create('brand_profiles', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('nama_brand', 150)->nullable();
            $table->string('kategori_produk', 100)->nullable();
            $table->string('status_verifikasi', 20)->default('pending');
            $table->text('catatan_admin')->nullable();
        });
    }

    public function test_verified_client_login_returns_php_equivalent_session(): void
    {
        $userId = DB::table('users')->insertGetId([
            'nama' => 'Nuha Qanita',
            'email' => 'client@ruank.co',
            'password' => password_hash('secret123', PASSWORD_BCRYPT),
            'role' => 'client',
            'foto_profile' => 'avatar_nuha.jpg',
            'is_verified' => 1,
        ]);

        DB::table('login_attempts')->insert([
            'email' => 'client@ruank.co',
            'ip_address' => '127.0.0.1',
            'attempted_at' => now(),
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'client@ruank.co',
            'password' => 'secret123',
            'remember' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('session.user_id', $userId)
            ->assertJsonPath('session.nama', 'Nuha Qanita')
            ->assertJsonPath('session.email', 'client@ruank.co')
            ->assertJsonPath('session.role', 'client')
            ->assertJsonPath('session.avatar', 'avatar_nuha.jpg');

        $this->assertNotEmpty($response->json('session.remember_token'));
        $this->assertDatabaseCount('login_attempts', 0);
    }

    public function test_unverified_client_is_rejected_with_403(): void
    {
        DB::table('users')->insert([
            'nama' => 'Belum Verif',
            'email' => 'unverified@ruank.co',
            'password' => password_hash('secret123', PASSWORD_BCRYPT),
            'role' => 'client',
            'is_verified' => 0,
        ]);

        $this->postJson('/api/login', [
            'email' => 'unverified@ruank.co',
            'password' => 'secret123',
        ])->assertStatus(403)
            ->assertJsonPath('status', 'unverified');
    }

    public function test_professional_requires_approved_kurasi(): void
    {
        $userId = DB::table('users')->insertGetId([
            'nama' => 'Arsitek Pending',
            'email' => 'pro@ruank.co',
            'password' => password_hash('secret123', PASSWORD_BCRYPT),
            'role' => 'professional',
            'is_verified' => 1,
        ]);

        DB::table('professional_profiles')->insert([
            'user_id' => $userId,
            'status_kurasi' => 'pending',
        ]);

        $this->postJson('/api/login', [
            'email' => 'pro@ruank.co',
            'password' => 'secret123',
        ])->assertStatus(403)
            ->assertJsonPath('status', 'pending_kurasi');

        DB::table('professional_profiles')
            ->where('user_id', $userId)
            ->update(['status_kurasi' => 'approved']);

        $this->postJson('/api/login', [
            'email' => 'pro@ruank.co',
            'password' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('session.role', 'professional');
    }

    public function test_brand_requires_approved_verification(): void
    {
        $userId = DB::table('users')->insertGetId([
            'nama' => 'Brand Owner',
            'email' => 'brand@ruank.co',
            'password' => password_hash('secret123', PASSWORD_BCRYPT),
            'role' => 'brand',
            'is_verified' => 1,
        ]);

        DB::table('brand_profiles')->insert([
            'user_id' => $userId,
            'nama_brand' => 'Kayu Jati Studio',
            'status_verifikasi' => 'pending',
        ]);

        $this->postJson('/api/login', [
            'email' => 'brand@ruank.co',
            'password' => 'secret123',
        ])->assertStatus(403)
            ->assertJsonPath('status', 'pending_verifikasi_brand');

        DB::table('brand_profiles')
            ->where('user_id', $userId)
            ->update(['status_verifikasi' => 'approved']);

        $this->postJson('/api/login', [
            'email' => 'brand@ruank.co',
            'password' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('session.role', 'brand');
    }

    public function test_wrong_password_logs_attempt_and_blocks_after_10_failures(): void
    {
        DB::table('users')->insert([
            'nama' => 'User Uji',
            'email' => 'uji@ruank.co',
            'password' => password_hash('secret123', PASSWORD_BCRYPT),
            'role' => 'client',
            'is_verified' => 1,
        ]);

        for ($i = 1; $i <= 9; $i++) {
            $this->postJson('/api/login', [
                'email' => 'uji@ruank.co',
                'password' => 'salah999',
            ])->assertStatus(401)
                ->assertJsonPath('sisa_percobaan', 10 - $i);
        }

        // Kegagalan ke-10 tercatat lalu percobaan berikutnya diblokir 429
        $this->postJson('/api/login', [
            'email' => 'uji@ruank.co',
            'password' => 'salah999',
        ])->assertStatus(401);

        $this->postJson('/api/login', [
            'email' => 'uji@ruank.co',
            'password' => 'secret123',
        ])->assertStatus(429)
            ->assertJsonPath('status', 'blocked');
    }
}
