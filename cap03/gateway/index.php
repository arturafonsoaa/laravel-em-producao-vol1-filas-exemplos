<?php

// Gateway de pagamento de mentira do capítulo 3. Roda no servidor
// embutido do PHP (ver compose.yaml) e guarda tudo no Redis, fora do
// banco da app.
//
//   POST /charges        cobra; respeita o header Idempotency-Key
//   GET  /charges        lista as cobranças feitas
//   POST /_atraso/{s}    a próxima cobrança é gravada, mas a resposta
//                        demora {s} segundos: o cliente desiste antes
//                        e não fica sabendo que cobrou
//
// A chave segue a regra da Stripe: a mesma chave devolve a resposta
// guardada da primeira chamada, e a mesma chave com outros parâmetros
// dá erro.

declare(strict_types=1);

require '/app/vendor/autoload.php';

$redis = new Predis\Client([
    'host' => getenv('REDIS_HOST') ?: 'redis',
]);

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($method === 'POST' && preg_match('#^/_atraso/(\d+)$#', $path, $m)) {
    $redis->set('gateway:atraso', $m[1]);
    echo json_encode(['atraso' => (int) $m[1]]);
    return;
}

if ($method === 'GET' && $path === '/charges') {
    echo json_encode(array_map(
        fn (string $c): array => json_decode($c, true),
        $redis->lrange('gateway:charges', 0, -1),
    ));
    return;
}

if ($method !== 'POST' || $path !== '/charges') {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    return;
}

$body = json_decode(file_get_contents('php://input'), true) ?? [];
$key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;

if ($key !== null) {
    $saved = $redis->hget('gateway:keys', $key);

    if ($saved !== null) {
        $saved = json_decode($saved, true);

        if ($saved['request'] != $body) {
            http_response_code(400);
            echo json_encode(['error' => 'idempotency_key_reused']);
            return;
        }

        // a mesma chave: a resposta da primeira vez, sem cobrar
        echo json_encode($saved['response']);
        return;
    }
}

$charge = [
    'id' => 'ch_'.$redis->incr('gateway:seq'),
    'amount' => $body['amount'] ?? null,
    'reference' => $body['reference'] ?? null,
];

$redis->rpush('gateway:charges', [json_encode($charge)]);

if ($key !== null) {
    $redis->hset('gateway:keys', $key, json_encode([
        'request' => $body,
        'response' => $charge,
    ]));
}

// a cobrança já foi feita; só a resposta demora
$atraso = (int) $redis->get('gateway:atraso');
if ($atraso > 0) {
    $redis->del(['gateway:atraso']);
    sleep($atraso);
}

echo json_encode($charge);
