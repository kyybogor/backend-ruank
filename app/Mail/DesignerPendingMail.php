<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DesignerPendingMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $nama,
        public readonly string $email,
        public readonly string $profesiLabel,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Pendaftaran Mitra RUANK Sedang Ditinjau');
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->buildHtmlBody(),
        );
    }

    private function buildHtmlBody(): string
    {
        $safeNama = e($this->nama);
        $safeEmail = e($this->email);
        $safeProfesi = e($this->profesiLabel);

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <style>
    body {
      font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
      background:#ffffff; margin:0; padding:0;
      -webkit-text-size-adjust:100%;
    }
    table { border-collapse:collapse; }
    .outer-pad { padding:40px 20px; }
    .wrap {
      max-width:560px; margin:0 auto; background:#ffffff;
      border:1px solid #e3e7e5; border-radius:16px; overflow:hidden;
    }
    .card-pad { padding:40px 40px 8px; }
    .header { padding:0 0 14px; font-weight:800; font-size:20px; letter-spacing:1.2px; color:#142c24; }
    .eyebrow {
      display:inline-block; color:#b45309; font-size:12px; font-weight:700;
      letter-spacing:.4px; margin:20px 0 10px;
    }
    .headline {
      font-size:24px; line-height:1.3; font-weight:800; color:#142c24;
      margin:0 0 14px; letter-spacing:-.3px;
    }
    .lead {
      color:#5c655f; font-size:14.5px; line-height:1.7; margin:0 0 26px;
    }
    .lead strong { color:#142c24; }
    .divider { border:none; border-top:1px solid #eef1ef; margin:0 0 26px; }
    .detail-table { width:100%; margin:0 0 30px; border-collapse:collapse; }
    .detail-table td {
      padding:11px 0; font-size:13.5px; border-bottom:1px solid #eef1ef; vertical-align:top;
    }
    .detail-table tr:last-child td { border-bottom:none; }
    .detail-table .k { color:#8a938e; width:110px; font-weight:500; }
    .detail-table .v { color:#142c24; font-weight:700; }
    .detail-table .v a { color:#008955; text-decoration:none; }
    .badge-pending {
      display:inline-block; background:#fff3e0;
      color:#e65100; font-size:12.5px; font-weight:700;
      padding:4px 12px; border-radius:999px; border:1px solid #ffccbc;
    }
    .eta-box {
      background:#fff8e1; border-left:3px solid #f59e0b;
      padding:16px 20px; margin:0 0 28px; border-radius:0 8px 8px 0;
    }
    .eta-box p { margin:0; font-size:13.5px; color:#7c4a03; line-height:1.65; }
    .steps-title {
      font-size:11.5px; font-weight:700; color:#8a938e;
      text-transform:uppercase; letter-spacing:.7px; margin:0 0 16px;
    }
    .step-row { display:table; width:100%; margin-bottom:14px; }
    .step-icon-cell { display:table-cell; width:26px; vertical-align:top; }
    .step-icon-num {
      width:20px; height:20px; border-radius:50%;
      background:#e8f3ee; color:#008955; font-size:11px; font-weight:700;
      text-align:center; line-height:20px;
    }
    .step-text-cell {
      display:table-cell; vertical-align:top; padding-left:10px;
      font-size:13.5px; color:#3d4440; line-height:1.55; padding-top:1px;
    }
    .step-text-cell h4 { margin:0 0 2px; font-size:13.5px; font-weight:700; color:#142c24; }
    .step-text-cell p  { margin:0; font-size:12.5px; color:#8a938e; line-height:1.5; }
    .signoff { font-size:13.5px; color:#5c655f; margin:30px 0 0; line-height:1.7; }
    .signoff a { color:#008955; text-decoration:none; font-weight:600; }
    .footer {
      padding:24px 40px 32px; text-align:left; border-top:1px solid #eef1ef; margin-top:34px;
    }
    .footer p { font-size:11px; color:#a3aba6; margin:0 0 7px; line-height:1.6; }
  </style>
</head>
<body>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
    <tr>
      <td class="outer-pad">
        <div class="wrap">
          <div class="card-pad">
            <div class="header">RUANK</div>
            <span class="eyebrow">&#9203; MENUNGGU KURASI</span>
            <p class="headline">Halo {$safeNama}, pendaftaran kamu sedang kami tinjau</p>
            <p class="lead">
              Terima kasih telah mendaftarkan diri sebagai mitra profesional RUANK.
              Data dan dokumen kamu telah kami terima dan saat ini sedang dalam
              proses <strong>kurasi manual</strong> oleh tim kami.
            </p>
            <hr class="divider">
            <table class="detail-table">
              <tr><td class="k">Nama</td><td class="v">{$safeNama}</td></tr>
              <tr><td class="k">Email</td><td class="v"><a href="mailto:{$safeEmail}">{$safeEmail}</a></td></tr>
              <tr><td class="k">Profesi</td><td class="v">{$safeProfesi}</td></tr>
              <tr><td class="k">Status</td><td class="v"><span class="badge-pending">Menunggu Kurasi</span></td></tr>
            </table>
            <div class="eta-box">
              <p>Estimasi proses kurasi selesai <strong>maksimal 1x24 jam</strong>.</p>
            </div>
            <p class="steps-title">Proses selanjutnya</p>
            <div class="step-row">
              <div class="step-icon-cell"><div class="step-icon-num">1</div></div>
              <div class="step-text-cell"><h4>Pendaftaran Diterima</h4><p>Data dan dokumen berhasil kami simpan</p></div>
            </div>
            <div class="step-row">
              <div class="step-icon-cell"><div class="step-icon-num">2</div></div>
              <div class="step-text-cell"><h4>Kurasi Manual</h4><p>Tim RUANK meninjau profil dan dokumen kamu (maks. 1x24 jam)</p></div>
            </div>
            <div class="step-row">
              <div class="step-icon-cell"><div class="step-icon-num">3</div></div>
              <div class="step-text-cell"><h4>Notifikasi Hasil</h4><p>Kamu akan mendapat email konfirmasi persetujuan atau penolakan</p></div>
            </div>
            <div class="step-row">
              <div class="step-icon-cell"><div class="step-icon-num">4</div></div>
              <div class="step-text-cell"><h4>Akun Aktif</h4><p>Jika disetujui, kamu sudah bisa login dan mulai menerima proyek</p></div>
            </div>
            <p class="signoff">
              Ada pertanyaan? Balas email ini atau hubungi kami di
              <a href="mailto:ruank.noreply@gmail.com">ruank.noreply@gmail.com</a>
            </p>
          </div>
          <div class="footer">
            <p>&copy; 2026 RUANK. All rights reserved.</p>
          </div>
        </div>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }
}

