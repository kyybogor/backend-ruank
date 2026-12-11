<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResetPasswordOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $nama,
        public readonly string $otp,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset Password RUANK');
    }

    public function content(): Content
    {
        return new Content(htmlString: $this->buildHtmlBody());
    }

    private function buildHtmlBody(): string
    {
        $safeNama = e($this->nama);
        $safeOtp = e($this->otp);

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <style>
    body { font-family:'Segoe UI',Arial,sans-serif; background:#f4f7f5; margin:0; padding:0; }
    .wrap { max-width:480px; margin:40px auto; background:#fff; border-radius:16px;
            overflow:hidden; box-shadow:0 4px 24px rgba(0,137,85,.10); }
    .header { background:#008955; padding:32px; text-align:center; }
    .header h1 { color:#fff; margin:0; font-size:24px; letter-spacing:1px; }
    .body { padding:32px; }
    .body p { color:#555; font-size:14px; line-height:1.6; margin:0 0 20px; }
    .otp-box { background:#f4f7f5; border:2px dashed #008955; border-radius:12px;
               text-align:center; padding:20px; margin:24px 0; }
    .otp-box span { font-size:40px; font-weight:700; color:#008955;
                    letter-spacing:10px; font-family:monospace; }
    .note { font-size:12px; color:#999; margin-top:6px; }
    .footer { background:#f4f7f5; text-align:center; padding:16px; font-size:11px; color:#aaa; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="header"><h1>RUANK</h1></div>
    <div class="body">
      <p>Halo <strong>{$safeNama}</strong>,</p>
      <p>Kami menerima permintaan untuk mengatur ulang password akun RUANK kamu.</p>
      <p>Gunakan kode OTP berikut:</p>
      <div class="otp-box">
        <span>{$safeOtp}</span>
        <p class="note">Berlaku selama <strong>5 menit</strong></p>
      </div>
      <p>Jika kamu tidak merasa meminta reset password, abaikan email ini.</p>
    </div>
    <div class="footer">&copy; 2026 RUANK. All rights reserved.</div>
  </div>
</body>
</html>
HTML;
    }
}

