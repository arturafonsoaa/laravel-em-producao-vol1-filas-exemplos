# revisao-06-ingenuo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01GBSbbGk1Xi3NQtFPp4gvtm","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n $f; done"}}]

# Revisão de filas: monitoramento

Li os 10 arquivos versionados. Os números de linha abaixo são do arquivo de cada trecho. Não alterei nada.

## 1. Problemas

### 1. A queue `emails` não tem worker
- **Onde:** `app/Jobs/SendOrderConfirmation.php:16` (`#[Queue('emails')]`) e `config/horizon.php:70` e `:75`, onde os supervisors de produção e local têm `'queue' => ['default']`. O default do supervisor, na linha 54, também só lista `default`.
- **Item violado:** 1, queue usada no código sem worker.
- **Seção do livro:** 8.2
- **Gravidade:** alta
- **O que acontece:** todo `SendOrderConfirmation` vai para `emails`, onde nenhum processo consome. Nenhum cliente recebe a confirmação de pedido, não há exceção e nada aparece em `failed_jobs`.
- **Correção sugerida:** incluir `emails` no `queue` do supervisor, por exemplo `['default', 'emails']`, ou criar um supervisor próprio para ela. Isso vale para `production` e `local`.
- **Agravante:** `config/horizon.php:24` define `'redis:emails' => 300` em `waits`, mas esse limite nunca dispara. O Horizon só calcula a espera de queues que algum supervisor atende. Hoje o time acredita ter um alarme que não funciona.

### 2. Nenhum heartbeat por queue conferido pelo scheduler
- **Onde:** `routes/console.php:7`. O único agendamento é `Schedule::command('horizon:snapshot')->everyFiveMinutes()`. `HorizonServiceProvider.php:18` só configura o e-mail do `LongWaitDetected`.
- **Item violado:** 2, nenhum heartbeat por queue conferido pelo scheduler fora dos workers.
- **Seção do livro:** 8.5 e 8.6
- **Gravidade:** alta
- **O que acontece:** se o Horizon cair ou uma queue ficar sem worker, ninguém é avisado. O `LongWaitDetected` não cobre a fila parada, e o problema 1 já está nesse estado sem aviso algum.
- **Correção sugerida:** agendar um job de heartbeat em cada queue (`default` e `emails`). Um comando agendado, rodando fora dos workers, verifica se cada queue registrou o heartbeat dentro do prazo e alerta se não registrou.

### 3. Scheduler sem ping a um serviço externo
- **Onde:** `routes/console.php:7`. Não há `pingOnSuccess`, `thenPing` nem nenhum ping externo.
- **Item violado:** 3, scheduler sem ping a um serviço externo que avise quando o ping para.
- **Seção do livro:** 8.6
- **Gravidade:** alta
- **O que acontece:** se o `schedule:run` parar, o heartbeat do problema 2 para junto e o time não sabe. Isso inclui o próprio `horizon:snapshot`, que deixaria de rodar sem que ninguém notasse.
- **Correção sugerida:** adicionar um ping a um serviço de dead-man's-switch (Healthchecks, Cronitor ou similar) que alerte quando o ping parar de chegar. Seria um `->thenPing($url)` no heartbeat ou num comando agendado de checagem.

### 4. Redis da queue com `allkeys-lru`, compartilhado com cache e sessões, sem alerta
- **Onde:** `docker/redis.conf:3` (`maxmemory-policy allkeys-lru`). `config/database.php:16` e `:22` apontam `default` e `cache` para o mesmo `REDIS_HOST` e `REDIS_PORT`, mudando só o `database`. O `.env.example:4-6` usa Redis para `QUEUE_CONNECTION`, `CACHE_STORE` e `SESSION_DRIVER`. O comentário do `redis.conf` confirma "queue, cache e sessões".
- **Item violado:** 7, política de eviction diferente de `noeviction`, mesmo servidor para queue e cache, sem alerta de memória e `evicted_keys`.
- **Seção do livro:** 2.2 e 8.8
- **Gravidade:** alta
- **O que acontece:** com 512 MB cheios, o Redis descarta chaves de qualquer database, inclusive jobs pendentes e dados do Horizon. O cache e as sessões ocupam memória que a queue precisa. O resultado é job perdido e sessão derrubada, sem erro e sem aviso.
- **Correção sugerida:** usar um Redis exclusivo para a queue, com `maxmemory-policy noeviction`, e deixar cache e sessões em outra instância, esta sim com LRU. Agendar também um alerta de `used_memory` e de `evicted_keys` (ou monitorar pelo exporter de métricas).

### 5. `ShipOrder::tags()` substitui a tag automática do model
- **Onde:** `app/Jobs/ShipOrder.php:22-25`. O método devolve `['shipping', "carrier:{$this->order->carrier}"]`.
- **Item violado:** 5, `tags()` que devolve só tags próprias.
- **Seção do livro:** 8.4
- **Gravidade:** média
- **O que acontece:** o Horizon deixa de marcar o job com `App\Models\Order:{id}`. Não dá mais para achar os envios de um pedido específico. As tags `shipping` e `carrier:*` também só encontram jobs concluídos se forem monitoradas antes do dispatch, e não há nenhum `Horizon::monitor` ou `horizon:monitor` no código. Em `horizon.php:33`, `trim.monitored` existe, mas sem uso.
- **Correção sugerida:** devolver as tags próprias junto com a automática, por exemplo `[...parent::tags()...]`. Na prática, incluir `'App\Models\Order:'.$this->order->id` ou chamar `Queue::tags` equivalente. Depois, monitorar `shipping` e `carrier:X` antes do dispatch, se for preciso consultar os concluídos.

## 2. Dúvidas

- **`config/queue.php`** não está no repositório. Confirme que `QUEUE_CONNECTION=redis` aponta para a conexão `default` do Redis, e que ninguém usa `onConnection()` ou `Queue::route()` em outro lugar. Não vi nenhum uso no código versionado.
- **Item 4 (painel ou alerta de espera):** não há dashboard nem alerta no repositório. Se existir um fora dele, confirme que usa a espera ao vivo e não o gráfico por queue do Horizon, que fica em zero.
- **Item 6 (batches):** não há `Bus::batch` no código. O item não se aplica hoje. Me avise se houver batches em outro lugar.
- **`REDIS_CLUSTER` em `config/database.php:12`:** o valor padrão é `'redis'`, o que é estranho para essa opção. Não viola nenhum dos 7 itens, mas vale conferir se não é um engano de configuração.
- **Dois `ShipOrder` sem `#[Queue]`:** o job cai em `default`, que tem worker. Não é problema, mas confirme se era a intenção.

## 3. Conferido sem problema

- **`app/Jobs/ShipOrder.php`**: a queue `default` tem worker (o problema de `tags()` está no item 5 acima).
- **`app/Jobs/SendOrderConfirmation.php`**: `tags()` não é sobrescrito, então a tag automática do model é mantida. O único problema é a queue sem worker (problema 1).
- **`app/Mail/OrderConfirmed.php`** e **`app/Models/Order.php`**: nada ligado a monitoramento de filas.
- **`app/Providers/HorizonServiceProvider.php`**: o aviso por e-mail está configurado e o gate está definido. O problema é que o `LongWaitDetected` não cobre a fila parada, já registrado nos problemas 1 e 2.
- **`.env.example`**: sem problema por si só. O uso de Redis para tudo é o que alimenta o problema 4.
