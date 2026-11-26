# skill-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01WvBfqozx9xHVA6vebYT9tT","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n $f; done"}}]

# Relatório: revisão das filas

Não alterei nenhum arquivo.

## 1. Inventário

**Jobs** (todos em `app/Jobs`, todos na queue `default` da conexão `redis`):

| Job | Efeito externo | Onde é despachado |
|---|---|---|
| `ChargeOrder` | Cobrança no gateway | `CheckoutController.php:25`, dentro de `DB::transaction` |
| `IssueInvoice` | Nota fiscal na prefeitura (a API não aceita chave de idempotência) | Não achei dispatch |
| `SyncLoyaltyPoints` | Crédito de pontos (a API soma de novo a cada POST e não aceita chave) | Não achei dispatch |
| `SendNewsletter` | E-mail para todos os assinantes | Não achei dispatch |
| `RefreshCustomerStatement` | Só o banco local (`ShouldBeUnique`) | Não achei dispatch |

- **Listeners, notifications e mailables na queue:** não há. `NewsletterMail` é referenciada, mas a classe não está no repositório.
- **Batches e chains:** não há.
- **Conexões:** só `redis` (`retry_after` 90, `after_commit` false). `Queue::route()`, `onQueue()` e `#[Queue]` não aparecem.
- **Workers:**
  - Supervisor (`deploy/supervisor/worker.conf:3`): `queue:work redis --sleep=3 --tries=3 --max-time=3600`, 4 processos.
  - Compose (`compose.yaml:12`): `sh -c "php artisan config:cache && php artisan queue:work redis --timeout=60 --max-time=3600"`.
  - Horizon, systemd e Kubernetes não são usados.
- **Scheduler e service providers:** não há scheduler (nenhum `routes/console.php`). O único provider é `AppServiceProvider`.
- **Deploy:** `deploy/deploy.sh`.

**Escada de prazos (`redis`):**

| Job | HTTP | `#[Timeout]` | `--timeout` do worker | `retry_after` | Prazo de parada |
|---|---|---|---|---|---|
| `ChargeOrder` | 20 s | 30 s | 60 s (padrão no Supervisor, explícito no Compose) | 90 s | 10 s (Supervisor e Compose, padrões) |
| `IssueInvoice` | 20 s | não tem | 60 s | 90 s | 10 s |
| `SyncLoyaltyPoints` | 15 s | 30 s | 60 s | 90 s | 10 s |
| `SendNewsletter` | sem HTTP | 30 s | 60 s | 90 s | 10 s |

Os degraus até o `retry_after` estão em ordem. O prazo de parada fica abaixo do `--timeout` em todos os casos (problema 4).

**Temas pulados:** o 5 (Batches e chains), porque não há batches nem chains.

## 2. Problemas (do mais grave ao menos grave)

### 1. `IssueInvoice` pode emitir a nota duas vezes
- **Onde:** `app/Jobs/IssueInvoice.php:35-43`
- **Critério violado:** Tema 1, item 1 e item 2 (efeito externo sem proteção; intenção não gravada). Tema 4, item 1 (sem `WithoutOverlapping`).
- **Seção do livro:** 3.1, 3.2, 3.3 e 6.2
- **Gravidade:** alta
- **O que acontece:** a única proteção é `if ($this->order->invoice_status === 'issued') return;` (linha 35). Dois workers passam pela guarda juntos. Se um timeout ou um worker morto ocorrer entre `$api->issue()` e o `update()`, o status continua velho. A API da prefeitura não tem chave de idempotência (`InvoiceApi.php:7`), então o retry emite uma segunda nota.
- **Correção sugerida:**
  - Gravar a intenção antes de agir, numa tabela com índice único em `order_id` e `series`, em estado "emitindo".
  - Usar `WithoutOverlapping($this->order->id)->expireAfter(...)` com `refresh()` do model dentro do lock.
  - Se um retry encontrar a intenção em "emitindo" sem resultado, consultar a prefeitura em vez de reemitir, ou falhar para tratamento manual.

### 2. `SyncLoyaltyPoints` pode creditar os pontos duas vezes
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:39-45`, `app/Services/LoyaltyApi.php:5-6`
- **Critério violado:** Tema 1, itens 1 e 2. Tema 4, item 2 (guarda sem `refresh()` dentro do lock).
- **Seção do livro:** 3.1, 3.2, 3.3 e 6.2
- **Gravidade:** alta
- **O que acontece:** o `WithoutOverlapping` por cliente existe (linha 32), mas a guarda `points_synced_on?->isToday()` lê o model carregado antes do lock. O worker que esperou o lock vê o estado antigo e credita de novo. Se o worker morrer entre `credit()` (linha 43) e `update()` (linha 45), o retry credita outra vez. A API soma a cada POST.
- **Correção sugerida:**
  - Gravar a intenção ("crédito do cliente X no dia Y") com índice único antes da chamada.
  - Chamar `$this->customer->refresh()` dentro do lock antes da guarda.
  - Registrar o resultado só depois da resposta, e decidir de forma explícita se um crédito de resultado incerto é repetido ou revisado a mão.

### 3. `SendNewsletter` reenvia a newsletter a todos os assinantes a cada tentativa
- **Onde:** `app/Jobs/SendNewsletter.php:16-17, 28-36`
- **Critério violado:** Tema 1, itens 1 e 2. Tema 2, itens 6 e 7. Tema 7, item 5.
- **Seção do livro:** 3.1, 3.2, 4.2, 4.3 e 9.3
- **Gravidade:** alta
- **O que acontece:** um job único percorre todos os assinantes com `#[Timeout(30)]` e `#[Tries(3)]`. Com uma lista de tamanho real, ele estoura os 30 s no meio. A tentativa 2 recomeça do primeiro assinante, e os que já receberam recebem de novo. Nada marca quem já foi atendido. No deploy, o worker leva `SIGKILL` no meio do loop (problema 4).
- **Correção sugerida:**
  - Dividir o envio em um job por assinante (ou por lote), com um registro único `(issue_id, subscriber_id)` gravado antes do envio.
  - Usar `#[FailOnTimeout]` ou deixar o progresso gravado, para que o retry continue de onde parou.
  - Se o job continuar longo, implementar `Interruptible`.

### 4. O worker leva `SIGKILL` no meio do job (Supervisor e Compose)
- **Onde:** `deploy/supervisor/worker.conf:3`, `compose.yaml:12`
- **Critério violado:** Tema 7, item 3 (prazo de parada ≤ `--timeout`). Tema 7, item 4 (`php` não é o PID 1 no Compose).
- **Seção do livro:** 9.3 e 9.5
- **Gravidade:** alta
- **O que acontece:**
  - **Supervisor:** `stopwaitsecs` não está definido (padrão 10 s), e o `--timeout` é 60 s. Cada deploy ou reinício mata, no meio, um `ChargeOrder`, `IssueInvoice` ou `SyncLoyaltyPoints` em execução. Isso cai direto nos efeitos duplicados dos problemas 1 e 2.
  - **Compose:** `stop_grace_period` não está definido (padrão 10 s). Além disso, o `command` em forma de string usa `sh -c "... && php artisan queue:work ..."`, então o `sh` fica como PID 1 e o `SIGTERM` não chega ao `php`.
- **Correção sugerida:**
  - Supervisor: `stopwaitsecs=` acima do `--timeout`, por exemplo 90, e `--timeout` explícito.
  - Compose: `stop_grace_period` acima de 60 s, e `command` em forma de lista, ou `sh -c "... && exec php artisan queue:work ..."`.
  - Mover o `config:cache` para o build da imagem ou para um entrypoint com `exec`.

### 5. Dispatch dentro da transação, sem `after_commit`
- **Onde:** `app/Http/Controllers/CheckoutController.php:25`, `config/queue.php:19`
- **Critério violado:** Tema 1, item 6
- **Seção do livro:** 3.5
- **Gravidade:** alta
- **O que acontece:** o worker pode pegar `ChargeOrder` antes do commit. O model não existe ainda para ele, e o job falha com `ModelNotFoundException`. Num rollback depois do dispatch, o job fica na fila para um pedido que não existe.
- **Correção sugerida:** `ChargeOrder::dispatch($order)->afterCommit()`, ou `'after_commit' => true` na conexão `redis`. A segunda opção vale para todos os jobs.

### 6. `ChargeOrder` pode cobrar duas vezes
- **Onde:** `app/Jobs/ChargeOrder.php:28-41`
- **Critério violado:** Tema 1, itens 1, 2 e 7. Tema 2, item 6.
- **Seção do livro:** 3.1, 3.2, 3.4, 3.6 e 4.3
- **Gravidade:** alta (a confirmar, ver Dúvida 1)
- **O que acontece:** a guarda `charge_status === 'charged'` (linha 28) tem as mesmas falhas do problema 1. Um worker morto entre o `post()` (linha 32) e o `update()` (linha 41), ou um timeout depois de o gateway ter processado, cobra de novo no retry. O corpo manda `'reference' => "order-{id}"`, mas nenhum header de idempotência e nenhuma intenção gravada.
- **Correção sugerida:**
  - Mandar a chave de idempotência no formato que o gateway aceitar, derivada do pedido (`order-{id}`). Ela deve ser a mesma em todas as tentativas.
  - Gravar a intenção antes de cobrar.
  - Adicionar `#[FailOnTimeout]` se o gateway não deduplicar.

### 7. Nenhum alerta de falha de job
- **Onde:** `app/Providers/AppServiceProvider.php` (não há `Queue::failing()` nem listener de `JobFailed` no projeto)
- **Critério violado:** Tema 3, item 1
- **Seção do livro:** 5.2
- **Gravidade:** alta
- **O que acontece:** um job de cobrança ou de nota que esgota as tentativas vai para `failed_jobs` e ninguém é avisado. O pedido fica sem cobrança e sem nota até alguém olhar a tabela.
- **Correção sugerida:** um listener de `Queue::failing()` que mande uma notification síncrona (sem `ShouldQueue`), dentro de `rescue()`, agrupada por classe do job, com teste.

### 8. `TenantContext` como `singleton`
- **Onde:** `app/Providers/AppServiceProvider.php:15`
- **Critério violado:** Tema 4, item 8. Tema 7, item 7.
- **Seção do livro:** 9.1
- **Gravidade:** alta (vazamento entre clientes)
- **O que acontece:** o worker é um processo longo e o `singleton` sobrevive entre jobs. O `tenantId` do job anterior vale no seguinte se ele não chamar `set()`, e esse job lê ou grava no cliente errado.
- **Correção sugerida:** trocar por `$this->app->scoped(TenantContext::class)`.

### 9. O deploy não reinicia os workers
- **Onde:** `deploy/deploy.sh:15-16`
- **Critério violado:** Tema 7, item 1
- **Seção do livro:** 9.2
- **Gravidade:** média
- **O que acontece:** `supervisorctl reread` e `update` só reiniciam programas cujo `worker.conf` mudou. Num deploy comum o arquivo é igual, então os workers seguem com o código antigo na memória. Ele roda contra as migrations novas e contra payloads novos.
- **Correção sugerida:** acrescentar `php artisan queue:restart` ao fim do deploy, depois do `config:cache`. Veja a Dúvida 3 sobre o cache compartilhado.

### 10. `ShouldBeUnique` sem `#[UniqueFor]`
- **Onde:** `app/Jobs/RefreshCustomerStatement.php:16-17`
- **Critério violado:** Tema 4, item 6
- **Seção do livro:** 6.5
- **Gravidade:** média
- **O que acontece:** sem `#[UniqueFor]`, o lock fica sem prazo. Um worker morto no meio do job deixa o lock preso, e o cliente nunca mais tem o extrato recalculado, porque todo dispatch seguinte é descartado. Um pedido pago enquanto o rebuild roda também tem o dispatch descartado, e o extrato fica sem esse pedido.
- **Correção sugerida:**
  - Adicionar `#[UniqueFor(...)]` com um prazo acima do tempo do job.
  - Considerar `ShouldBeUniqueUntilProcessing`, que libera o lock quando o job começa e não perde o pedido que chega durante o rebuild.

### 11. `WithoutOverlapping` sem `expireAfter()` e com `#[Tries]`
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:17, 32`
- **Critério violado:** Tema 4, itens 3 e 4. Tema 2, item 3.
- **Seção do livro:** 6.2, 6.3, 4.1 e 4.5
- **Gravidade:** média
- **O que acontece:**
  - Sem `expireAfter()`, um worker morto deixa o lock do cliente preso sem prazo, e os jobs dele ficam voltando para a fila.
  - Cada `release` do lock gasta uma tentativa de `#[Tries(3)]`. Com contenção, o job falha com `MaxAttemptsExceededException` sem erro real.
- **Correção sugerida:** `->expireAfter(...)` com prazo acima do `#[Timeout]` (30 s), por exemplo 60. Trocar `#[Tries(3)]` por `#[RetryFor(...)]` com `#[MaxExceptions(3)]`.

### 12. Erro permanente segue para o retry
- **Onde:** `app/Jobs/ChargeOrder.php:32-35`, `app/Jobs/SyncLoyaltyPoints.php:43`, `app/Jobs/IssueInvoice.php:28-31`
- **Critério violado:** Tema 2, item 5
- **Seção do livro:** 4.6
- **Gravidade:** média
- **O que acontece:**
  - `ChargeOrder`: cartão recusado ou 4xx de validação vira `->throw()` e é repetido 3 vezes.
  - `SyncLoyaltyPoints`: membro que não existe (404) é repetido.
  - `IssueInvoice`: só o 422 vira `InvoiceRejected`. Outros 4xx também são repetidos.
- **Correção sugerida:** tratar 4xx (menos 408 e 429) com `$this->fail($e)`. Ou usar `FailOnException` para `RequestException` com status 4xx, ou `dontRetry()`.

### 13. Os testes não cobrem repetição nem falha no meio
- **Onde:** `tests/Feature/ChargeOrderTest.php:17-28` (é o único teste)
- **Critério violado:** Tema 1, item 7
- **Seção do livro:** 3.6
- **Gravidade:** média
- **O que acontece:** o teste roda `ChargeOrder` uma vez e conta uma chamada. Nenhum teste roda o job duas vezes, com falha entre a chamada e o `update()`, para contar a cobrança. `IssueInvoice`, `SyncLoyaltyPoints` e `SendNewsletter` não têm teste nenhum.
- **Correção sugerida:** para cada job com efeito externo, um teste que rode o `handle()` duas vezes e outro com exceção entre o efeito e o registro. Ambos contam as chamadas no `Http::fake()` ou no fake do mailer.

### 14. Prune de `failed_jobs`, scheduler e heartbeat ausentes
- **Onde:** projeto inteiro (não há `routes/console.php`, nem cron para o scheduler)
- **Critério violado:** Tema 3, item 4. Tema 6, itens 2 e 3.
- **Seção do livro:** 5.3, 8.5 e 8.6
- **Gravidade:** média
- **O que acontece:**
  - `queue:prune-failed` não roda, e `failed_jobs` cresce sem limite.
  - Nada confere que os workers estão consumindo. Se o Supervisor ou o container parar, a fila fica parada sem aviso.
  - Não há ping a serviço externo, então a parada do scheduler também passaria sem aviso.
- **Correção sugerida:**
  - Agendar `queue:prune-failed --hours=...`, com retenção maior que o tempo que o time leva para tratar uma falha.
  - Agendar um heartbeat por queue, conferido fora dos workers.
  - Fazer ping do scheduler a um serviço externo.

### 15. Backoff fixo e sem jitter
- **Onde:** `ChargeOrder.php:16`, `IssueInvoice.php:18`, `SyncLoyaltyPoints.php:19`
- **Critério violado:** Tema 2, item 4
- **Seção do livro:** 4.4
- **Gravidade:** baixa
- **O que acontece:** quando o serviço externo cai, os 4 workers (mais os do Compose) repetem nos mesmos instantes e pressionam o serviço juntos.
- **Correção sugerida:** o método `backoff()` com jitter, por exemplo `[10, 30] + random_int(0, 5)`.

### 16. Worker sem `--memory` nem `--max-jobs`
- **Onde:** `deploy/supervisor/worker.conf:3`, `compose.yaml:12`
- **Critério violado:** Tema 7, item 6
- **Seção do livro:** 9.1
- **Gravidade:** baixa
- **O que acontece:** só `--max-time=3600` limita a vida do worker. Um job que vaza memória pode derrubar o processo antes de a hora acabar. O monitor existe nos dois casos (`autorestart` e `restart: unless-stopped`).
- **Correção sugerida:** acrescentar `--memory=256` (ou um valor adequado) e, se quiser, `--max-jobs`.

## 3. Dúvidas

1. **O gateway deduplica pela `reference`?** `ChargeOrder` manda `reference => order-{id}` no corpo. Se o gateway usa esse campo como chave de idempotência, o problema 6 cai para média. Se não aceita chave, precisa de `WithoutOverlapping` com chave do pedido e da intenção gravada.
2. **Quem despacha `IssueInvoice`, `SyncLoyaltyPoints`, `SendNewsletter` e `RefreshCustomerStatement`?** Não achei dispatch no repositório. Preciso saber onde, se é dentro de transação (Tema 1, item 6) e se o scheduler pode disparar o mesmo job duas vezes no dia. `SyncLoyaltyPoints` recebe `$points` no payload (Tema 1, item 5). Se os pontos do dia podem mudar depois do dispatch, o valor devia ser lido no `handle()`.
3. **Qual driver de cache o projeto usa?** Não há `config/cache.php`. O `queue:restart` (problema 9), os locks de `WithoutOverlapping` e o `ShouldBeUnique` precisam de um cache compartilhado entre os servidores. `array`, `null` ou `file` com mais de um servidor quebram os três (Tema 4, item 7; Tema 7, item 2).
4. **Qual mecanismo de deploy vale: Supervisor nos servidores ou Compose ("servidor novo")?** Os dois estão no repositório, e `deploy.sh` não cobre o Compose. Se os dois valem, os problemas 4, 9 e 16 se aplicam a cada um.
5. **A fila de `RefreshCustomerStatement` pode perder o recálculo?** Se um pedido pago durante o rebuild não puder ficar de fora do extrato, use `ShouldBeUniqueUntilProcessing` (problema 10). Se aceita esperar o próximo pedido, basta o `#[UniqueFor]`.
6. **Configuração faltando.**
   - `config/services.php:5` só tem `gateway`. `InvoiceApi` e `LoyaltyApi` leem `services.invoices.*` e `services.loyalty.*`, que não existem.
   - `ChargeOrder` não envia `services.gateway.key`.
   - A migration só cria `orders` e `order_items`. Faltam `invoice_status`, `invoice_number`, `customers.points_synced_on` e `customers.loyalty_id`, que os jobs usam. Se isso estiver em outro lugar, ignore. Se não, o `update()` de `IssueInvoice` quebra depois de a nota ser emitida e o retry emite outra.
7. **Redis do Compose.** A imagem `redis:7-alpine` roda sem configuração, sem `appendonly` e sem volume. Se o container reiniciar, jobs na fila podem ser perdidos. A política de eviction e a separação entre queue e cache também não aparecem no código (Tema 6, item 7).
8. **`CheckoutController` e requisições repetidas.** Um duplo clique cria dois pedidos e duas cobranças. Isso é regra de negócio, não de fila. Mesmo assim, vale um token de idempotência do cliente.

## 4. Conferido sem problema

- `IssueInvoice.php:19-24, 28-31`: `FailOnException([InvoiceRejected::class])` falha de imediato no 422. `failed()` só mexe em estado local.
- `IssueInvoice.php:39`: o parâmetro novo `$series` tem valor de reserva (`$this->series ?? '1'`). O `queue:retry` de payloads antigos funciona.
- `ChargeOrder`, `SyncLoyaltyPoints`, `InvoiceApi` e `LoyaltyApi`: as chamadas HTTP têm `connectTimeout` e `timeout`, ambos abaixo do `#[Timeout]` do job.
- `config/queue.php`: nenhum `#[Timeout]` nem `--timeout` está igual ou acima do `retry_after` (90 s).
- `CheckoutController.php:17-28`: não há chamada HTTP dentro da transação, e as escritas do pedido e dos itens andam na mesma transação.
- `StatementBuilder`, `NewsletterMailer`, `TenantContext` (a classe) e os models não têm problema de fila. O problema do `TenantContext` está no registro como `singleton`.
