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

    'docker' => [
        'socket' => env('DOCKER_SOCKET', '/var/run/docker.sock'),
        // Nombres de contenedor (separados por comas) que no se pueden detener ni reiniciar desde el panel.
        'protected' => env('DOCKER_PROTECTED_CONTAINERS'),
    ],

    'n8n' => [
        'url' => env('N8N_BASE_URL', env('N8N_API_URL', 'http://n8n:5678')),
        'api_key' => env('N8N_API_KEY'),
    ],
    'cloudflare' => [
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        // Zonas que el panel puede gestionar, separadas por comas. Por defecto, solo CLOUDFLARE_ZONE_ID.
        'allowed_zones' => env('CLOUDFLARE_ALLOWED_ZONES'),
    ],

    'ovh' => [
        'endpoint' => env('OVH_ENDPOINT', 'https://eu.api.ovh.com/1.0'),
        'application_key' => env('OVH_APPLICATION_KEY'),
        'application_secret' => env('OVH_APPLICATION_SECRET'),
        'consumer_key' => env('OVH_CONSUMER_KEY'),
    ],

];
