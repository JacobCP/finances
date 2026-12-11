<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Bank feeds (.specs/finances.md: Plaid first, SimpleFIN Bridge if Plaid
    | refuses or a bank won't connect). Blank Plaid keys and the Connect with
    | Plaid button says Plaid isn't set up; nothing else breaks. PLAID_ENV is
    | sandbox or production. PLAID_REDIRECT_URI is needed only for banks that
    | sign in through their own site (OAuth): set it to APP_URL/connections and
    | register the same address in Plaid's dashboard.
    */
    'plaid' => [
        'client_id' => env('PLAID_CLIENT_ID'),
        'secret' => env('PLAID_SECRET'),
        'env' => env('PLAID_ENV', 'sandbox'),
        'country_codes' => array_values(array_filter(array_map(fn ($code) => strtoupper(trim($code)), explode(',', (string) env('PLAID_COUNTRY_CODES', 'CA,US'))))),
        'redirect_uri' => env('PLAID_REDIRECT_URI'),
    ],

    // The only hosts a SimpleFIN setup token or access URL may point at.
    'simplefin' => [
        'hosts' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('SIMPLEFIN_HOSTS', 'beta-bridge.simplefin.org,bridge.simplefin.org')))))),
    ],

];
