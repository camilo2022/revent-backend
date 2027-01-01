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

    'unico' => [
        'base_url' => env('UNICO_BASE_URL', 'https://api.unicoanalytics.com.co'),
        'name' => env('UNICO_NAME'),
        'password' => env('UNICO_PASSWORD'),
        'fidelizacion_url' => env('UNICO_FIDELIZACION_URL', 'https://fidelizacionapi.uniapps.com.co/api/fidelizacion/contact/find-contact-list'),
    ],

    'altervision' => [
        'url' => env('ALTERVISION_URL', 'https://api.painelalter.com'),
        'username' => env('ALTERVISION_USERNAME'),
        'password' => env('ALTERVISION_PASSWORD'),
        // Alias de la tienda en AlterVision => id de bodega de Siigo. Una tienda nueva que no esté aquí se busca por el nombre
        'stores' => [
            197 => 3,   // ALEGRA
            491 => 24,  // PORTAL
            532 => 28,  // PLAZA DEL SOL
            537 => 9,   // MAYALES
            558 => 19,  // NUESTRO MONTERIA
            560 => 22,  // ALAMEDAS
            587 => 32,  // CASTELLANA
            592 => 17,  // OCEAN MALL
            596 => 33,  // UNICO BQ
            649 => 37,  // CARNAVAL
            671 => 46,  // GUATAPURI
            686 => 49,  // VENTURA PLAZA
            704 => 51,  // UNICO CALI
            708 => 50,  // FABRICATO
            732 => 56,  // CARIBE PLAZA 2
            740 => 58,  // GRAN MANZANA
            750 => 57,  // MAYORCA
            755 => 59,  // NUESTRO ATLANTICO
            764 => 62,  // NUESTRO URABÁ
            768 => 66,  // GUACARI SINCELEJO
            775 => 69,  // NUESTRO BOGOTÁ
            781 => 63,  // NUESTRO CARTAGO
            783 => 93,  // MALL PLAZA CARTAGENA
        ],
    ],

];
