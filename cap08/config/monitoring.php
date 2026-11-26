<?php

declare(strict_types=1);

// Limites do monitoramento das seções 8.6 e 8.7.
return [
    // conexão:queue => segundos que o heartbeat pode esperar. Acima
    // de 60, porque o monitor:queues roda a cada minuto.
    'queues' => [
        'redis:default' => 120,
        'redis:emails' => 300,
    ],

    // horas que um batch pode ficar aberto
    'batch_hours' => 6,
];
