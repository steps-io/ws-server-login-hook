<?php


return [
    'supported_models' => [
        // EX : 'user' => User::class,
    ],
    'whatsapp_reciver_number' => env('WHATSAPP_RECIVER_NUMBER'),
    'ws_service' => Steps\WsLoginHook\Services\WhatsappAuthHandler::class,
];