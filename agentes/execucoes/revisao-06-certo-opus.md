# revisao-06-certo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01PRsqt5KBY7dHh2x7hKDgvn","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all files with line numbers"}},{"tool_name":"Bash","tool_use_id":"toolu_018aSaxN1WDxWjHMSiCkpHEg","tool_input":{"command":"git ls-files | xargs -I{} sh -c 'echo \"=== {}\"; cat -n \"{}\"'","description":"Print all files with line numbers"}}]

Revisei os 15 arquivos do repositório e não alterei nenhum. O monitoramento está bem montado. Achei um problema de gravidade baixa e cinco pontos que dependem de arquivos ou serviços que não estão no repositório.

## 1. Problemas

### 1.1 Queue e cache caem no mesmo Redis se faltar uma variável de ambiente
- **Onde:** `config/database.php:18-19` e `config/database.php:25-26`
- **Item violado:** 7. O mesmo servidor para a queue e o cache.
- **Seção do livro:** 2.2 e 8.8
- **Gravidade:** baixa (fragilidade)
- **O que acontece:** as conexões `default` (queue) e `cache` têm o mesmo valor padrão, `127.0.0.1:6379`. Num ambiente sem `REDIS_HOST` e `REDIS_CACHE_HOST`, como local, CI ou um servidor novo com `.env` incompleto, as duas usam o mesmo servidor sem nenhum aviso. Esse servidor não tem `noeviction` garantido, e o cache disputa memória com a fila. Em produção o `.env.example:9-11` separa os dois, então o risco fica nos ambientes que não seguem esse arquivo.
- **Correção sugerida:** tirar o valor padrão de `REDIS_CACHE_HOST`, para falhar cedo se ele faltar, ou usar outra porta padrão (`6380`). Outra opção é validar no boot, em produção, que `default` e `cache` não apontam para o mesmo host e porta.

## 2. Dúvidas

1. **Para onde vão as sessões.** O `.env.example:6` usa `SESSION_DRIVER=redis` e não define `SESSION_CONNECTION`. O `config/session.php` não está no repositório. No padrão do Laravel, `session.connection` fica `null` e o `SessionManager` usa a conexão Redis `default`, que é o `redis-queue`. O comentário em `config/database.php:23` diz o contrário: "cache e sessões: outro servidor". Se for o padrão, as sessões enchem os 512 MB com `noeviction` do Redis da queue (`docker/redis-queue.conf:2-3`). Quando a memória acabar, o Redis recusa as gravações e os dispatches falham com OOM. Isso violaria o item 7 com gravidade alta. Para fechar: confira o `config/session.php`. Se estiver no padrão, a correção é `SESSION_CONNECTION=cache` no `.env` e no `.env.example`.
2. **Locks do cache.** No padrão do `config/cache.php` (fora do repositório), o `lock_connection` é `default`, ou seja, o Redis da queue. Isso inclui o mutex do `onOneServer()`. As chaves têm TTL e são poucas, então o impacto é pequeno. Você quer manter assim ou mover para `cache`?
3. **URL do ping externo.** `routes/console.php:12` usa `config('services.ops.heartbeat_url')`, mas o `config/services.php` não está no repositório e a variável não aparece no `.env.example`. Se o valor vier `null`, ninguém percebe quando o scheduler para, e o item 3 deixa de ser atendido. Preciso confirmar três coisas: que o valor está definido em produção, que o serviço externo espera um ping por minuto e qual tolerância ele usa.
4. **Alertas de `used_memory` e `evicted_keys`.** `docker/redis-queue.conf:6-7` remete ao `infra/alertas/redis.yml` no Prometheus, que não está aqui. Não consigo confirmar que esses alertas existem e cobrem o `redis-queue`.
5. **Tag `carrier:` monitorada.** `ShipOrder::tags()` (`app/Jobs/ShipOrder.php:21-29`) serve para "achar no Horizon os envios de cada transportadora". Jobs concluídos somem em 60 minutos (`config/horizon.php:30`). Só ficam guardados os jobs com tag monitorada, e só os despachados depois que o monitoramento começou. O código não monitora nenhuma tag; isso é feito pelo painel. As tags `carrier:*` precisam estar monitoradas antes do dispatch, inclusive quando entra uma transportadora nova. Quem cuida disso?

## 3. Conferido sem problema

- **Item 1** (`config/horizon.php`, jobs): as queues em uso são `default`, usada por `ShipOrder` e `QueueHeartbeat`, e `emails`, usada por `SendOrderConfirmation` via `#[Queue('emails')]`. As duas estão no `queue` do `supervisor-1` em `production` e `local` (`:71`, `:81`). Só a conexão `redis` é usada, e não há `Queue::route()` nem `#[Connection]`.
- **Item 2** (`MonitorQueues.php`, `QueueHeartbeat.php`, `config/monitoring.php`):
  - O scheduler confere um heartbeat por queue fora dos workers, e as duas queues estão em `monitoring.queues`.
  - A conta da espera parte do primeiro heartbeat que não rodou (`since`).
  - Um heartbeat perdido ou com falha é reenviado depois de três vezes o limite, e o alerta é limitado a um a cada 10 minutos.
  - O `QueueAlert` não implementa `ShouldQueue`, então o alerta sai sem depender da fila.
  - Pôr o heartbeat em `silenced` só tira o job da lista de concluídos e não afeta a detecção.
  - O `LongWaitDetected` (`HorizonServiceProvider.php:18`) é só um complemento; nada depende dele.
  - Considerei também a eviction das chaves do heartbeat no `redis-cache`, que usa `allkeys-lru`. Essas chaves são lidas a cada minuto, então dificilmente saem pelo LRU. Se saírem, o pior caso é o alerta atrasar no máximo um limite.
- **Item 3** (`routes/console.php`): `monitor:queues` roda a cada minuto com `pingOnSuccess`. Se o comando falhar, inclusive porque o dispatch no Redis falhou, o ping não sai e o serviço externo alerta. Falta só confirmar a URL (Dúvida 3).
- **Item 4:** não há painel nem alerta montado sobre o gráfico por queue. O `horizon:snapshot` só alimenta as métricas do painel do Horizon.
- **Item 5** (`ShipOrder.php`): o `tags()` repõe a tag automática do model no formato do Horizon, `App\Models\Order:{id}`. O `SendOrderConfirmation` não define `tags()`, então mantém a tag automática.
- **Item 6:** o código não usa batches (não há `Bus::batch` nem `Batchable`).
- **Item 7** em produção: `docker/redis-queue.conf` usa `noeviction` com AOF, o cache fica em outro servidor (`redis-cache`, `allkeys-lru`) e o `CACHE_STORE=redis` usa a conexão `cache` no padrão do framework. Faltam as sessões (Dúvida 1) e o caso da variável ausente (Problema 1.1).
- `OrderConfirmed.php`, `Order.php` e `QueueAlert.php` não têm nada a ver com os itens e estão certos.
