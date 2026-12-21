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

    // WAHA (compose.whatsapp.yaml): número de WhatsApp vinculado por QR. Misma WAHA_API_KEY que el contenedor.
    'waha' => [
        'url' => env('WAHA_URL', 'http://waha:3000'),
        'clave' => env('WAHA_API_KEY'),
        'sesion' => env('WAHA_SESSION', 'default'),
        'timeout' => (float) env('WAHA_TIMEOUT', 15),
    ],

    // WhatsApp Cloud API de Meta (developers.facebook.com → app → WhatsApp → API Setup). Con META_WHATSAPP_TEMPLATE
    // se envía esa plantilla aprobada; META_WHATSAPP_TEMPLATE_VARIABLES dice qué dato va en {{1}}, {{2}}… (mismos campos que Twilio).
    'whatsapp_meta' => [
        'token' => env('META_WHATSAPP_TOKEN'),
        'telefono_id' => env('META_WHATSAPP_PHONE_NUMBER_ID'),
        'version' => env('META_WHATSAPP_API_VERSION', 'v25.0'),
        'plantilla' => env('META_WHATSAPP_TEMPLATE'),
        'idioma' => env('META_WHATSAPP_TEMPLATE_LANG', 'es'),
        'plantilla_variables' => env('META_WHATSAPP_TEMPLATE_VARIABLES', ''),
        'timeout' => (float) env('META_WHATSAPP_TIMEOUT', 10),
    ],

    // WhatsApp por Twilio (sandbox para pruebas; en producción, número aprobado por Meta).
    // Con TWILIO_WHATSAPP_CONTENT_SID se envía esa plantilla; TWILIO_WHATSAPP_CONTENT_VARIABLES dice qué dato va en
    // {{1}}, {{2}}…: titulo, mensaje, enlace, codigo, asunto (código · título), fecha o sistema.
    'twilio' => [
        'sid' => env('TWILIO_ACCOUNT_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'whatsapp_desde' => env('TWILIO_WHATSAPP_FROM', '+14155238886'),
        'plantilla' => env('TWILIO_WHATSAPP_CONTENT_SID'),
        'plantilla_variables' => env('TWILIO_WHATSAPP_CONTENT_VARIABLES', 'titulo,mensaje,enlace'),
        'timeout' => (float) env('TWILIO_TIMEOUT', 10),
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

];
