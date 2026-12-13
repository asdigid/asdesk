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

    'cloudflare_dns' => [
        'token' => env('ASDIG_CLOUDFLARE_DNS_TOKEN'),
        'zone_id' => env('ASDIG_CLOUDFLARE_DNS_ZONE_ID'),
        'zone' => env('ASDIG_CLOUDFLARE_DNS_ZONE'),
    ],

    'namecheap_glue' => [
        'user' => env('ASDIG_NAMECHEAP_API_USER'),
        'key' => env('ASDIG_NAMECHEAP_API_KEY'),
        'client_ip' => env('ASDIG_NAMECHEAP_CLIENT_IP'),
        'sld' => env('ASDIG_NAMECHEAP_SLD'),
        'tld' => env('ASDIG_NAMECHEAP_TLD'),
    ],

];
