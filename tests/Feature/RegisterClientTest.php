<?php

namespace Tests\Feature;

use App\Mail\ClientOtpMail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RegisterClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        Schema::dropIfExists('otp_logs');
        Schema::dropIfExists('pending_users');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 100);
            $table->string('email', 100)->unique();
            $table->string('password', 255);
            $table->string('telepon', 20)->nullable();
            $table->string('lokasi', 150)->nullable();
            $table->string('role', 20)->default('client');
            $table->string('avatar', 255)->nullable();
            $table->string('foto_profile', 255)->nullable();
            $table->string('nama_bank', 50)->nullable();
            $table->string('nomor_rekening', 50)->nullable();
            $table->string('nama_pemilik_rekening', 100)->nullable();
            $table->tinyInteger('is_verified')->default(0);
            $table->string('remember_token', 64)->nullable();
            $table->string('referral_code', 100)->default('');
            $table->integer('referred_user_id')->default(0);
            $table->timestamps();
        });

        Schema::create('pending_users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 100);
            $table->string('email', 100);
            $table->string('password', 255);
            $table->string('telepon', 20)->nullable();
            $table->string('lokasi', 150)->nullable();
            $table->string('role', 20)->default('client');
            $table->string('otp_code', 6);
            $table->dateTime('otp_expired');
            $table->tinyInteger('otp_attempt')->default(0);
            $table->dateTime('otp_locked_until')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->string('nama_bank', 50)->nullable();
            $table->string('nomor_rekening', 50)->nullable();
            $table->string('nama_pemilik_rekening', 100)->nullable();
        });

        Schema::create('otp_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 100);
            $table->string('ip_address', 45);
            $table->string('action', 30);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function test_locations_returns_all_indonesian_regencies_and_filters_by_query(): void
    {
        $allResponse = $this->getJson('/api/register/client/locations');

        $allResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total', 514)
            ->assertJsonCount(514, 'data');

        $this->getJson('/api/register/client/locations?q=Jakarta')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['city' => 'Kota Jakarta Selatan', 'province' => 'DKI Jakarta'])
            ->assertJsonFragment(['city' => 'Kab. Kepulauan Seribu', 'province' => 'DKI Jakarta']);

        $this->getJson('/api/register/client/locations?q=Jayapura')
            ->assertOk()
            ->assertJsonFragment(['city' => 'Kota Jayapura', 'province' => 'Papua']);

        $this->getJson('/api/register/client/locations?q=Solo')
            ->assertOk()
            ->assertJsonFragment(['city' => 'Kota Surakarta', 'province' => 'Jawa Tengah']);
    }

    public function test_locations_falls_back_to_geocoding_for_subdistrict_queries(): void
    {
        Http::fake([
            'api.tomtom.com/*' => Http::response([
                'results' => [
                    [
                        'poi' => ['name' => 'Kemang'],
                        'address' => [
                            'municipality' => 'Jakarta Selatan',
                            'countrySubdivision' => 'DKI Jakarta',
                            'freeformAddress' => 'Kemang, Jakarta Selatan, DKI Jakarta',
                        ],
                        'position' => ['lat' => -6.2607, 'lon' => 106.8133],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/register/client/locations?q=Kemang');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.city', 'Jakarta Selatan')
            ->assertJsonPath('data.0.province', 'DKI Jakarta');
    }

    public function test_check_email_detects_verified_and_available_emails(): void
    {
        DB::table('users')->insert([
            'nama' => 'Existing Client',
            'email' => 'taken@ruank.co',
            'password' => password_hash('secret123', PASSWORD_BCRYPT),
            'role' => 'client',
            'is_verified' => 1,
        ]);

        $this->getJson('/api/register/client/check-email?email=taken@ruank.co')
            ->assertOk()
            ->assertJsonPath('exists', true);

        $this->getJson('/api/register/client/check-email?email=fresh@ruank.co')
            ->assertOk()
            ->assertJsonPath('exists', false);
    }

    public function test_register_client_stores_pending_user_and_sends_otp_email(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/register/client', [
            'nama' => 'Nuha Qanita',
            'email' => 'nuha@ruank.co',
            'telepon' => '+6281234567890',
            'password' => 'rahasia88',
            'konfirmasi' => 'rahasia88',
            'lokasi' => 'Jakarta Selatan',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'otp_sent')
            ->assertJsonPath('email', 'nuha@ruank.co')
            ->assertJsonPath('role', 'client');

        $pending = DB::table('pending_users')->where('email', 'nuha@ruank.co')->first();
        $this->assertNotNull($pending);
        $this->assertSame('081234567890', $pending->telepon);
        $this->assertSame('Jakarta Selatan', $pending->lokasi);
        $this->assertSame(6, strlen($pending->otp_code));

        Mail::assertSent(ClientOtpMail::class, function (ClientOtpMail $mail) use ($pending): bool {
            return $mail->hasTo('nuha@ruank.co')
                && $mail->otp === $pending->otp_code
                && $mail->isResend === false;
        });

        $this->assertDatabaseHas('otp_logs', [
            'email' => 'nuha@ruank.co',
            'action' => 'send',
        ]);
    }

    public function test_register_client_rejects_verified_duplicate_email(): void
    {
        Mail::fake();

        DB::table('users')->insert([
            'nama' => 'Sudah Ada',
            'email' => 'ada@ruank.co',
            'telepon' => '081299998888',
            'password' => password_hash('rahasia88', PASSWORD_BCRYPT),
            'role' => 'client',
            'is_verified' => 1,
        ]);

        $this->postJson('/api/register/client', [
            'nama' => 'Nuha Baru',
            'email' => 'ada@ruank.co',
            'telepon' => '081234567890',
            'password' => 'rahasia88',
            'konfirmasi' => 'rahasia88',
            'lokasi' => 'Kota Bandung',
        ])->assertStatus(422)
            ->assertJsonPath('status', 'email_exists');

        Mail::assertNothingSent();
    }

    public function test_verify_otp_handles_wrong_attempts_and_activates_client_account(): void
    {
        Mail::fake();

        $this->postJson('/api/register/client', [
            'nama' => 'Nuha Qanita',
            'email' => 'verify@ruank.co',
            'telepon' => '081234567890',
            'password' => 'rahasia88',
            'konfirmasi' => 'rahasia88',
            'lokasi' => 'Kota Surabaya',
        ])->assertOk();

        $pending = DB::table('pending_users')->where('email', 'verify@ruank.co')->first();
        $wrongOtp = $pending->otp_code === '000000' ? '111111' : '000000';

        // 1x salah -> sisa 4 kali
        $this->postJson('/api/register/client/verify-otp', [
            'email' => 'verify@ruank.co',
            'otp' => $wrongOtp,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'otp')
            ->assertJsonPath('sisa', 4);

        // OTP benar -> akun dipindah ke users & pending_users dihapus
        $verifyOk = $this->postJson('/api/register/client/verify-otp', [
            'email' => 'verify@ruank.co',
            'otp' => $pending->otp_code,
        ]);

        $verifyOk->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('nama', 'Nuha Qanita')
            ->assertJsonPath('role', 'client')
            ->assertJsonPath('session.email', 'verify@ruank.co');

        $this->assertDatabaseHas('users', [
            'email' => 'verify@ruank.co',
            'lokasi' => 'Kota Surabaya',
            'role' => 'client',
            'is_verified' => 1,
        ]);
        $this->assertDatabaseMissing('pending_users', ['email' => 'verify@ruank.co']);
        $this->assertDatabaseHas('otp_logs', [
            'email' => 'verify@ruank.co',
            'action' => 'verify_success',
        ]);
    }

    public function test_resend_otp_enforces_cooldown_and_sends_new_otp(): void
    {
        Mail::fake();

        $this->postJson('/api/register/client', [
            'nama' => 'Nuha Resend',
            'email' => 'resend@ruank.co',
            'telepon' => '081234567891',
            'password' => 'rahasia88',
            'konfirmasi' => 'rahasia88',
            'lokasi' => 'Kota Depok',
        ])->assertOk();

        // Langsung resend < 1 menit -> ditolak toofast
        $this->postJson('/api/register/client/resend-otp', [
            'email' => 'resend@ruank.co',
        ])->assertStatus(429)
            ->assertJsonPath('error_code', 'toofast');

        // Simulasikan log send sebelumnya sudah lewat 2 menit
        DB::table('otp_logs')
            ->where('email', 'resend@ruank.co')
            ->update(['created_at' => now()->subMinutes(2)]);

        $this->postJson('/api/register/client/resend-otp', [
            'email' => 'resend@ruank.co',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'otp_resent');

        Mail::assertSent(ClientOtpMail::class, function (ClientOtpMail $mail): bool {
            return $mail->hasTo('resend@ruank.co') && $mail->isResend === true;
        });
    }

    public function test_client_otp_mail_renders_and_sends_without_errors(): void
    {
        $mail = new ClientOtpMail('Rizky Saputro', '654321', false);
        $rendered = $mail->render();

        $this->assertStringContainsString('Rizky Saputro', $rendered);
        $this->assertStringContainsString('654321', $rendered);

        Mail::mailer('array')->to('rizky@ruank.co', 'Rizky Saputro')->send($mail);
        $this->assertTrue(true);
    }
}
