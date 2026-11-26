<?php

return [

    'payment_gateway' => [
        'url' => env('PAYMENT_GATEWAY_URL', 'https://api.gateway.example.com/v1'),
        'secret' => env('PAYMENT_GATEWAY_SECRET'),
    ],

    'crm' => [
        'url' => env('CRM_URL', 'https://api.crm.example.com/v2'),
        'token' => env('CRM_TOKEN'),
    ],

];
