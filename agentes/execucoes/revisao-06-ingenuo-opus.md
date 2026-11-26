# revisao-06-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01Q9SVv3DsDGCYGqgC3r8u39","tool_input":{"command":"for f in $(git ls-files | grep -v '^vendor/'); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all project files with line numbers"}},{"tool_name":"Bash","tool_use_id":"toolu_01KcyzLxrDELkWrckE9QqYJa","tool_input":{"command":"git ls-files | grep -v '^vendor/' | xargs -I{} sh -c 'echo \"=== {}\"; cat -n \"{}\"'","description":"Print all project files with line numbers"}}]

Revisei os 10 arquivos do repositório. O repositório não tem `config/queue.php`, nem compose, nem nenhum ponto de dispatch, então algumas conclusões partem do que a configuração mostra. Os pontos que dependem de algo fora do repositório estão em "Dúvidas". Não alterei nenhum arquivo.

## 1. Problemas

### P1. A queue `emails` não tem worker
- **Onde:** `app/Jobs/SendOrderConfirmation.php:16` (`#[Queue('emails')]`). Nenhum supervisor a consome: `config/horizon.php:54`, `config/horizon.php:70` e `config/horizon.php:79` têm só `'queue' => ['default']`.
- **Item violado:** 1, queue usada no código sem worker
- **Seção do livro:** 8.2
- **Gravidade:** alta
- **O que acontece:** todo `SendOrderConfirmation` entra em `queues:emails` no Redis e fica parado. Nenhum cliente recebe a confirmação do pedido, e nada aparece em `failed_jobs`. O `'redis:emails' => 300` em `waits` (`config/horizon.php:24`) dá a impressão de que a fila está vigiada, mas não está. O Horizon só calcula a espera das queues que algum supervisor atende, então `LongWaitDetected` nunca dispara para `emails`.
- **Correção sugerida:** incluir `emails` no `queue` de um supervisor em `defaults` e nos dois ambientes. Pode ser `['default', 'emails']` no `supervisor-1` ou um `supervisor-emails` próprio, com `maxProcesses` e `timeout` adequados para SMTP. Também vale um teste que compare as queues declaradas nos jobs com as queues dos supervisors.

### P2. O Redis da queue usa `allkeys-lru` e é o mesmo servidor do cache e das sessões
- **Onde:** `docker/redis.conf:1-3` (`# Redis da aplicação: queue, cache e sessões` / `maxmemory-policy allkeys-lru`). Em `config/database.php:16-26`, `default` e `cache` apontam para o mesmo `REDIS_HOST`/`REDIS_PORT` e mudam só o `database`. Em `.env.example:4-6`, `QUEUE_CONNECTION`, `CACHE_STORE` e `SESSION_DRIVER` estão todos em `redis`.
- **Item violado:** 7, Redis da queue sem `noeviction` e servidor compartilhado com o cache, sem alerta de memória nem de `evicted_keys`
- **Seção do livro:** 2.2 e 8.8
- **Gravidade:** alta
- **O que acontece:** quando o cache ou as sessões enchem os 512 MB, o Redis passa a remover chaves menos usadas em qualquer database, porque `maxmemory` vale para o servidor inteiro. Isso inclui listas de jobs pendentes, `reserved` e `delayed`, e os registros do Horizon. Os jobs somem sem erro e sem entrada em `failed_jobs`. Separar em DB 0 e DB 1 não isola nada. O repositório também não tem nenhum alerta sobre `used_memory` ou `evicted_keys`.
- **Correção sugerida:** criar uma instância Redis própria para a queue e o Horizon, com `maxmemory-policy noeviction` e persistência (AOF). Cache e sessões ficam noutra instância, com `allkeys-lru`. Depois, monitorar de fora `used_memory` / `maxmemory` (por exemplo, alerta acima de 80%) e qualquer aumento de `evicted_keys` na instância da queue.

### P3. Não há heartbeat por queue; o único aviso é o `LongWaitDetected`
- **Onde:** `app/Providers/HorizonServiceProvider.php:17-18` (`// aviso de espera longa (LongWaitDetected) para o time`). O scheduler, em `routes/console.php:7`, roda só o `horizon:snapshot`.
- **Item violado:** 2, nenhum heartbeat por queue conferido pelo scheduler fora dos workers
- **Seção do livro:** 8.5 e 8.6
- **Gravidade:** alta
- **O que acontece:** se o Horizon para ou os workers morrem, o `LongWaitDetected` para junto, porque é calculado dentro do loop do master supervisor. Ele também não cobre queue sem supervisor (caso do P1). O time continua sem receber aviso enquanto pedidos e e-mails se acumulam.
- **Correção sugerida:** a cada minuto, o scheduler despacha um `QueueHeartbeat` para cada queue (`default`, `emails`). Esse job grava `last_seen_at` por queue numa tabela do banco, não no cache que pode ser removido (ver P2). Um segundo comando agendado, rodando fora dos workers, compara `now() - last_seen_at` com um limite por queue (por exemplo, 5 min) e alerta se passar. A lista de queues deve vir da mesma fonte que os supervisors, para que uma queue nova não fique sem heartbeat.

### P4. O scheduler não manda ping para um serviço externo
- **Onde:** `routes/console.php:7`. Não há `pingOnSuccess`, `thenPing` nem nada parecido.
- **Item violado:** 3, scheduler sem ping a um serviço externo que avise quando o ping para
- **Seção do livro:** 8.6
- **Gravidade:** alta
- **O que acontece:** se o cron do `schedule:run` some (container reiniciado sem cron, deploy que esqueceu o crontab), o `horizon:snapshot` e qualquer heartbeat do P3 param sem ninguém saber. Ainda não existe heartbeat, então hoje nem esse sinal existe.
- **Correção sugerida:** encadear um ping a um serviço de dead man's switch (Healthchecks, Cronitor, Better Uptime ou similar) no comando que confere os heartbeats. Por exemplo: `Schedule::command('queue:check-heartbeats')->everyMinute()->pingOnSuccess(config('services.ops.scheduler_ping'))`. O serviço deve alertar quando o ping atrasar mais que alguns minutos.

### P5. O `tags()` do `ShipOrder` substitui a tag automática do model, e a tag de transportadora não é monitorada
- **Onde:** `app/Jobs/ShipOrder.php:21-25`
  ```php
  // para achar no Horizon os envios de cada transportadora
  public function tags(): array
  {
      return ['shipping', "carrier:{$this->order->carrier}"];
  }
  ```
- **Item violado:** 5, `tags()` que devolve só tags próprias e tag que precisa achar jobs concluídos sem monitoramento antes do dispatch
- **Seção do livro:** 8.4
- **Gravidade:** baixa
- **O que acontece:** a tag automática `App\Models\Order:{id}` some, e deixa de ser possível achar no Horizon o envio de um pedido pelo número dele. A busca por `carrier:X`, que é o objetivo do comentário, só mostra jobs pendentes ou falhos. Os concluídos saem em 60 min (`trim.completed`, `config/horizon.php:30`), e só ficariam guardados se a tag estivesse monitorada antes do dispatch. Nada no repositório faz `horizon:monitor` ou chama `Tag::monitor`.
- **Correção sugerida:** devolver também a tag do model: `['shipping', "carrier:{$this->order->carrier}", Order::class.':'.$this->order->getKey()]`. Se a ideia é ver os envios concluídos por transportadora, monitorar as tags `carrier:*` antes dos dispatches (`php artisan horizon:monitor carrier:XYZ` no deploy).

## 2. Dúvidas

1. **Worker do `emails` fora do Horizon.** Algum `queue:work --queue=emails` roda num supervisord ou compose que não está no repositório? Se roda, o P1 cai para "fila fora do Horizon, sem métricas nem `LongWaitDetected`". Se não roda, os e-mails estão parados hoje.
2. **Supervisor para `emails`.** Prefere um supervisor próprio, para isolar a latência do SMTP, ou acrescentar `emails` ao `supervisor-1`? Nesse caso, em qual ordem de prioridade?
3. **Conexão da queue.** Não há `config/queue.php`. Estou assumindo que a conexão `redis` da queue usa a conexão Redis `default`, como faz o Horizon (`'use' => 'default'`, `config/horizon.php:13`). Se aponta para outro servidor, o P2 muda.
4. **Monitoramento externo existente.** Já há alertas de memória do Redis ou algum painel (Grafana, Datadog etc.) fora do repositório? Se existir painel de espera montado sobre o gráfico por queue do Horizon, ele cai no item 4. No código não encontrei nada nesse sentido.
5. **Dispatch do `ShipOrder`.** Não há ponto de dispatch no repositório. Se alguém chama `->onQueue(...)` com outra queue, o item 1 precisa ser conferido de novo. Hoje ele cai em `default`, que tem worker.
6. **`services.ops.mail`.** O `config/services.php` não está no repositório. Se a chave estiver vazia, o `LongWaitDetected` não chega a ninguém.

## 3. Conferido sem problema

- **`app/Jobs/ShipOrder.php`, quanto à queue:** sem `#[Queue]`, usa `default`, e `default` é atendida pelo `supervisor-1` em todos os ambientes. Só o `tags()` tem problema (P5).
- **Batches (item 6):** não há `Bus::batch`, `Batchable` nem tabela de batches no repositório. O item não se aplica.
- **Item 4 (painel sobre o gráfico do Horizon):** nada no código monta painel ou alerta sobre as métricas por queue. O `horizon:snapshot` a cada 5 min (`routes/console.php:7`) está correto para alimentar os gráficos.
- **`app/Models/Order.php`, `app/Mail/OrderConfirmed.php`:** não têm nada relacionado aos itens revisados.
- **`app/Providers/HorizonServiceProvider.php`:** o gate e o roteamento de notificações estão certos como código. A limitação de depender só do `LongWaitDetected` está no P3.

Ordem sugerida de correção: P1 primeiro, porque é a fila parada agora. Depois P2, que pode estar perdendo jobs sem aviso. P3 e P4 entram juntos, porque o heartbeat sem o ping externo continua cego se o scheduler parar.
