<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Stripe, Mailgun, Mandrill, and others. This file provides a sane
    | default location for this type of information, allowing packages
    | to have a conventional place to find your various credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
    ],

    'ses' => [
        'key' => env('SES_KEY'),
        'secret' => env('SES_SECRET'),
        'region' => 'us-east-1',
    ],

    'sparkpost' => [
        'secret' => env('SPARKPOST_SECRET'),
    ],

    'stripe' => [
        'model' => App\User::class,
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
    ],

    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID', 'bigbyte-smart-water-monitoring'),
        'api_key' => env('FIREBASE_WEB_API_KEY')
            ?: 'AIzaSyBDAL-hl5TlK97XX0Kek5Dye8Tw_IIq12g',
        'service_account_credentials' => env('FIREBASE_SERVICE_ACCOUNT_CREDENTIALS'),
    ],

    'courses_sso' => [
        'base_url' => env('COURSES_BASE_URL', 'https://bigbyteaquaventures.com/courses'),
        'secret' => env('COURSES_SSO_SECRET'),
    ],

    'inventory_api' => [
        'allow_local_dev' => env('BOTKEEPING_INVENTORY_ALLOW_LOCAL_DEV', false),
    ],

];
