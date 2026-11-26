<?php

// ... (connections de banco omitidas)

return [

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', 'loja_database_'),
        ],

        // queue e Horizon: servidor com noeviction
        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        // cache e sessões: outro servidor, que pode apagar chaves
        'cache' => [
            'host' => env('REDIS_CACHE_HOST', '127.0.0.1'),
            'port' => env('REDIS_CACHE_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '0'),
        ],

    ],

];
