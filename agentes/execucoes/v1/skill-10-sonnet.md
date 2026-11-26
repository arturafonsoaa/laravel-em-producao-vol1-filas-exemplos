# skill-10-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01Kgc5kStiEnYb73dQrtKQBj","tool_input":{"command":"for f in README.md composer.json config/queue.php config/services.php routes/console.php app/Actions/PlaceOrder.php app/Console/Commands/SendNewsletterCommand.php app/Jobs/*.php app/Mail/NewsletterMail.php app/Models/*.php app/Observers/UserObserver.php app/Providers/AppServiceProvider.php app/Enums/*.php database/migrations/*.php; do echo \"=== $f\"; cat -n $f; done"}}]

# Revisão das filas: relatório

Não alterei nenhum arquivo. O repositório não tem `config/horizon.php`, Supervisor, Docker nem script de deploy, então a revisão cobre só o código da aplicação.

## 1. Inventário

**Jobs** (todos em `redis`, queue própria por job)

| Job | Queue | Dispatch | Observação |
|---|---|---|---|
| `ChargeOrder` | `payments` | `PlaceOrder.php:23`, dentro de `DB::transaction` | usa `afterCommit()` no construtor |
| `SendNewsletter` (coordenador) | `newsletter` | `SendNewsletterCommand.php:14` | cria o batch |
| `SendNewsletterChunk` | `newsletter` | `batch->add()` em `SendNewsletter.php:76` | `RateLimited`, `Batchable` |
| `SyncCustomerToCrm` | `crm` | `UserObserver.php:16` (`ShouldHandleEventsAfterCommit`) e scheduler `console.php:19-25` | `ShouldBeUniqueUntilProcessing` |

- **Batch:** `newsletter-{id}`, com `allowFailures()` e só `finally`, sem `then` nem `catch`.
- **Chains:** não há.
- **Listeners, notifications e mailables na queue:** não há. O `NewsletterMail` é síncrono.
- **Conexões:** só `redis`, com `retry_after` 90 e `after_commit` false (`config/queue.php:17,19`).
- **Scheduler:** uma tarefa, `crm-sync-pending`, de hora em hora.
- **Workers:** nenhum arquivo no repositório.

**Escada de prazos** (`redis`, `retry_after` = 90 s)

| Job | HTTP | `$timeout` | `--timeout` do worker | `retry_after` |
|---|---|---|---|---|
| `ChargeOrder` | 20 s | 45 s | desconhecido | 90 s |
| `SyncCustomerToCrm` | 20 s | 45 s | desconhecido | 90 s |
| `SendNewsletterChunk` | sem HTTP (SMTP) | 80 s | desconhecido | 90 s |
| `SendNewsletter` | sem HTTP | 80 s | desconhecido | 90 s |

- A ordem está certa nos degraus que o código mostra.
- Faltam o `--timeout` do worker e o prazo de parada, que não aparecem no repositório.
- O `WithoutOverlapping` de `ChargeOrder` e de `SyncCustomerToCrm` usa `expireAfter(120)`, acima do `$timeout` de 45 s.

**Temas:**
- **Tema 7 (deploy dos workers):** não deu para revisar, por falta de arquivos. Está em Dúvidas.
- **Tema 6, itens 6.1, 6.4, 6.5 e 6.7:** sem arquivos de worker ou de Redis para conferir. 6.1 e 6.7 estão em Dúvidas. 6.4 não se aplica, porque o código não usa `tags()` nem painel de espera. Os itens 6.2, 6.3 e 6.6 foram revisados.

## 2. Problemas (do mais grave ao menos grave)

### 1. Nenhum alerta de job falhado
- **Onde:** `app/Providers/AppServiceProvider.php:18` (o `boot()` só registra rate limiters) e `ChargeOrder.php:97`.
- **Critério violado:** Tema 3, item 1, sem listener de `Queue::failing()` ou `JobFailed` que alerte.
- **Seção do livro:** 5.2
- **Gravidade:** alta
- **O que acontece:** o `ChargeOrder` esgota as tentativas, `failed()` põe o pedido em `payment_error` e só grava no log. A cobrança fica com resultado incerto e ninguém é avisado. O mesmo vale para falhas da newsletter e do CRM.
- **Correção sugerida:**
  - Registrar `Queue::failing()` com envio síncrono dentro de `rescue()`.
  - Agrupar o alerta por classe do job.
  - Cobrir o listener com teste.

### 2. Sem heartbeat por queue e sem ping do scheduler
- **Onde:** `routes/console.php`. A única tarefa é `crm-sync-pending`, sem heartbeat nem ping externo.
- **Critério violado:** Tema 6, itens 2 e 3.
- **Seção do livro:** 8.5, 8.6
- **Gravidade:** alta
- **O que acontece:** se o worker de `payments`, `newsletter` ou `crm` parar, ou se o próprio scheduler parar, os jobs ficam parados sem aviso. O `LongWaitDetected` do Horizon não pega esse caso.
- **Correção sugerida:**
  - Despachar um job de heartbeat por queue pelo scheduler e conferir o resultado fora dos workers.
  - Fazer o scheduler pingar um serviço externo que avise quando o ping parar.

### 3. `ChargeOrder` com `$tries` e `WithoutOverlapping`
- **Onde:** `ChargeOrder.php:24` (`$tries = 4`) e `:48-50` (`releaseAfter(30)`).
- **Critério violado:** Tema 2, item 3 e Tema 4, item 4, `#[Tries]` em job que volta à fila sem exceção.
- **Seção do livro:** 4.1, 4.5, 6.2
- **Gravidade:** média
- **O que acontece:** cada volta pelo lock gasta uma tentativa. Com o lock ocupado, o job falha por `MaxAttemptsExceededException` sem ter chamado o gateway. O `failed()` então grava `payment_error` num pedido que nunca foi cobrado.
- **Correção sugerida:**
  - Trocar por `retryUntil()` (`#[RetryFor]`) com `$maxExceptions` (`#[MaxExceptions]`), como o `SyncCustomerToCrm` já faz.
  - Manter o backoff.

### 4. Coordenador da newsletter pode ficar em `sending` para sempre
- **Onde:** `SendNewsletter.php:43-48` (claim para `Sending`), `:28` (`$tries = 1`) e `:30` (`$timeout = 80`).
- **Critério violado:** Tema 1, item 2, ação sem fechamento recuperável. Também Tema 6, item 6, sem alerta de batch aberto.
- **Seção do livro:** 3.2, 3.3, 8.7
- **Gravidade:** média
- **O que acontece:** se o worker morre, ou o `$timeout` de 80 s estoura num cadastro grande de assinantes, depois do claim, o job não tem retry. Um `newsletter:send` novo é ignorado porque `claimed === 0`. A newsletter fica em `sending` sem alerta.
- **Correção sugerida:**
  - Tratar `Sending` como reentrante, por exemplo com `Sending` e batch ausente ou antigo.
  - Alertar sobre newsletter em `sending` há mais que um prazo.

### 5. Batch montado de fora, com risco de `finally` precoce
- **Onde:** `SendNewsletter.php:54-73` (batch vazio despachado) e `:75-77` (`add()` feito pelo coordenador, que não é job do batch).
- **Critério violado:** Tema 5, item 7, batch grande montado de uma vez em vez de começar com loaders que chamam `$this->batch()->add()`.
- **Seção do livro:** 7.4
- **Gravidade:** média
- **O que acontece:** se os chunks já adicionados terminam antes de o loop acabar, `pendingJobs` chega a zero. O `finally` roda e marca a newsletter como `Sent`, enquanto ainda há chunks entrando e saindo. Num cadastro grande, o status fica errado e o reenvio é bloqueado.
- **Correção sugerida:**
  - Despachar o batch com um job loader `Batchable`.
  - Fazer o loader chamar `$this->batch()->add()` por página e se reenfileirar.

### 6. Resultado do batch decidido por `failedJobs`
- **Onde:** `SendNewsletter.php:59` (`$failed = $batch->failedJobs > 0`).
- **Critério violado:** Tema 5, item 4.
- **Seção do livro:** 7.2
- **Gravidade:** média
- **O que acontece:** o status `Sent` ou `Failed` depende de uma contagem que muda com `queue:retry`. O critério manda decidir por `pendingJobs`.
- **Correção sugerida:** decidir o término e o sucesso por `pendingJobs` e `cancelled()`. Usar `failedJobs` só para o relato.

### 7. Newsletter envia o e-mail antes de gravar a entrega
- **Onde:** `SendNewsletterChunk.php:78` (`Mail::send`) e `:81` (`insertOrIgnore`). O índice único está na migration `100100`.
- **Critério violado:** Tema 1, itens 1 e 2, a intenção é gravada depois da ação.
- **Seção do livro:** 3.1, 3.2, 3.4
- **Gravidade:** média
- **O que acontece:** se o worker morre entre o `send` e o `insertOrIgnore`, o retry reenvia o e-mail daquele assinante. Há um e-mail duplicado por morte de worker, e a decisão entre repetir e perder não está registrada.
- **Correção sugerida:**
  - Decidir a semântica: gravar a intenção antes (no máximo uma vez) ou depois (pelo menos uma vez).
  - Documentar a decisão no job. Isso depende de você; veja Dúvidas.

### 8. Nenhum teste dos jobs com efeito externo
- **Onde:** `ChargeOrder`, `SyncCustomerToCrm` e `SendNewsletterChunk`. O repositório não tem diretório de testes, embora `phpunit` esteja no `composer.json`.
- **Critério violado:** Tema 1, item 7.
- **Seção do livro:** 3.6
- **Gravidade:** média
- **O que acontece:** nada garante que rodar o job duas vezes, ou com falha no meio, produz um só efeito. Uma regressão duplica cobrança, contato ou e-mail sem ser notada.
- **Correção sugerida:** para cada um, um teste que roda o job duas vezes, com falha simulada no meio, e conta o efeito.

### 9. Guarda do CRM lê `$this->user` sem recarregar no lock
- **Onde:** `SyncCustomerToCrm.php:70` (`$user = $this->user`) e `:79` (decide `put` ou `post` por `$user->crm_id`).
- **Critério violado:** Tema 4, item 2.
- **Seção do livro:** 6.2
- **Gravidade:** baixa
- **O que acontece:** o model é carregado antes dos middlewares. Numa janela estreita, um job anterior pode ter gravado `crm_id` entre o carregamento e o lock, e o segundo faz `POST` de novo.
- **Correção sugerida:** chamar `$this->user->refresh()` no início do `handle()`.

### 10. Chamadas HTTP sem timeout de conexão
- **Onde:** `ChargeOrder.php:67` e `SyncCustomerToCrm.php:116`. As duas usam só `->timeout(20)`.
- **Critério violado:** Tema 2, item 2.
- **Seção do livro:** 4.2
- **Gravidade:** baixa
- **O que acontece:** uma conexão que não completa consome os 20 s inteiros. Com `$timeout` de 45 s, o job pode estourar antes de qualquer resposta.
- **Correção sugerida:** acrescentar `->connectTimeout(5)` (ou valor equivalente) nas duas.

### 11. `ChargeOrder` retenta erros 4xx permanentes
- **Onde:** `ChargeOrder.php:77` trata só 402 e 422. O `throw()` de `:87` cobre 400, 401, 403 e 404.
- **Critério violado:** Tema 2, item 5.
- **Seção do livro:** 4.6
- **Gravidade:** baixa
- **O que acontece:** um 400 ou 403 fica passando por backoff de 10 s, 60 s e 300 s antes de falhar. A falha chega tarde ao `payment_error`.
- **Correção sugerida:** falhar na hora com `$this->fail()` em 4xx, exceto 408 e 429, como o job do CRM já faz.

### 12. Backoff fixo, sem jitter
- **Onde:** `ChargeOrder.php:39-42`, `SendNewsletterChunk.php:54-57` e `SyncCustomerToCrm.php:30-33`.
- **Critério violado:** Tema 2, item 4.
- **Seção do livro:** 4.4
- **Gravidade:** baixa
- **O que acontece:** numa queda do gateway, do CRM ou do SMTP, todos os jobs falhados voltam no mesmo segundo.
- **Correção sugerida:** acrescentar variação aleatória (jitter) no `backoff()`, ou em quem o calcula.

### 13. `deleteWhenMissingModels` silencioso
- **Onde:** `ChargeOrder.php:31`, `SendNewsletterChunk.php:33`, `SendNewsletter.php:32` e `SyncCustomerToCrm.php:32`.
- **Critério violado:** Tema 3, item 3.
- **Seção do livro:** 5.1
- **Gravidade:** baixa
- **O que acontece:**
  - O descarte não deixa `failed()`, evento nem registro.
  - Num chunk de newsletter apagado, o batch não é notificado e fica com `pendingJobs` aberto.
  - Para `SyncCustomerToCrm` o descarte parece adequado.
- **Correção sugerida:**
  - Em `ChargeOrder` e nos jobs da newsletter, registrar o descarte, por exemplo com `catch` de `ModelNotFoundException`, log e alerta.
  - Decidir caso a caso (veja Dúvidas sobre `ChargeOrder`).

### 14. Chunk de newsletter sem `SkipIfBatchCancelled`
- **Onde:** `SendNewsletterChunk.php:57` (só `RateLimited`) e `:62` (checagem manual de `cancelled()`).
- **Critério violado:** Tema 5, item 5.
- **Seção do livro:** 7.2, 7.3
- **Gravidade:** baixa
- **O que acontece:** a checagem existe, mas vem depois do `RateLimited`. Um chunk de batch cancelado ainda gasta quota do limiter e pode voltar à fila antes de sair.
- **Correção sugerida:** pôr `SkipIfBatchCancelled` como primeiro middleware e manter a checagem como defesa.

### 15. Nenhum `queue:prune-failed` nem `queue:prune-batches` no scheduler
- **Onde:** `routes/console.php`. Só existe `crm-sync-pending`.
- **Critério violado:** Tema 3, item 4 e Tema 5, item 9.
- **Seção do livro:** 5.3, 7.5
- **Gravidade:** baixa
- **O que acontece:** `failed_jobs` e `job_batches` crescem sem limite. Batches abertos nunca são limpos.
- **Correção sugerida:**
  - Agendar `queue:prune-failed --hours=<retenção maior que o tempo de tratamento>`.
  - Agendar `queue:prune-batches --hours=48 --unfinished=72`.

## 3. Dúvidas

1. **Workers e deploy (Tema 7 inteiro e item 6.1).** Não há config do Horizon, Supervisor, Docker ou script de deploy no repositório.
   - Sem `config/horizon.php` publicado, o padrão do Horizon só consome a queue `default`. `payments`, `newsletter` e `crm` ficariam sem worker.
   - Onde ficam esses arquivos? Preciso deles para conferir supervisors e `queue`, `--timeout` menor que o `retry_after` de 90 s, `--tries`, `--memory`/`--max-time`, prazo de parada, `exec` no PID 1 e `horizon:terminate` no deploy.
2. **Cache compartilhado.** Não há `config/cache.php`. `WithoutOverlapping`, `RateLimited`, `ShouldBeUniqueUntilProcessing`, `onOneServer()` e o sinal de restart dependem de cache compartilhado entre servidores. Qual store é usado em produção (Tema 4, item 7 e Tema 7, item 2)?
3. **Redis.** A queue e o cache usam o mesmo servidor? A política de eviction é `noeviction`? Há alerta de memória e de `evicted_keys` (Tema 6, item 7)?
4. **CRM.** A API aceita chave de idempotência ou faz dedup por `external_id`?
   - Se não, o `POST /contacts` de `SyncCustomerToCrm.php:81` pode criar um contato duplicado quando o worker morre entre a resposta e o `saveQuietly`.
   - Nesse caso falta chave de idempotência ou uma busca por `external_id` antes do `POST` (Tema 1, item 1 e Tema 4, item 1).
5. **Gateway de pagamento.** O gateway honra o `Idempotency-Key: order-{id}` de `ChargeOrder.php:65`? Por quanto tempo? O código só funciona se ele honrar.
6. **`failOnTimeout` no `ChargeOrder` (`:29`).** Com chave de idempotência, repetir depois de um timeout seria seguro. Hoje um timeout vai direto para `payment_error` e conferência manual. É a intenção?
7. **`deleteWhenMissingModels` no `ChargeOrder`.** Se o pedido some (cascade do usuário) com cobrança pendente, descartar em silêncio é aceitável?
8. **Newsletter (problema 7).** Entre e-mail duplicado de vez em quando e e-mail perdido de vez em quando, qual você prefere?
9. **Varredura horária do CRM (`console.php:19-25`).** Usuários cujo job falhou de forma permanente (4xx via `fail()`) continuam com `crm_synced_at` nulo. São redespachados e falham de novo toda hora, para sempre. Isso é intencional ou deve haver um estado terminal?

## 4. Conferido sem problema

- `app/Actions/PlaceOrder.php`: dispatch dentro da transação, com `afterCommit()` no job.
- `app/Observers/UserObserver.php`: `ShouldHandleEventsAfterCommit`.
- `app/Mail/NewsletterMail.php`: síncrono, sem estado de fila.
- `config/queue.php`: `retry_after` de 90 s acima de todos os `$timeout`. O driver de falhas `database-uuids` tem tabela criada.
- Migrations:
  - `newsletter_deliveries` tem índice único `(newsletter_id, subscriber_id)`.
  - `orders.gateway_charge_id` e `users.crm_id` são únicos.
  - `job_batches` e `failed_jobs` existem.
- `ChargeOrder`:
  - `Idempotency-Key` vem do negócio (`order-{id}`).
  - Faz `fresh()` dentro do lock.
  - `WithoutOverlapping` tem chave por pedido e `expireAfter(120)` acima do `$timeout`.
  - `failed()` só mexe em estado local.
- `SyncCustomerToCrm`:
  - `$tries = 0` com `retryUntil` e `maxExceptions`.
  - `ShouldBeUniqueUntilProcessing` com `$uniqueFor`.
  - 429 vira `release()` e 4xx vira `fail()`.
  - Chave do `WithoutOverlapping` por usuário, com `expireAfter`.
  - `saveQuietly` evita loop de observer.
- `SendNewsletterChunk`: `$tries = 0` com `maxExceptions` e `retryUntil`, e retry que pula os já entregues.
- `SendNewsletter`:
  - `finally` com `static function` que usa só o id.
  - Claim atômico por `UPDATE` condicional.
  - Tratamento do caso sem assinantes.
  - `allowFailures()` explícito.
- `AppServiceProvider`: rate limiters definidos e coerentes com os middlewares.
- Não encontrei `singleton` nem propriedade estática guardando estado de job (Tema 4, item 8).
