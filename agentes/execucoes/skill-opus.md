# skill-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_014YzE66dVYJptXssWtyPe42","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all project files with line numbers"}},{"tool_name":"Bash","tool_use_id":"toolu_01WFJuqucX2E62fPx5vJ8MMM","tool_input":{"command":"git ls-files | xargs -I{} sh -c 'echo \"=== {}\"; cat -n \"{}\"'","description":"Print all project files with line numbers"}}]

# Revisão das filas

Não alterei nenhum arquivo. Li os 25 arquivos versionados do projeto. Não rodei teste nenhum: a revisão foi só de leitura.

## 1. Inventário

**Jobs:** não há listeners, notifications nem mailables na queue.

| Job | Despachado em | Atributos |
|---|---|---|
| `ChargeOrder` | `CheckoutController.php:25`, **dentro de `DB::transaction`** | `Tries(3)`, `Backoff(10)`, `Timeout(30)` |
| `IssueInvoice` | não encontrado | `Tries(3)`, `Backoff([10,30])`, `FailOnException(InvoiceRejected)` |
| `RefreshCustomerStatement` | não encontrado (o comentário diz "a cada pedido pago") | `Tries(3)`, `ShouldBeUnique` |
| `SendNewsletter` | não encontrado | `Tries(3)`, `Timeout(30)` |
| `SyncLoyaltyPoints` | não encontrado (o comentário diz "uma vez por dia") | `Tries(3)`, `Timeout(30)`, `Backoff([10,60])`, `WithoutOverlapping` |

**Conexões e queues:** só `redis`, queue `default`, `retry_after` 90 e `after_commit` false. Não há `onQueue()` nem `#[Queue]`.

**Workers:**
- Supervisor: 4 processos, `queue:work redis --tries=3 --max-time=3600`, sem `--timeout` (o padrão é 60) e sem `stopwaitsecs`.
- Docker Compose: `sh -c "... queue:work redis --timeout=60 --max-time=3600"`, sem `stop_grace_period`.
- Não há Horizon, scheduler, `config/cache.php` nem listener de falha.

**Escada de prazos (conexão `redis`):** HTTP (Charge 25 s, Invoice 25 s, Loyalty 20 s) < `#[Timeout]` 30 s (Invoice e Statement não têm, valem os 60 do worker) < `--timeout` 60 s < `retry_after` 90 s. A escada está em ordem. O prazo de parada é que não fecha: 10 s no Supervisor e 10 s no Compose, os dois abaixo dos 60 s do `--timeout`.

**Temas pulados:** o 5 (batches e chains), porque não há batches nem chains.

## 2. Problemas

### Gravidade alta

**P1. O dispatch do `ChargeOrder` roda dentro da transação, sem `after_commit`**
- **Onde:** `app/Http/Controllers/CheckoutController.php:25`, `config/queue.php:19`
- **Critério violado:** Tema 1.6, dispatch em transação numa conexão sem `after_commit`
- **Seção do livro:** 3.5
- **O que acontece:** o worker pega o job antes do commit e não acha o `Order`, e o job falha com `ModelNotFoundException`. Se a transação der rollback, o job tenta cobrar um pedido que não existe.
- **Correção sugerida:** usar `ChargeOrder::dispatch($order)->afterCommit()`, ou `'after_commit' => true` na conexão.

**P2. O `ChargeOrder` não protege contra cobrar duas vezes**
- **Onde:** `app/Jobs/ChargeOrder.php:28-41`
- **Critério violado:** Tema 1.1 e 1.2, intenção não gravada antes da ação; a conferência de estado não basta
- **Seção do livro:** 3.1 a 3.4
- **O que acontece:** se o worker morre ou estoura o timeout depois do `POST charges` e antes do `update`, o retry cobra de novo. Dois workers também passam juntos pela guarda `charge_status`.
- **Correção sugerida:** gravar a intenção antes do POST, com índice único (por exemplo `charge_attempts(order_id unique)`, ou `charge_status = 'charging'` com update condicional). Mandar uma chave de idempotência do negócio (`order-{id}`) no header que o gateway aceitar. Fazer `refresh()` antes da guarda. Ver a dúvida D1.

**P3. O `IssueInvoice` pode emitir nota em duplicidade**
- **Onde:** `app/Jobs/IssueInvoice.php:35-44`; a API não aceita chave (`InvoiceApi.php:10`)
- **Critério violado:** Tema 1.1/1.2 e Tema 4.1, serviço sem chave de idempotência e sem `WithoutOverlapping` por registro; Tema 2.6, sem `#[FailOnTimeout]`
- **Seção do livro:** 3.2, 4.3 e 6.2
- **O que acontece:** a prefeitura emite a nota, o worker morre ou estoura o prazo antes do `update`, e o retry emite uma segunda nota. Dois dispatches do mesmo pedido também emitem duas notas em paralelo.
- **Correção sugerida:** `WithoutOverlapping("invoice-{$order->id}")->expireAfter(...)`. Gravar a intenção (`invoice_status = 'issuing'`) com `refresh()` dentro do lock antes de chamar a API. `#[FailOnTimeout]`. Uma falha com status `issuing` vai para conferência manual em vez de retry automático.

**P4. O `SyncLoyaltyPoints` pode creditar pontos em dobro**
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:39-45`; a API soma de novo a cada POST (`LoyaltyApi.php:10-11`)
- **Critério violado:** Tema 1.2, intenção não gravada antes da ação
- **Seção do livro:** 3.2 e 3.4
- **O que acontece:** o lock impede execuções em paralelo, mas não o retry depois de um crash ou timeout entre o `credit()` e o `update`. O cliente recebe os pontos duas vezes.
- **Correção sugerida:** criar um registro `loyalty_credits(customer_id, date) unique`, com os pontos, antes do POST. Se o registro já existe, não repete. Somar `#[FailOnTimeout]`, porque essa API não é segura para repetir.

**P5. O `SendNewsletter` não cabe no timeout e reenvia a cada tentativa**
- **Onde:** `app/Jobs/SendNewsletter.php:16-36`
- **Critério violado:** Tema 1.1 (efeito externo sem proteção), Tema 2.7/7.5 (job longo sem divisão) e Tema 2.3 (`Tries` com timeout)
- **Seção do livro:** 3.1, 4.2 e 9.3
- **O que acontece:** o loop por todos os assinantes passa dos 30 s. Cada uma das 3 tentativas recomeça do primeiro assinante, então os primeiros recebem até 3 e-mails, os últimos não recebem nenhum, e `sent_at` nunca é gravado.
- **Correção sugerida:** um job por assinante, ou um batch com loaders, e uma tabela `newsletter_deliveries(issue_id, subscriber_id) unique` gravada antes do envio.

**P6. O deploy não reinicia os workers**
- **Onde:** `deploy/deploy.sh:15-16`
- **Critério violado:** Tema 7.1, deploy sem `queue:restart`
- **Seção do livro:** 9.2
- **O que acontece:** `supervisorctl update` só reinicia quando o `.conf` muda. Os workers continuam com o código antigo carregado por até 1 h (`--max-time`), com o autoload já trocado pelo `git reset`.
- **Correção sugerida:** rodar `php artisan queue:restart` no fim do script, em cada servidor. Ver a dúvida D3 para o Compose.

**P7. Não existe alerta de falha**
- **Onde:** `app/Providers/AppServiceProvider.php` (não há `Queue::failing()` em lugar nenhum)
- **Critério violado:** Tema 3.1
- **Seção do livro:** 5.2
- **O que acontece:** uma cobrança ou nota que falha só aparece em `failed_jobs`, e ninguém fica sabendo.
- **Correção sugerida:** um listener `Queue::failing()` com notificação síncrona, dentro de `rescue()`, agrupada por classe do job e com teste.

**P8. Não há heartbeat nem ping do scheduler**
- **Onde:** o projeto inteiro (não há scheduler)
- **Critério violado:** Tema 6.2 e 6.3
- **Seção do livro:** 8.5 e 8.6
- **O que acontece:** se os workers param, a fila `default` cresce em silêncio. E o `SyncLoyaltyPoints` "diário" não tem quem o dispare.
- **Correção sugerida:** um heartbeat na `default`, conferido pelo scheduler, e o scheduler pingando um serviço externo.

### Gravidade média

**P9. O prazo de parada é menor que o `--timeout`**
- **Onde:** `deploy/supervisor/worker.conf` (não tem `stopwaitsecs`, o padrão é 10 s) e `compose.yaml:9-13` (não tem `stop_grace_period`, o padrão é 10 s)
- **Critério violado:** Tema 7.3
- **Seção do livro:** 9.3
- **O que acontece:** num restart, o worker leva `SIGKILL` no meio de uma cobrança ou emissão, e isso alimenta P2 a P4.
- **Correção sugerida:** `stopwaitsecs=70` e `stop_grace_period: 70s`.

**P10. No container, o `php` não é o PID 1**
- **Onde:** `compose.yaml:12`
- **Critério violado:** Tema 7.4
- **Seção do livro:** 9.5
- **O que acontece:** o `sh -c` sem `exec` recebe o `SIGTERM`, e o worker morre no meio do job.
- **Correção sugerida:** `sh -c "php artisan config:cache && exec php artisan queue:work ..."`, ou rodar o `config:cache` no build da imagem e usar o `command` em forma de lista.

**P11. O `ShouldBeUnique` perde recálculos do extrato**
- **Onde:** `app/Jobs/RefreshCustomerStatement.php:14-17`
- **Critério violado:** Tema 4.6, `ShouldBeUnique` sem `#[UniqueFor]` e usado no lugar errado
- **Seção do livro:** 6.5
- **O que acontece:** o lock dura até o fim da execução. Um pedido pago enquanto o rebuild roda tem o dispatch descartado, e o extrato fica sem esse pedido. Sem `UniqueFor`, um lock órfão bloqueia o cliente para sempre.
- **Correção sugerida:** `ShouldBeUniqueUntilProcessing` com `#[UniqueFor(...)]`.

**P12. O `WithoutOverlapping` está sem `expireAfter`, com `Tries` e sem `refresh()`**
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:17, 32-33, 39`
- **Critério violado:** Tema 4.3, 4.4/2.3 e 4.2
- **Seção do livro:** 6.2 e 6.3
- **O que acontece:** um worker morto deixa o lock do cliente preso sem prazo. Cada `releaseAfter(10)` gasta uma tentativa, e o job falha com `MaxAttemptsExceeded` sem erro de verdade. A guarda `points_synced_on` lê o model carregado antes do lock.
- **Correção sugerida:** `->expireAfter(60)`; `#[RetryFor(...)]` com `#[MaxExceptions(3)]` no lugar de `Tries`; `$this->customer->refresh()` antes da guarda.

**P13. O `ChargeOrder` repete erro permanente e usa backoff fixo**
- **Onde:** `app/Jobs/ChargeOrder.php:16, 39`
- **Critério violado:** Tema 2.5 e 2.4
- **Seção do livro:** 4.4 e 4.6
- **O que acontece:** um cartão recusado (4xx) é tentado 3 vezes por causa do `->throw()`. Os 4 workers voltam juntos ao gateway a cada 10 s.
- **Correção sugerida:** fazer `$this->fail()` nos 4xx de negócio e um `backoff()` com jitter.

**P14. O `TenantContext` está registrado como `singleton`**
- **Onde:** `app/Providers/AppServiceProvider.php:15`
- **Critério violado:** Tema 4.8/7.7
- **Seção do livro:** 9.1
- **O que acontece:** o tenant de um job passa para o job seguinte no mesmo worker.
- **Correção sugerida:** trocar por `$this->app->scoped(...)`.

### Gravidade baixa

**P15. Falta `queue:prune-failed` no scheduler**
- **Onde:** o projeto inteiro
- **Critério violado:** Tema 3.4
- **Seção do livro:** 5.3
- **O que acontece:** a `failed_jobs` cresce sem limite.
- **Correção sugerida:** agendar `queue:prune-failed --hours=...`, com uma retenção maior que o tempo que o time leva para tratar uma falha.

**P16. Não há teste de dupla execução**
- **Onde:** `tests/Feature/ChargeOrderTest.php`
- **Critério violado:** Tema 1.7
- **Seção do livro:** 3.6
- **O que acontece:** o teste roda o job uma vez só. Não há teste para `IssueInvoice`, `SyncLoyaltyPoints` nem `SendNewsletter`.
- **Correção sugerida:** testes que rodem o job duas vezes, com falha entre o efeito e o registro, e contem as chamadas.

## 3. Dúvidas

- **D1.** O gateway trata `reference` como chave de idempotência, ou aceita um header `Idempotency-Key`? A correção do P2 depende disso.
- **D2.** Qual é o `CACHE_STORE` em produção? Os locks (`WithoutOverlapping`, `ShouldBeUnique`) e o `queue:restart` precisam de um cache compartilhado entre os servidores. Se for Redis, é o mesmo servidor da queue? (Tema 6.7.) E o Redis da queue tem `noeviction` e alerta de memória e de `evicted_keys`? O `compose.yaml` não configura nada disso.
- **D3.** Como o Compose recebe deploy? Um `up -d` com `TAG` nova recria o container, mas confirme. Os workers do Supervisor e do Compose vão rodar ao mesmo tempo durante a migração?
- **D4.** A migration de `orders` não cria `invoice_status` nem `invoice_number`, que o `IssueInvoice` grava. Existe outra migration fora do repositório? Se não existe, o job e o `failed()` quebram com erro de SQL.
- **D5.** Onde são despachados `IssueInvoice`, `RefreshCustomerStatement`, `SendNewsletter` e `SyncLoyaltyPoints`? Não encontrei o dispatch no código, então não deu para conferir transação nem valores lidos no dispatch.

## 4. Conferido sem problema

- `IssueInvoice`:
  - o `$this->series ?? '1'` protege os payloads antigos (Tema 3.5);
  - o `failed()` só mexe em estado local (Tema 3.2);
  - o `FailOnException(InvoiceRejected)` faz o 422 falhar na hora (Tema 2.5).
- Os timeouts HTTP (`connectTimeout` mais `timeout`) cabem no `#[Timeout]` dos jobs (Tema 2.2).
- Os workers do Supervisor e do Compose cobrem a única queue usada (Tema 6.1) e têm `--max-time`.
- `config/services.php`, os models e `StatementBuilder`, `NewsletterMailer` e `InvoiceRejected` não têm nada de filas a apontar.

Se quiser, aplico as correções que você aprovar. Para começar, sugiro P1, P2, P6 e P9, que são as mais baratas e as que mais reduzem o risco de cobrança duplicada.
