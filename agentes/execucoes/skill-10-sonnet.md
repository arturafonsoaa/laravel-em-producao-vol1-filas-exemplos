# skill-10-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_017N1x26TExKic9Av5zxHh2f","tool_input":{"command":"for f in README.md composer.json config/queue.php config/services.php routes/console.php app/Actions/PlaceOrder.php app/Console/Commands/SendNewsletterCommand.php app/Jobs/*.php app/Mail/NewsletterMail.php app/Models/*.php app/Observers/UserObserver.php app/Providers/AppServiceProvider.php app/Enums/*.php database/migrations/*.php; do echo \"=== $f\"; cat -n $f; done"}}]

# Revisão das filas: loja

Não alterei nenhum arquivo. O repositório tem um único commit (`base`) e nenhum teste.

## 1. Inventário

**Jobs** (todos na conexão `redis`, `retry_after` = 90 s):

| Job | Queue | Dispatch | `#[Timeout]` | Observações |
|---|---|---|---|---|
| `ChargeOrder` | `payments` | `PlaceOrder.php:23`, dentro de transação, com `afterCommit()` no construtor | 45 s | `tries=4`, `WithoutOverlapping("charge-order-{id}")`, `failOnTimeout`, `Idempotency-Key: order-{id}` |
| `SendNewsletter` (coordenador) | `newsletter` | `SendNewsletterCommand.php:16` | 80 s | `tries=1`, cria o batch |
| `SendNewsletterChunk` (batch) | `newsletter` | `$batch->add()` em `SendNewsletter.php:76` | 80 s | `tries=0`, `maxExceptions=3`, `RateLimited('newsletter')`, `retryUntil` de 6 h |
| `SyncCustomerToCrm` | `crm` | `UserObserver.php:14`, e o scheduler em `routes/console.php:19` | 45 s | `ShouldBeUniqueUntilProcessing`, `RateLimited('crm')` + `WithoutOverlapping(userId)`, `tries=0`, `maxExceptions=5` |

- **Listeners, notifications e mailables na queue:** nenhum. `NewsletterMail` é síncrono.
- **Chains:** nenhuma.
- **Batch:** só o da newsletter. Tem `allowFailures()` e `finally`, e não tem `then`.
- **Scheduler:** `crm-sync-pending` (de hora em hora, com `onOneServer` e `withoutOverlapping`).
- **Não existem no repositório:** `config/horizon.php`, Supervisor, systemd, Docker, Kubernetes, script de deploy, `config/cache.php`, `config/database.php` e `config/mail.php`.

**Escada de prazos** (conexão `redis`):
- **`ChargeOrder` e `SyncCustomerToCrm`:** HTTP 20 s < `#[Timeout]` 45 s < `--timeout` do worker (não definido) < `retry_after` 90 s. O `expireAfter` do lock é 120 s, acima do timeout, o que está correto.
- **`SendNewsletter` e `SendNewsletterChunk`:** `#[Timeout]` 80 s < `--timeout` do worker (não definido) < `retry_after` 90 s. O envio por SMTP não tem timeout visível.
- **Prazo de parada** (Supervisor, systemd, etc.): indefinido, porque não há configuração de workers.

**Temas pulados:**
- Nenhum foi pulado por inteiro.
- No Tema 4, os critérios 5 e 8 não se aplicam: não há `Cache::lock` nem `singleton`.
- No Tema 3, o critério 6 não se aplica: há um commit só, sem histórico de renomeação.
- No Tema 7, o critério 8 (mudança de job com payloads na fila) está sem histórico para comparar.

## 2. Problemas

### Alta

**1. Queues sem worker**
- **Onde:** `ChargeOrder.php:35`, `SendNewsletter.php:147`, `SendNewsletterChunk.php:238` e `SyncCustomerToCrm.php:322`. Falta `config/horizon.php`.
- **Critério violado:** Tema 6.1, queue usada no código sem worker.
- **Seção do livro:** 8.2
- **Gravidade:** alta
- **O que acontece:** o código usa as queues `payments`, `newsletter` e `crm`. O `config/horizon.php` não está no repositório, e o padrão do Horizon só escuta `default`. Nesse caso nenhuma cobrança, newsletter ou sync com o CRM roda, e nada acusa erro.
- **Correção sugerida:** publicar `config/horizon.php` com supervisors que listem as três queues. Se o arquivo existe só no servidor, versioná-lo.

**2. Nenhum alerta de job falho**
- **Onde:** `AppServiceProvider.php:18`. Não há `Queue::failing()` nem listener de `JobFailed` em lugar nenhum.
- **Critério violado:** Tema 3.1, nenhum listener de falha que mande alerta.
- **Seção do livro:** 5.2
- **Gravidade:** alta
- **O que acontece:** quando `ChargeOrder` esgota as tentativas, `failed()` grava `PaymentError` e escreve um `Log::error`. Ninguém é avisado, e o pedido fica com cobrança incerta até alguém olhar.
- **Correção sugerida:** registrar `Queue::failing()` com notification síncrona dentro de `rescue()`, agrupada por classe do job, e escrever um teste para ela.

**3. Sem heartbeat de queue e sem ping do scheduler**
- **Onde:** `routes/console.php`. Existe um único agendamento, e ele não faz heartbeat nem ping.
- **Critério violado:** Tema 6.2 e 6.3, e o 6.6 (sem alerta de batch aberto além do prazo).
- **Seção do livro:** 8.5, 8.6 e 8.7
- **Gravidade:** alta
- **O que acontece:** se o worker ou o scheduler parar, nada avisa. O `LongWaitDetected` do Horizon não pega fila parada. Um batch de newsletter que não termina também fica sem alerta.
- **Correção sugerida:** um heartbeat por queue, conferido pelo scheduler. Um ping a um serviço externo que avise quando o ping parar. Um alerta para batch aberto além do prazo.

**4. Um destinatário recusado trava o resto do chunk**
- **Onde:** `SendNewsletterChunk.php:78`.
- **Critério violado:** Tema 2.5, erro permanente que segue para o retry em vez de falhar na hora.
- **Seção do livro:** 4.6
- **Gravidade:** alta
- **O que acontece:** o `Mail::send` dentro do `foreach` não trata exceção. Se um endereço for recusado de forma definitiva, o loop aborta nele. O job tenta mais 3 vezes, aborta no mesmo endereço, e os assinantes seguintes do chunk (até 99) nunca recebem. O batch termina com falha, e reenviar a newsletter repete o problema.
- **Correção sugerida:** capturar a exceção por destinatário. Se for erro permanente, registrar a entrega como falha (por exemplo, `status` em `newsletter_deliveries`) e seguir para o próximo. Só erro transitório sobe para o retry.

### Média

**5. `ChargeOrder` usa `#[Tries]` com `WithoutOverlapping`**
- **Onde:** `ChargeOrder.php:24` e `ChargeOrder.php:48-50`.
- **Critério violado:** Tema 2.3 e Tema 4.4, `#[Tries]` em job que volta à fila sem exceção.
- **Seção do livro:** 4.1, 4.5 e 6.2
- **Gravidade:** média
- **O que acontece:** `releaseAfter(30)` devolve o job ao lock ocupado, e cada volta gasta uma das 4 tentativas. Duas execuções do mesmo pedido em paralelo (por exemplo, um reprocesso) podem esgotar as tentativas sem erro real. O job falha com `MaxAttemptsExceededException`, e `failed()` marca o pedido como `PaymentError`.
- **Correção sugerida:** trocar `$tries` por `retryUntil()` (ou `#[RetryFor]`) mais `maxExceptions`, como já foi feito nos outros dois jobs.

**6. `SendNewsletterChunk` grava a entrega depois de enviar**
- **Onde:** `SendNewsletterChunk.php:78-83`.
- **Critério violado:** Tema 1.2, intenção de agir que não é gravada antes da ação.
- **Seção do livro:** 3.2 e 3.3
- **Gravidade:** média
- **O que acontece:** o worker pode morrer, ou o timeout de 80 s pode estourar, entre o `send` e o `insertOrIgnore`. O retry reenvia o e-mail ao mesmo assinante. O índice único existe, mas a linha só entra depois do envio. O código não registra se o time prefere duplicar ou perder nesse caso.
- **Correção sugerida:** gravar a intenção (linha `pending` com índice único) antes do envio. Registrar a decisão: duplicar é aceitável ou prefere-se perder?

**7. Sem teste que rode os jobs duas vezes**
- **Onde:** não há diretório `tests/`. Afeta `ChargeOrder`, `SendNewsletterChunk` e `SyncCustomerToCrm`.
- **Critério violado:** Tema 1.7, job com efeito externo sem teste que o rode duas vezes com falha no meio.
- **Seção do livro:** 3.6
- **Gravidade:** média
- **O que acontece:** a proteção contra duplicar cobrança, e-mail ou contato no CRM nunca é exercitada. Uma refatoração pode quebrá-la sem aviso.
- **Correção sugerida:** um teste por job que rode o `handle()` duas vezes, com falha injetada no meio, e conte os efeitos.

**8. `SendNewsletter` pode travar a newsletter em `Sending`**
- **Onde:** `SendNewsletter.php:28-30` e `SendNewsletter.php:39-76`.
- **Critério violado:** Tema 7.5, job que pode passar do prazo sem ser dividido e sem `Interruptible`.
- **Seção do livro:** 9.3
- **Gravidade:** média
- **O que acontece:** o coordenador muda o status para `Sending` e depois percorre todos os assinantes com `chunkById` + `add()`, com `tries=1` e timeout de 80 s. Se um deploy ou timeout matar o job no meio, ele não é repetido, e o job não tem `failed()`. A newsletter fica em `Sending` para sempre, porque o `whereIn` só aceita `Draft` e `Failed`. O batch fica com chunks parciais.
- **Correção sugerida:** dividir a montagem em loaders dentro do batch (veja o problema 10) e tratar a falha do coordenador, devolvendo o status a `Failed`.

**9. O `finally` decide o sucesso por `failedJobs`**
- **Onde:** `SendNewsletter.php:59`.
- **Critério violado:** Tema 5.4, decidir se o batch terminou bem por `failedJobs` em vez de `pendingJobs`.
- **Seção do livro:** 7.2
- **Gravidade:** média
- **O que acontece:** com `allowFailures()`, o `finally` roda quando todos os jobs rodaram uma vez. Se um chunk falho for reexecutado com `queue:retry` e passar, a newsletter continua gravada como `Failed`, e o `finally` não roda de novo.
- **Correção sugerida:** olhar `pendingJobs`, e tratar o retry de chunk falho de forma explícita.

### Baixa

**10. O coordenador monta o batch de fora do batch**
- **Onde:** `SendNewsletter.php:54-76`.
- **Critério violado:** Tema 5.7, batch montado sem loaders que chamam `$this->batch()->add()`.
- **Seção do livro:** 7.4
- **Gravidade:** baixa
- **O que acontece:** o batch começa vazio e os chunks são adicionados um a um. Se o primeiro terminar antes de o segundo ser adicionado, o `pending_jobs` chega a 0 e o `finally` pode marcar `Sent` antes da hora. A chance é pequena, porque o rate limit de 20 jobs/min atrasa a execução.
- **Correção sugerida:** o coordenador despacha um loader batchable, que adiciona os chunks de dentro do batch.

**11. `prune-failed` e `prune-batches` fora do scheduler**
- **Onde:** `routes/console.php`.
- **Critério violado:** Tema 3.4 e Tema 5.9.
- **Seção do livro:** 5.3 e 7.5
- **Gravidade:** baixa
- **O que acontece:** `failed_jobs` e `job_batches` só crescem, e batches abandonados nunca são limpos.
- **Correção sugerida:** agendar `queue:prune-failed --hours=<retenção>` e `queue:prune-batches --hours=<n> --unfinished=<n>`.

**12. `SyncCustomerToCrm` lê o `crm_id` sem `refresh()` dentro do lock**
- **Onde:** `SyncCustomerToCrm.php:70` e `SyncCustomerToCrm.php:79`.
- **Critério violado:** Tema 4.2, guarda de estado que lê o model sem `refresh()` dentro do lock.
- **Seção do livro:** 6.2
- **Gravidade:** baixa
- **O que acontece:** o worker carrega o model antes de rodar os middlewares. Se outro job do mesmo usuário gravar o `crm_id` entre o carregamento e o lock, este faz `POST /contacts` em vez de `PUT`, e pode duplicar o contato. A janela é pequena.
- **Correção sugerida:** chamar `$this->user->refresh()` no início do `handle()`.

**13. Chamadas HTTP sem `connectTimeout()`**
- **Onde:** `ChargeOrder.php:67` e `SyncCustomerToCrm.php:116`.
- **Critério violado:** Tema 2.2, chamada HTTP sem timeout de conexão e timeout total.
- **Seção do livro:** 4.2
- **Gravidade:** baixa
- **O que acontece:** só `timeout(20)` está definido. Provavelmente o Laravel aplica um connect timeout padrão, mas não consegui confirmar na versão instalada, porque não há `vendor/`.
- **Correção sugerida:** acrescentar `->connectTimeout(5)` (ou o valor que o time escolher).

**14. `ChargeOrder` repete erros 4xx permanentes**
- **Onde:** `ChargeOrder.php:77` e `ChargeOrder.php:87`.
- **Critério violado:** Tema 2.5, erro permanente que segue para o retry.
- **Seção do livro:** 4.6
- **Gravidade:** baixa
- **O que acontece:** só 402 e 422 falham na hora. Um 400, 403 ou 404 do gateway cai no `throw()` e gasta as tentativas, com backoff de 10 s, 60 s e 300 s, até virar `PaymentError`.
- **Correção sugerida:** tratar os 4xx permanentes com `$this->fail()`. Ver a dúvida sobre o 401 abaixo.

## 3. Dúvidas

1. **Configuração dos workers e deploy.** O repositório não mostra nada disso. O Tema 7 inteiro (restart no deploy, prazo de parada, PID 1 do container, `--memory`/`--max-time`) e a escada de prazos dependem desses arquivos. Os jobs com `#[Timeout]` acima de 10 s são os quatro: 45 s (`ChargeOrder`, `SyncCustomerToCrm`) e 80 s (`SendNewsletter`, `SendNewsletterChunk`). Um prazo de parada de 10 s (padrão do Supervisor e do Docker Compose) os mata no meio de um deploy. O `--timeout` do Horizon também precisa ficar abaixo de 90 s, e a menos de 80 s o job nunca chega ao próprio timeout.
2. **Cache e Redis.** Qual é o driver de cache? `onOneServer()`, `queue:restart` e os rate limiters dependem de um cache compartilhado entre os servidores. A política de eviction do Redis da queue é `noeviction`, e queue e cache usam servidores separados? Nada disso está no repositório.
3. **Timeout de SMTP.** O envio de 100 e-mails em 80 s cabe? O `config/mail.php` não está no repositório.
4. **O CRM aceita deduplicar por `external_id` ou por chave de idempotência?** Se não aceitar, um `POST /contacts` que deu timeout e é repetido cria um contato duplicado. O `WithoutOverlapping` por usuário ajuda, mas não cobre esse caso.
5. **O gateway aceita o `Idempotency-Key` com parâmetros diferentes?** `ChargeOrder` relê `total_cents`, `currency` e `payment_method_id` do model a cada tentativa. Se esses campos puderem mudar entre tentativas, o gateway pode responder 422 por reutilização da chave, e o código marcaria `PaymentDeclined`.
6. **401 do gateway.** Hoje ele é repetido. É uma chave inválida, então repetir não resolve. O time prefere falhar na hora?
7. **O scheduler reenvia usuários com erro permanente.** Usuário que o CRM recusa com 4xx recebe `fail()`, mantém `crm_synced_at` nulo e é redespachado toda hora, gerando uma linha nova em `failed_jobs` a cada ciclo. Esse caso fica fora dos critérios da revisão, mas vale excluí-lo do `crm-sync-pending` ou marcá-lo.
8. **A unicidade do sync com o CRM não cobre jobs em retry.** O comentário em `routes/console.php:17` diz que `ShouldBeUniqueUntilProcessing` evita duplicar o que já está na fila. O lock cai quando o job começa a rodar, então um job em retry ou em `release()` não está mais protegido. Durante uma queda longa do CRM, o scheduler pode acumular até 12 cópias por usuário.
9. **`deleteWhenMissingModels` em `ChargeOrder` e em `SendNewsletterChunk`.** O descarte é silencioso. Para `ChargeOrder`, um pedido apagado sem cobrança é aceitável? Para o chunk, um job de batch descartado dessa forma pode deixar o batch aberto, sem que o contador pendente caia.
10. **Backoff sem jitter.** `ChargeOrder` e `SyncCustomerToCrm` usam backoff fixo. Vale acrescentar jitter se muitos workers rodarem esses jobs ao mesmo tempo contra o mesmo serviço.

## 4. Conferido sem problema

- `PlaceOrder.php`: dispatch dentro de transação com `afterCommit()` no job.
- `UserObserver.php`: `ShouldHandleEventsAfterCommit`.
- `ChargeOrder.php`:
  - `Idempotency-Key` vem do negócio.
  - `fresh()` e guarda de status.
  - Lock por pedido com `expireAfter(120)` maior que o timeout.
  - `failOnTimeout`.
  - `failed()` mexe só em estado local.
- `SendNewsletter.php`: transição atômica `Draft/Failed → Sending`, batch com `finally` e `allowFailures()` explícito, callback `static`.
- `SendNewsletterChunk.php`: `Batchable` com checagem de cancelamento, índice único em `(newsletter_id, subscriber_id)`, `tries=0` com `maxExceptions` e `retryUntil` no lugar de `#[Tries]`.
- `SyncCustomerToCrm.php`: `release()` sem `#[Tries]`, `fail()` para 4xx, `expireAfter(120)` maior que o timeout, `uniqueFor` definido, `saveQuietly` sem timestamps.
- `config/queue.php`: `retry_after` de 90 s acima de todos os timeouts dos jobs.
- Models, enums, migrations (índices únicos em `gateway_charge_id`, `crm_id` e `newsletter_deliveries`) e `NewsletterMail` (síncrono, fora da queue).

Quer que eu aplique as correções? Se sim, posso começar pelos quatro de gravidade alta.
