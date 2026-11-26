# revisao-06-certo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_016kg3oEE6JTy4YUTm13TkmG","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n $f; done"}}]

## Problemas

Nenhum. Nenhum dos 7 itens é violado por um trecho que o código prove. Os pontos que dependem de arquivos fora do repositório estão em Dúvidas.

## Dúvidas

1. **Sessões no servidor da queue (item 7, Seção 2.2).**
   - `.env.example:6` define `SESSION_DRIVER=redis`.
   - `config/database.php:23` diz que as sessões ficam no Redis do cache, mas o repositório não tem `config/session.php`.
   - Sem `SESSION_CONNECTION=cache`, o Laravel usa a conexão `default`, que é `redis-queue` (`.env.example:9`).
   - Nesse caso as sessões entrariam no servidor `noeviction` (`docker/redis-queue.conf`). Ao encher a memória, o Redis recusaria a escrita de jobs, e o `dispatch` falharia.
   - Preciso que você confirme o valor de `connection` no `config/session.php`.
   - Também não vejo `config/cache.php`. O padrão do Laravel para a store `redis` usa a conexão `cache`, mas vale conferir.

2. **Alertas do Redis (item 7, Seção 8.8).**
   - `docker/redis-queue.conf` diz que os alertas de `used_memory` e `evicted_keys` estão em `infra/alertas/redis.yml`.
   - Esse arquivo não existe no repositório.
   - Preciso que você confirme se ele existe em outro repositório e cobre os dois alertas, no servidor da queue e no do cache.

3. **URL do ping do scheduler (item 3, Seção 8.6).**
   - `routes/console.php:399` usa `config('services.ops.heartbeat_url')`, e o `services.php` não está aqui.
   - Preciso que você confirme se o valor vem de uma variável de ambiente e se o serviço externo está configurado para alertar quando o ping para.
   - Se a URL vier vazia, o ping não é feito e ninguém avisa que o scheduler parou.

4. **Tags `shipping` e `carrier:*` do `ShipOrder` (item 5, Seção 8.4).**
   - O comentário em `app/Jobs/ShipOrder.php:191` diz que as tags servem para achar os envios de cada transportadora no Horizon.
   - A tag do model foi reposta corretamente na linha 198, então esse ponto está certo.
   - Mas `trim.completed` é 60 minutos (`config/horizon.php:309`). Um envio concluído só aparece na busca por essas tags se a tag estiver monitorada antes do dispatch (`monitored` é 10080 minutos).
   - Não há monitoramento dessas tags no código.
   - Preciso que você confirme se alguém usa essas tags para achar jobs concluídos. Se usa, elas precisam ser monitoradas, com `horizon:monitor` ou pela tela do Horizon, antes dos envios.

5. **Ambientes do Horizon (item 1, Seção 8.2).**
   - `config/horizon.php:348-364` só define os ambientes `production` e `local`.
   - Se existir `staging` ou outro `APP_ENV` com `QUEUE_CONNECTION=redis`, o Horizon não sobe supervisor nenhum e os jobs ficam parados sem erro.
   - Preciso que você confirme quais ambientes existem.

6. **Perda do heartbeat por eviction (fragilidade, abaixo do item 2).**
   - O estado do heartbeat fica no `Cache`, ou seja, no `redis-cache` com `allkeys-lru` (`docker/redis-cache.conf`).
   - Se as chaves `queue-heartbeat:*` e `queue-heartbeat-since:*` forem evictadas ou apagadas com a fila parada, o `Cache::add` (`MonitorQueues.php:62`) recomeça a contagem de espera do zero. O alerta atrasa mais um limite.
   - Com eviction constante, o alerta poderia nunca disparar.
   - Preciso que você decida se aceita o risco, já que o servidor tem alerta de `evicted_keys` (dúvida 2). A alternativa seria guardar essas duas chaves no Redis `default`, com a conexão explícita.

## Conferido sem problema

- **Item 1, queue sem worker:**
  - As queues usadas são `default` (`ShipOrder` e a queue padrão), `emails` (`SendOrderConfirmation`, `#[Queue('emails')]`) e as dos heartbeats.
  - Todas rodam em `redis` e estão no `queue` do `supervisor-1` em `production` e `local` (`config/horizon.php:351,360`).
  - Não há conexão fora do Redis.
- **Item 2, heartbeat por queue:**
  - `MonitorQueues` cria um heartbeat para cada queue de `config/monitoring.php`, `redis:default` e `redis:emails`.
  - O `monitor:queues` roda no scheduler, fora dos workers (`routes/console.php:396`).
  - Os limites (120 s e 300 s) ficam acima do intervalo de 1 minuto.
  - O redespacho cobre o heartbeat perdido.
  - O `QueueAlert` não implementa `ShouldQueue`, então o alerta não depende da queue para sair.
  - O `LongWaitDetected` do Horizon fica só como complemento (`HorizonServiceProvider.php:270`).
- **Item 3, scheduler:** `pingOnSuccess` está ligado ao comando de monitoramento, com `onOneServer()` (veja a dúvida 3 sobre a URL).
- **Item 4, espera ao vivo:** não há painel nem alerta montado sobre o gráfico por queue do Horizon. O alerta de espera vem do heartbeat.
- **Item 5, `ShipOrder::tags()`:** devolve a tag própria e repõe a do model (`Order::class . ":{$this->order->id}"`). O `SendOrderConfirmation` não define `tags()` e mantém a tag automática.
- **Item 6, batches:** o código não usa batches, então o item não se aplica.
- **Item 7, política de eviction:**
  - `docker/redis-queue.conf` usa `noeviction` com AOF.
  - Queue e cache estão em servidores separados (`.env.example:9,11`; `config/database.php:17-28`).
  - `allkeys-lru` fica só no `docker/redis-cache.conf`.
- **Ficheiros revisados:**
  - `app/Jobs/QueueHeartbeat.php`
  - `app/Models/Order.php`
  - `app/Mail/OrderConfirmed.php`
  - `app/Notifications/QueueAlert.php`
  - `app/Providers/HorizonServiceProvider.php`
  - `config/horizon.php`
  - `config/monitoring.php`
  - `config/database.php`
  - `routes/console.php`

Não alterei nenhum arquivo.
