<?php

declare(strict_types=1);

return [
    // conexão:queue => segundos que o heartbeat pode esperar. Acima
    // de 60, porque o monitor:queues roda a cada minuto.
    'queues' => [
        'redis:default' => 120,
        'redis:emails' => 300,
    ],
];
