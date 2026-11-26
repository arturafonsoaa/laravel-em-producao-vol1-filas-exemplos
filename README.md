# Laravel em Produção: Filas — exemplos

Código do livro *Laravel em Produção: Filas — O que a documentação não te
conta* (vol. 1 da série "Laravel em Produção").

O livro mostra trechos. Aqui estão os exemplos completos, com as mesmas
classes, e as reproduções dos incidentes: scripts que fazem a falha
acontecer de verdade, para você ver no seu terminal o que o texto descreve.

## Requisitos

Só Docker, com o plugin `docker compose` na versão 2.19 ou mais
recente: os scripts usam a opção `--progress quiet`, que entrou nessa
versão. Eles foram rodados com o Compose 5.7. Cada capítulo sobe os próprios
containers (PHP 8.5 com `pcntl`, Redis) e, na primeira execução, cria uma
app Laravel 13 em `capNN/app/`, fora do git. Nada é instalado na sua
máquina.

Versão de referência: Laravel 13.43. Alguns recursos usados no livro
(`#[RetryFor]`, por exemplo) não existem em versões anteriores do 13.x.

## Capítulos

| Pasta | Capítulo | Como rodar |
|---|---|---|
| `cap02/` | Escolhendo o driver | `./reproduzir.sh allkeys`, `./reproduzir.sh noeviction`, `./reproduzir.sh volatile`, `./reproduzir.sh separado`, `./reproduzir.sh reinicio`, `./testar.sh` |
| `cap03/` | Jobs idempotentes | `./reproduzir.sh ingenuo`, `./reproduzir.sh certo`, `./testar.sh` |
| `cap04/` | Retries, backoff e timeout | `./reproduzir.sh errado`, `./reproduzir.sh certo`, `./testar.sh` |
| `cap05/` | Falhas: failed_jobs, alertas e reprocessamento | `./reproduzir.sh`, `./testar.sh` |
| `cap06/` | Concorrência: WithoutOverlapping, locks e unique jobs | `./reproduzir.sh ingenuo`, `./reproduzir.sh certo`, `./reproduzir.sh preso`, `./testar.sh` |
| `cap07/` | Batches e chains | `./reproduzir.sh ingenuo`, `./reproduzir.sh certo`, `./testar.sh` |
| `cap08/` | Horizon e monitoramento | `./reproduzir.sh`, `./testar.sh` |
| `cap09/` | Deploy sem perder jobs | `./reproduzir.sh padrao`, `./reproduzir.sh certo`, `./reproduzir.sh container`, `./reproduzir.sh horizon`, `./testar.sh` |

### cap02

- `./reproduzir.sh allkeys|noeviction|volatile`: a queue e o cache no
  mesmo Redis, como no config padrão do Laravel (bancos 0 e 1 do mesmo
  servidor), com `maxmemory 4mb`. Com 500 jobs na fila e nenhum worker,
  a aplicação grava 20 mil entradas no cache. Com `allkeys-lru`, a fila
  some inteira, sem nada em `failed_jobs`; com `noeviction`, o
  `Cache::put()` e o dispatch falham com `OOM command not allowed`; com
  `volatile-lru`, a fila fica.
- `./reproduzir.sh separado`: o cache num segundo Redis
  (`REDIS_CACHE_HOST`, em `config/database.php`), com `allkeys-lru`, e
  a queue em `noeviction`. O Redis do cache apaga chaves e a fila fica.
- `./reproduzir.sh reinicio`: o Redis grava um snapshot (`SAVE`), o
  worker processa três jobs, e o Redis morre com `SIGKILL`. Ele volta
  do snapshot com os três jobs na fila, e o worker os processa de novo.
- `./testar.sh`: em `tests/RedisEvictionTest.php`, as três políticas,
  o lock do unique apagado pelo `volatile-lru`, o `volatile-lru` sem
  chave com prazo agindo como `noeviction` e a versão com o cache
  separado; em `tests/DatabaseQueueTest.php`, contra um Postgres, o job
  despachado numa transação some no rollback, outra conexão não o vê
  antes do commit, com `DB_QUEUE_CONNECTION` em outra conexão ele fica,
  e o worker reserva com `SKIP LOCKED`; em `tests/SqsFifoTest.php`,
  contra o ElasticMQ (emulador do SQS, não a AWS), o `delay()`
  descartado na FIFO, o grupo padrão que serializa a fila, o
  `release()` que segura o grupo, grupos diferentes em paralelo, a
  deduplicação mesmo depois do delete e a reentrega depois do
  visibility timeout; em `tests/QueueRoutingTest.php`, o
  `Queue::route()`. Precisa da app criada por uma execução do
  `reproduzir.sh`. Leva menos de um minuto.

### cap03

- `./reproduzir.sh ingenuo`: o job `ChargeOrder` cobra um pedido num
  gateway de pagamento de mentira (`gateway/index.php`, um servidor
  HTTP à parte que guarda as cobranças no Redis). Em dois cenários, com
  os timeouts na ordem certa do capítulo 4, o mesmo pedido é cobrado
  duas vezes: a resposta do gateway se perde e o retry cobra de novo;
  o worker morre com `SIGKILL` depois de cobrar e outro worker pega o
  job quando o `retry_after` vence. Leva cerca de dois minutos.
- `./reproduzir.sh certo`: os mesmos cenários com a versão idempotente
  (`Jobs/ChargeOrder.php`): chave de idempotência gravada no banco
  antes da cobrança e enviada no header `Idempotency-Key`. Uma
  cobrança por pedido.
- `./testar.sh`: testes contra Redis, gateway e `queue:work` de
  verdade. Dois dispatches do mesmo pedido cobram uma vez; a resposta
  perdida não duplica a cobrança; o retry reenvia a mesma chave; o
  `409` devolve o job à fila com o backoff, e a tentativa seguinte
  repete a chave; depois de um `500` guardado, o job vai para
  `failed_jobs`, e o `queue:retry` feito depois da reconciliação relê
  o pedido e cobra com a chave nova; o valor da primeira tentativa
  vale nas seguintes; com a ordem invertida, o pedido fica pago sem
  cobrança; o `firstOrCreate()` só devolve a linha do outro processo
  com o índice único, e sem ele cria duas; no timeout, o worker se
  encerra sem devolver o job, que volta quando o `retry_after` vence;
  o `uuid` do job é o mesmo no retry e no `queue:retry` e muda a cada
  dispatch; o model é relido quando o job roda, e o valor escalar fica
  como no dispatch, também num `queue:retry` dias depois; o job
  despachado numa transação desfeita roda e falha com
  `ModelNotFoundException`, e com `afterCommit()` é descartado. Precisa
  da app criada por uma execução do `reproduzir.sh`. Leva cerca de dois
  minutos.

### cap04

- `./reproduzir.sh errado`: dois workers e `retry_after` menor que a
  duração do job. O mesmo job roda três vezes e termina em `failed_jobs`
  com `MaxAttemptsExceededException`. Leva cerca de 70 segundos.
- `./reproduzir.sh certo`: o mesmo cenário com `retry_after` maior que o
  timeout. O job roda uma vez.
- `./testar.sh`: testes do `SyncCustomerToCrm` (429, inclusive com
  `Retry-After` em data, 4xx, cliente apagado, 5xx e jitter do backoff)
  e dos atributos
  `#[Connection]`, `#[Queue]` e `#[Delay]`. Em `tests/RetriesTest.php`,
  contra Redis e `queue:work` de verdade: com prazo, o `#[Tries]` não
  vale e o `#[MaxExceptions]` ignora os releases; tries, prazo e backoff
  ficam no payload desde o dispatch e sobrevivem a um deploy; o
  `release()` e os middlewares ignoram o backoff do job, e o
  `releaseUsingBackoff()` segue a lista gravada no payload; o
  `ThrottlesExceptions` conta o backoff em minutos e esconde as exceções
  do `#[MaxExceptions]`; `FailOnException`, `dontRetry()` e `fail()`
  levam o job a `failed_jobs` na primeira tentativa, com a exceção real;
  no timeout, o worker se mata e o job espera o `retry_after` para
  voltar, e com `#[FailOnTimeout]` não volta. Precisa da app criada por
  uma execução do `reproduzir.sh`.

Os arquivos em `Jobs/`, `Models/` e `tests/` são copiados para a app a
cada execução: edite-os aqui, não dentro de `app/`.

### cap05

- `./reproduzir.sh`: o job `IssueInvoice` falha, o deploy corrige o bug
  acrescentando um parâmetro ao construtor, e o `queue:retry` do job que
  falhou antes do deploy quebra com "must not be accessed before
  initialization". Depois, a versão certa (`Jobs/IssueInvoice.php`)
  reprocessa o mesmo job sem erro. As versões anteriores do job estão em
  `versoes/`. Leva cerca de um minuto.
- `./testar.sh`: testes contra Redis e `queue:work` de verdade, alguns
  com o worker num processo filho. O alerta de falha
  (`Providers/AppServiceProvider.php`) agrupa por classe, manda um só
  alerta quando quatro workers falham juntos e não perde o registro
  quando o envio falha, e o envio que falha não cala o alerta da falha
  seguinte; um listener sem `rescue()` que lança exceção
  apaga o job; um `failed()` que lança exceção não impede o registro;
  model apagado faz o job falhar sem chamar o `failed()`;
  `#[DeleteWhenMissingModels]` descarta sem `failed()`, evento, registro
  ou alerta; o worker morto por `SIGKILL` ou falta de memória não
  dispara evento, e o job volta depois do `retry_after` ou falha com
  `MaxAttemptsExceededException`; o `queue:retry` zera as tentativas,
  mantém o resto do payload e recalcula o prazo de `#[RetryFor]` e
  `retryUntil()`; a falha depois do retry troca a exceção e mantém o
  `uuid`; classe renomeada gasta as tentativas sem chamar o `failed()`.
  A consulta de `failed_jobs` do capítulo roda num MySQL e num
  PostgreSQL que o script sobe (perfil `sql` do `compose.yaml`). Precisa
  da app criada por uma execução do `reproduzir.sh`. Aceita argumentos
  do `artisan test`, como `--filter`.

### cap06

- `./reproduzir.sh ingenuo`: o `IssueInvoice` do capítulo 5, numa API
  de notas de mentira (`Services/InvoiceApi.php`, que guarda as notas
  no Redis e leva 3 segundos para emitir). A API recusa a nota e o job
  vai para `failed_jobs`. Depois, com dois workers, um `queue:retry
  all` e um dispatch novo do mesmo pedido rodam ao mesmo tempo: os dois
  passam pela guarda de estado, e o pedido recebe duas notas.
- `./reproduzir.sh certo`: o mesmo cenário com a versão do capítulo
  (`Jobs/IssueInvoice.php`): `WithoutOverlapping` com a chave do
  pedido e `refresh()` no `handle()`. O segundo job volta para a fila
  (`RELEASED`), roda 10 segundos depois e sai pela guarda. Uma nota.
- `./reproduzir.sh preso`: o worker morre com `SIGKILL` no meio da
  emissão, e o lock do `WithoutOverlapping` continua no Redis: com TTL
  -1 (sem prazo) na versão sem `expireAfter`, com prazo na do capítulo.
- `./testar.sh`: testes contra Redis e `queue:work` de verdade. O
  pedido é lido antes do lock (o worker busca o model antes dos
  middlewares), e o `refresh()` evita a segunda nota; o job que
  encontra o lock volta para a fila sem chamar a API; o lock é por
  pedido, e sem chave vale para a classe toda; com `#[RetryFor]`, as
  voltas pelo lock contam como tentativa, não esgotam o
  `#[MaxExceptions]` e o job só falha no fim do prazo; exceção no job
  libera o lock, e o timeout do job (worker num processo filho) o deixa
  preso, sem prazo ou com o do `expireAfter()`; `forceRelease()` solta
  o lock preso e `release()` de outro dono não; `ShouldBeUnique`
  descarta o segundo dispatch; `queue:clear` deixa o lock unique preso;
  `Bus::dispatch()`, `Bus::chain()` e `queue:retry` não checam o
  unique; `ShouldBeUniqueUntilProcessing` libera o lock antes do
  `handle()`; o lock unique sai quando o model do job foi apagado e
  quando o worker morre e o job volta depois do `retry_after`; o lock
  do driver `null` é sempre concedido e o do `array` vale só no
  processo. Precisa da app criada por uma execução do `reproduzir.sh`.

### cap07

- `./reproduzir.sh ingenuo`: o fechamento do mês num batch, um
  `IssueInvoice` por pedido e um `then` que fecha o mês
  (`versoes/CloseMonth.ingenuo.php`). A API recusa a nota do pedido 2:
  o batch é cancelado, o `then` não roda e o fechamento fica em
  `processing`, com `pending_jobs=1` em `job_batches`.
- `./reproduzir.sh certo`: a versão do capítulo (`Actions/CloseMonth.php`
  e `Models/MonthlyClosing.php`): `allowFailures()`, `then` e
  `finally`, e os jobs carregados por `Jobs/LoadClosingInvoices.php`. O
  fechamento fica `incomplete`; depois de corrigir o pedido, um
  `queue:retry-batch` completa o batch, o `then` roda e o relatório
  sai.
- `./testar.sh`: testes contra Redis e `queue:work` de verdade. Na
  chain: o elo que falha para a chain e chama o `catch`; o
  `queue:retry` do elo retoma a chain; um elo com
  `#[DeleteWhenMissingModels]` e o model apagado encerra a chain sem
  `catch` nem `failed_jobs`; `$this->delete()` não para a chain. No
  batch: sem `allowFailures()` a falha cancela e o `then` não roda; com
  ele, o `finally` roda e o batch fica aberto; o `catch` só roda na
  primeira falha; um `queue:retry-batch` que dá certo roda o `then`
  depois do `finally`, mesmo num batch cancelado; exceção no `then` não
  falha o job; a closure vai com o código para a coluna `options`; um
  batch cancelado continua rodando sem `SkipIfBatchCancelled`, e com
  ele o `then` roda no cancelado; o loader soma os jobs antes de
  terminar; um `add()` feito de fora chega depois do `then`, que roda
  de novo; um job sem `Batchable` é recusado no `Bus::batch()`; o
  `then` roda no worker do último job e morre no `#[Timeout]` dele
  (o worker roda num processo filho); `queue:prune-batches` só apaga
  o batch preso com `--unfinished`, e o cancelado sai sem ele; depois
  do prune, `queue:retry-batch` não acha o batch e o `queue:retry`
  roda o job sem callbacks. Precisa da app criada por uma execução do
  `reproduzir.sh`.

### cap08

- `./reproduzir.sh`: o Horizon com um worker, um job de 100 segundos
  que o ocupa e 30 jobs atrás dele. A espera estimada pelo Horizon
  cai de cerca de 30 segundos para zero depois de um
  `horizon:snapshot`, e o `queue:monitor` mostra os 31 jobs. Leva
  cerca de meio minuto.
- `./testar.sh`: em `tests/HorizonTest.php`, o Horizon de verdade num
  processo à parte. O aviso de espera longa (`LongWaitDetected`)
  dispara com o worker travado, e não dispara no mesmo cenário depois
  de um `horizon:snapshot`; o snapshot grava espera zero no gráfico
  da queue, com 30 jobs parados; a espera só é calculada para as queues
  dos supervisors; o Horizon repõe o worker morto por `SIGKILL`, e o
  job só volta depois do `retry_after`, sem registro de falha; um
  `tags()` substitui a tag automática do model; as falhas aparecem
  pela tag, e os jobs concluídos só com a tag monitorada antes do
  dispatch. Em `tests/MonitoringTest.php`, contra Redis e
  `queue:work`: o `queue:monitor` conta jobs e não olha a idade; o
  heartbeat (`Console/Commands/MonitorQueues.php`) não alerta com
  worker, alerta uma vez sem worker, só manda um heartbeat novo a
  cada três limites, redespacha o heartbeat que sumiu num
  `queue:clear` (e o alerta para), informa no alerta a espera desde o
  primeiro heartbeat que não rodou, mesmo depois do redespacho, e pega a queue que nenhum worker
  escuta; o `monitor:batches` alerta sobre o
  batch aberto além do prazo. Leva cerca de cinco minutos: o Horizon
  só confere a espera uma vez por minuto. Precisa da app criada por
  uma execução do `reproduzir.sh`.

### cap09

- `./reproduzir.sh padrao`: o job `SendNewsletter` (a versão de
  `versoes/SendNewsletter.ingenuo.php`) envia uma newsletter a 20
  assinantes, um por segundo, num worker sob o Supervisor sem
  `stopwaitsecs` (`supervisor/padrao.conf`). Com 5 enviados, o
  `supervisorctl restart` do deploy espera os 10 s do padrão e mata o
  worker com `SIGKILL`; o job volta depois do `retry_after` e reenvia.
  Mais envios que assinantes, e `failed_jobs` vazia. Leva cerca de um
  minuto.
- `./reproduzir.sh certo`: o mesmo deploy com `supervisor/certo.conf`
  (`stopwaitsecs=75`, acima do `--timeout` do worker). O Supervisor
  espera o job, e cada assinante recebe uma vez.
- `./reproduzir.sh container`: dois containers de worker, um com o
  comando atrás de `sh -c` e outro com o `php` como PID 1, e
  `docker compose stop` em cada um. Atrás do shell, o worker não recebe
  o `SIGTERM` e morre no meio do segundo job; direto, termina o job
  atual e sai.
- `./reproduzir.sh horizon`: o `horizon:terminate` rodado num container
  à parte não encontra o Horizon; rodado no container do Horizon, o
  encerra.
- `./testar.sh`: testes contra Redis, `queue:work` e Horizon de verdade.
  O `SIGTERM` espera o job atual; o `SendNewsletter` com
  `Interruptible` se devolve à fila e outro worker continua do ponto
  gravado, sem envio repetido; com `#[RetryFor]`, três interrupções
  seguidas não esgotam as tentativas; o `queue:restart` espera o job atual e
  não chega a um worker com cache `array`; um singleton leva o tenant
  de um job ao seguinte, e o `scoped` não; o `--memory` só para o
  worker entre jobs; o `queue:pending-of`
  (`Console/Commands/PendingJobsOfClass.php`) conta os payloads de uma
  classe na fila, nos atrasados e em `failed_jobs`; o
  `horizon:terminate` espera o job atual; o `queue:restart` troca os
  workers do Horizon e mantém o mestre. Leva cerca de um minuto.
  Precisa da app criada por uma execução do `reproduzir.sh`.
- `supervisor/horizon.conf` e `kubernetes/worker.yaml` são os exemplos
  de configuração do capítulo; os scripts não os usam.

## Agentes de código

A pasta `agentes/` traz o material do Apêndice B: as regras do livro
num `AGENTS.md` pronto para colar no seu projeto, um prompt de revisão
por tema, uma skill que junta os prompts e o registro dos testes
(`agentes/RESULTADOS.md`). O `agentes/README.md` explica como usar
cada arquivo.
