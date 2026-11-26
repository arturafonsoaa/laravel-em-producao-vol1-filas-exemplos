# skill-10-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01CwwTW5WEHnmTQkh91E31RB","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all tracked files with line numbers"}}]

# Revisão de filas: Loja (Laravel 13 + Horizon)

Li todos os arquivos do repositório e não alterei nenhum. Os problemas de maior risco: as três filas não aparecem em nenhuma configuração de worker; nenhuma falha de job gera alerta; e a newsletter pode ficar presa em "enviando" com parte dos assinantes sem receber.

## 1. Inventário

**Jobs**

| Job | Queue | Despachado em | Em transação? |
|---|---|---|---|
| `ChargeOrder` | `payments` | `app/Actions/PlaceOrder.php:23` | Sim, com `afterCommit()` no construtor (`ChargeOrder.php:35`) |
| `SendNewsletter` (coordenador) | `newsletter` | `SendNewsletterCommand.php:21` | Não |
| `SendNewsletterChunk` (batch) | `newsletter` | `SendNewsletter.php:76`, por `$batch->add()` | Não |
| `SyncCustomerToCrm` | `crm` | `UserObserver.php:16` (com `ShouldHandleEventsAfterCommit`) e o scheduler em `routes/console.php:23` | Não |

`NewsletterMail` não vai para a queue: é enviado de forma síncrona dentro do chunk. Não há listeners nem notifications na queue.

**Batches e chains:** há um batch, `newsletter-{id}`, com `allowFailures()` e só o callback `finally` (não tem `then` nem `catch`). Não há chains.

**Conexões:** só `redis`, com `retry_after` 90 e `after_commit` false. A queue padrão `default` não é usada por nenhum job.

**Workers, deploy e infraestrutura:** o repositório não tem `config/horizon.php`, Supervisor, systemd, Docker, Kubernetes, script de deploy, `config/cache.php`, `config/database.php` nem testes.

**Escada de prazos (conexão `redis`, `retry_after` 90)**

| Job | Timeout HTTP ou SMTP | Timeout do job | `--timeout` do worker | Prazo de parada |
|---|---|---|---|---|
| ChargeOrder | 20 s (sem `connectTimeout`) | 45 | ? | ? |
| SyncCustomerToCrm | 20 s (sem `connectTimeout`) | 45 | ? | ? |
| SendNewsletter | não faz chamadas | 80 | ? | ? |
| SendNewsletterChunk | SMTP, não aparece no código | 80 | ? | ? |

Todos os timeouts que aparecem no código ficam abaixo dos 90 s do `retry_after`, mas os jobs de 80 s têm só 10 s de folga. O `--timeout` do worker e o prazo de parada não aparecem no código.

**Temas pulados:** nenhum. Os itens do tema 7 viraram "Dúvidas" porque o repositório não tem configuração de workers.

## 2. Problemas

### Gravidade alta

**P1. As queues `payments`, `newsletter` e `crm` não aparecem em nenhum worker**
- **Onde:** `ChargeOrder.php:35`, `SendNewsletter.php:36`, `SendNewsletterChunk.php:40`, `SyncCustomerToCrm.php:36`. O `config/horizon.php` não existe.
- **Critério violado:** tema 6, item 1 (queue usada sem worker). **Seção do livro:** 8.2.
- **O que acontece:** sem `config/horizon.php` publicado, o Horizon usa a config padrão do pacote, cujo supervisor só escuta `default`. Cobranças, newsletters e syncs ficariam parados na fila sem nenhum erro.
- **Correção sugerida:** publicar o `config/horizon.php` com supervisors que cubram as três queues. Se a config vive fora do repositório, conferir ali.

**P2. Nenhum alerta quando um job falha**
- **Onde:** o `AppServiceProvider.php` não tem `Queue::failing()`. O `ChargeOrder.php:109` e o `SendNewsletter.php:67` só gravam log.
- **Critério violado:** tema 3, item 1. **Seção do livro:** 5.2.
- **O que acontece:** um pedido em `PaymentError` ou uma newsletter que terminou com lotes falhos só aparece no log, e ninguém fica sabendo.
- **Correção sugerida:** criar um listener de `Queue::failing()` com envio síncrono dentro de `rescue()`, agrupado por classe do job, e com teste.

**P3. `SendNewsletter` monta o batch inteiro num job de 80 s, com `tries = 1` e sem `failed()`**
- **Onde:** `SendNewsletter.php:28-30` e `:75-77`.
- **Critério violado:** tema 5, item 7 (batch grande montado de uma vez em vez de loaders). **Seção do livro:** 7.4.
- **O que acontece:** com muitos assinantes, os milhares de `add()` passam de 80 s. O coordenador morre no meio, a newsletter fica em `Sending` para sempre (o claim só aceita `Draft` e `Failed`, então nem dá para reenviar) e parte dos assinantes não recebe nada. Os chunks que já entraram podem ainda zerar o `pendingJobs` e disparar o `finally`, que marca `Sent` mesmo com a lista incompleta.
- **Correção sugerida:** abrir o batch com jobs loaders que pegam faixas de IDs e chamam `$this->batch()->add()`. Acrescentar um `failed()` que devolve o status para `Failed`.

**P4. `SyncCustomerToCrm` decide entre POST e PUT pelo model carregado antes do lock**
- **Onde:** `SyncCustomerToCrm.php:70` e `:79-81`, com o lock em `:60`.
- **Critério violado:** tema 4, item 2 (guarda sem `refresh()` dentro do lock). **Seção do livro:** 6.2.
- **O que acontece:** o job B carrega o usuário com `crm_id = null` enquanto o A está rodando. O A termina e solta o lock. O B pega o lock e faz um segundo `POST /contacts`. O resultado é um contato duplicado no CRM, e o `crm_id` do primeiro fica órfão.
- **Correção sugerida:** começar o `handle()` com `$user = $this->user->refresh();`.

**P5. Nenhum heartbeat por queue**
- **Onde:** `routes/console.php`, que só tem o `crm-sync-pending`.
- **Critério violado:** tema 6, item 2. **Seções do livro:** 8.5 e 8.6.
- **O que acontece:** se uma fila para (por exemplo, por causa do P1, ou com um worker morto), nada avisa.
- **Correção sugerida:** criar um job de heartbeat por queue, despachado pelo scheduler, que grava o horário em que rodou. Uma tarefa do scheduler, fora dos workers, alerta quando esse horário fica velho.

### Gravidade média

**P6. `ChargeOrder` usa `$tries = 4` junto com `WithoutOverlapping`**
- **Onde:** `ChargeOrder.php:24` e `:48-50`.
- **Critérios violados:** tema 2, item 3 e tema 4, item 4. **Seções do livro:** 4.1, 4.5 e 6.2.
- **O que acontece:** um segundo dispatch do mesmo pedido gasta as 4 tentativas voltando do lock a cada 30 s e cai com `MaxAttemptsExceededException`. O `failed()` dele marca `PaymentError` enquanto o primeiro job ainda espera o backoff. Na volta, o primeiro vê um status diferente de `Pending` e sai sem cobrar.
- **Correção sugerida:** trocar por `retryUntil()` e `$maxExceptions`, como já fazem os outros dois jobs.

**P7. A nova tentativa de `ChargeOrder` lê os parâmetros do model relido**
- **Onde:** `ChargeOrder.php:57` e `:69-71`.
- **Critério violado:** tema 1, item 3. **Seção do livro:** 3.4.
- **O que acontece:** se `total_cents` ou `payment_method_id` mudam entre tentativas, a mesma `Idempotency-Key` vai com parâmetros diferentes. O gateway recusa ou devolve a cobrança antiga, e o pedido fica divergente. Além disso, o `queue:retry` de um `ChargeOrder` que falhou não faz nada, porque o status já é `PaymentError` e o `handle()` sai sem fazer nada. O comentário em `:99-100` dá a entender que basta reprocessar.
- **Correção sugerida:** gravar a tentativa de cobrança (chave, valor, moeda e método) numa tabela com índice único antes do POST, e reenviar sempre o que está gravado. Documentar o caminho de reprocessamento.

**P8. Nenhum job com efeito externo tem teste de execução dupla**
- **Onde:** não existe pasta `tests/`. Afeta `ChargeOrder`, `SendNewsletterChunk` e `SyncCustomerToCrm`.
- **Critério violado:** tema 1, item 7. **Seção do livro:** 3.6.
- **O que acontece:** as proteções de idempotência (a chave, o `newsletter_deliveries`) não são verificadas, e uma regressão passaria sem ninguém ver.
- **Correção sugerida:** escrever testes que rodam cada job duas vezes, com falha no meio, e contam as chamadas com `Http::fake()` e `Mail::fake()`.

**P9. O scheduler não faz ping a um serviço externo**
- **Onde:** `routes/console.php`.
- **Critério violado:** tema 6, item 3. **Seção do livro:** 8.6.
- **O que acontece:** se o scheduler para, param juntos o heartbeat do P5 e a rede de segurança do CRM, sem nenhum aviso.
- **Correção sugerida:** acrescentar uma tarefa que faz ping a um serviço externo a cada minuto, por exemplo com `->pingOnSuccess()`.

**P10. Nenhum alerta para um batch de newsletter aberto além do prazo**
- **Onde:** `SendNewsletter.php:54-73`.
- **Critério violado:** tema 6, item 6. **Seção do livro:** 8.7.
- **O que acontece:** uma newsletter presa em `Sending` (veja o P3) passa despercebida.
- **Correção sugerida:** criar uma tarefa no scheduler que alerta sobre batches com `finished_at` nulo há mais de X horas.

**P11. `queue:prune-failed` e `queue:prune-batches --unfinished` não estão no scheduler**
- **Onde:** `routes/console.php`.
- **Critérios violados:** tema 3, item 4 e tema 5, item 9. **Seções do livro:** 5.3 e 7.5.
- **O que acontece:** as tabelas `failed_jobs` e `job_batches` crescem sem limite.
- **Correção sugerida:** agendar os dois comandos, com uma retenção maior que o tempo que o time leva para tratar uma falha.

### Gravidade baixa

**P12. Backoff fixo, sem jitter**
- **Onde:** `ChargeOrder.php:41`, `SendNewsletterChunk.php:46`, `SyncCustomerToCrm.php:47`.
- **Critério violado:** tema 2, item 4. **Seção do livro:** 4.4.
- **O que acontece:** o scheduler despacha centenas de syncs de uma vez. Quando o CRM cai, todos voltam juntos em ondas de 15, 60 e 300 s.
- **Correção sugerida:** acrescentar jitter no `backoff()`.

**P13. As chamadas HTTP não têm `connectTimeout()`**
- **Onde:** `ChargeOrder.php:67`, `SyncCustomerToCrm.php:116`.
- **Critério violado:** tema 2, item 2. **Seção do livro:** 4.2.
- **O que acontece:** as chamadas dependem do valor padrão de conexão do cliente HTTP, sem um prazo definido no código.
- **Correção sugerida:** acrescentar, por exemplo, `->connectTimeout(5)`.

**P14. O `finally` decide pelo `failedJobs`**
- **Onde:** `SendNewsletter.php:59`.
- **Critério violado:** tema 5, item 4. **Seção do livro:** 7.2.
- **O que acontece:** hoje o resultado é equivalente. Mas depois de um `queue:retry` dos lotes que falharam, o `finally` roda de novo e pode trocar o status de um reenvio que está em andamento.
- **Correção sugerida:** decidir por `pendingJobs` e conferir o status atual antes de escrever.

**P15. Em `ChargeOrder`, os códigos 400, 404 e 409 vão para o retry**
- **Onde:** `ChargeOrder.php:77` e `:87`.
- **Critério violado:** tema 2, item 5. **Seção do livro:** 4.6.
- **O que acontece:** um erro permanente gasta cerca de 6 minutos em tentativas inúteis antes de virar `PaymentError`.
- **Correção sugerida:** chamar `$this->fail()` para os 4xx permanentes que o gateway documenta.

## 3. Dúvidas

1. **Deduplicação no CRM:** o CRM deduplica por `external_id` ou aceita chave de idempotência? Se não, um worker que morre depois do `POST /contacts` e antes do `saveQuietly`, ou um timeout sem `failOnTimeout`, cria contato duplicado. Isso pede intenção gravada ou `#[FailOnTimeout]`. (Temas 1.1, 2.6 e 4.1)
2. **Configuração dos workers:** onde está (Horizon, Supervisor, Compose)? Quais são o `--timeout`, o `--memory`/`--max-jobs`/`--max-time` e o prazo de parada? Estes jobs passam dos 10 s de prazo de parada padrão do Supervisor e do Docker Compose: `ChargeOrder` (45 s), `SyncCustomerToCrm` (45 s), `SendNewsletter` (80 s) e `SendNewsletterChunk` (80 s). (Temas 7.3, 7.5 e 7.6)
3. **Deploy:** o deploy roda `horizon:terminate` em todas as máquinas de worker? O repositório não tem script de deploy. (Tema 7.1)
4. **Cache:** qual é o store padrão? Os locks (`WithoutOverlapping`, `ShouldBeUnique`, `RateLimited`, `onOneServer`) e o `queue:restart` precisam de um cache compartilhado. (Temas 4.7 e 7.2)
5. **Redis:** a queue usa o servidor Redis `default`. É o mesmo do cache? A política de eviction é `noeviction`? Há alerta de memória e de `evicted_keys`? (Tema 6.7)
6. **Tamanho da lista:** quantos assinantes há? Com 20 chunks por minuto, uma lista com mais de cerca de 720 mil assinantes passa do `retryUntil` de 6 h, e os últimos chunks falham sem ter tentado enviar.
7. **Erros 4xx permanentes no CRM:** usuários com erro 4xx permanente voltam a ser despachados a cada hora pelo `crm-sync-pending` e enchem o `failed_jobs`. É intencional?

## 4. Conferido sem problema

- `app/Actions/PlaceOrder.php`: o dispatch fica dentro da transação, mas usa `afterCommit()`.
- `app/Observers/UserObserver.php`: usa `ShouldHandleEventsAfterCommit`.
- `SendNewsletterChunk.php`: tem `Batchable`, confere o cancelamento, usa `retryUntil()` com `maxExceptions` junto do `RateLimited` e registra a entrega com índice único (`newsletter_deliveries`, migration `:38`).
- O `finally` do batch é `static` e leve. Usar `allowFailures()` é uma decisão clara.
- `ChargeOrder`: a chave de idempotência vem do negócio, o `fresh()` fica dentro do lock, o `WithoutOverlapping` tem chave e `expireAfter(120)` acima do timeout de 45 s, o `failOnTimeout` está definido e o `failed()` só mexe em estado local.
- `SyncCustomerToCrm`: tem `uniqueFor`, o 429 respeita o `Retry-After` e os 4xx chamam `fail()`.
- `config/queue.php` e as migrations.

Não alterei nenhum arquivo. Se você aprovar, posso aplicar as correções começando pelo P1, P3, P4 e P6.
