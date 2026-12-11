<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordOtpMail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ForgotPasswordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        foreach (['password_reset_otps', 'otp_logs', 'users'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama', 100);
            $table->string('email', 100)->unique();
            $table->string('password', 255);
            $table->tinyInteger('is_verified')->default(0);
            $table->timestamps();
        });

        Schema::create('password_reset_otps', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('email', 255);
            $table->string('otp_code', 6);
            $table->dateTime('otp_expired');
            $table->integer('otp_attempt')->default(0);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('otp_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 100);
            $table->string('ip_address', 45);
            $table->string('action', 30);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function test_forgot_password_send_verify_and_reset_password_flow(): void
    {
        Mail::fake();

        $userId = DB::table('users')->insertGetId([
            'nama' => 'Dina Sari',
            'email' => 'dina@ruank.co',
            'password' => password_hash('oldpassword1', PASSWORD_BCRYPT),
            'is_verified' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Send OTP
        $sendRes = $this->postJson('/api/forgot-password/send-otp', [
            'email' => 'dina@ruank.co',
        ]);
        $sendRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('resend_cooldown_seconds', 50);

        $otpRow = DB::table('password_reset_otps')->where('user_id', $userId)->first();
        $this->assertNotNull($otpRow);

        Mail::assertSent(ResetPasswordOtpMail::class, function (ResetPasswordOtpMail $mail) use ($otpRow): bool {
            $html = $mail->render();

            return $mail->hasTo('dina@ruank.co') && str_contains($html, $otpRow->otp_code);
        });

        // 2. Wrong OTP increments attempt
        $wrongRes = $this->postJson('/api/forgot-password/verify-otp', [
            'email' => 'dina@ruank.co',
            'otp' => '000000',
        ]);
        if ($otpRow->otp_code !== '000000') {
            $wrongRes->assertStatus(422)->assertJsonPath('success', false);
        }

        // 3. Valid OTP issues reset_token & deletes OTP row
        $verifyRes = $this->postJson('/api/forgot-password/verify-otp', [
            'email' => 'dina@ruank.co',
            'otp' => $otpRow->otp_code,
        ]);
        $verifyRes->assertOk()
            ->assertJsonPath('success', true);

        $resetToken = (string) $verifyRes->json('reset_token');
        $this->assertNotEmpty($resetToken);
        $this->assertFalse(DB::table('password_reset_otps')->where('id', $otpRow->id)->exists());

        // 4. Reset password updates hash cleanly
        $resetRes = $this->postJson('/api/forgot-password/reset-password', [
            'email' => 'dina@ruank.co',
            'reset_token' => $resetToken,
            'password' => 'newsecret123',
            'konfirmasi' => 'newsecret123',
        ]);
        $resetRes->assertOk()->assertJsonPath('success', true);

        $updatedHash = (string) DB::table('users')->where('id', $userId)->value('password');
        $this->assertTrue(password_verify('newsecret123', $updatedHash));
    }

    public function test_unregistered_email_returns_neutral_success_without_sending_mail(): void
    {
        Mail::fake();

        $res = $this->postJson('/api/forgot-password/send-otp', [
            'email' => 'tidakada@ruank.co',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        Mail::assertNothingSent();
    }
}

