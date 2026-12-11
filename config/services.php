<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | RUANK Web Storage (Lokal XAMPP & Production ruank.co)
    |--------------------------------------------------------------------------
    | Lokal: isi RUANK_WEB_ROOT_PATH="C:/xampp3/htdocs/ruank" di .env agar
    | foto KTP, selfie, portofolio, & NPWP langsung tampil di admin web lokal.
    | Production: ganti RUANK_WEB_UPLOAD_URL="https://ruank.co/api_upload_mobile.php"
    | (atau arahkan RUANK_WEB_ROOT_PATH ke folder web jika 1 VPS dengan ruank.co).
    */
    'ruank_web' => [
        'root_path' => env('RUANK_WEB_ROOT_PATH', ''),
        // Base URL web RUANK untuk gambar proyek/portofolio/brand yang disajikan di app mobile.
        // Lokal: http://192.168.1.19/ruank | Production: https://ruank.co
        'web_url' => env('RUANK_WEB_URL', 'https://ruank.co'),
        'upload_url' => env('RUANK_WEB_UPLOAD_URL', ''),
        'upload_token' => env('RUANK_WEB_UPLOAD_TOKEN', ''),
    ],

];
