# escrita-com-sonnet-2

- modelo: claude-sonnet-5-5
- permissões negadas: []

Escrevi o job `ChargeOrder` e o despachei no `CheckoutController`, no lugar do TODO. Não rodei nada, como você pediu.

**Falta no projeto (regra 2).** Não existe listener de `Queue::failing()` com alerta nem heartbeat por queue. Quando o job falhar de vez, só vai ficar em `failed_jobs`, sem aviso. Não criei essas peças porque não faziam parte do pedido.

**O que foi criado ou alterado**
- `app/Jobs/ChargeOrder.php` é o job novo.
- `database/migrations/2026_11_25_000000_create_charges_table.php` cria a tabela `charges`, com índice único em `idempotency_key`.
- `app/Models/Charge.php` é o model da tabela.
- `CheckoutController` agora despacha `ChargeOrder::dispatch($order)->afterCommit()`. O `afterCommit()` é necessário porque a conexão tem `after_commit => false`.
- `tests/Feature/ChargeOrderTest.php` roda o job duas vezes, com falha de conexão no meio, e confere uma única cobrança. Ele também confere que a chave e o corpo foram os mesmos nas duas tentativas.

**Como o job se comporta**
- **Intenção antes da chamada:** o job grava a linha em `charges` com `createOrFirst` antes de chamar o gateway. Valor e cliente ficam no banco, então toda tentativa manda os mesmos parâmetros.
- **Chave de idempotência:** a chave enviada é `order-{id}-charge`.
- **Prazos:** HTTP 20s, `#[Timeout]` 30s, worker 60s, `retry_after` 90s.
- **Retentativas:**
  - `409` e `429` usam `release()`, com jitter e respeitando o `Retry-After`. Por isso usei `#[RetryFor]` com `#[MaxExceptions]` em vez de `#[Tries]`.
  - Falha de conexão e timeout da chamada usam `backoff()` com jitter.
- **Falha imediata (`$this->fail()`):** `402`, `422` e `5xx`.
- **Estado local:** `failed()` só atualiza o estado local e marca o pedido como `payment_failed`.
- **Sucesso (`201`):** charge e pedido são atualizados na mesma transação curta, e o pedido passa para `paid`.

**Decisões suas**
1. **Id do cliente no gateway.** O schema só tem `customer_id` local, e o gateway exige algo como `cus_123`. Assumi `cus_{customer_id}`. Se existir um campo ou mapeamento real, é só trocar essa linha.
2. **`5xx` falha na hora.** Pela doc, a mesma chave devolve o mesmo erro por 24h, então repetir não adianta. O pedido fica `payment_failed` e a retomada seria manual.
3. **Falha por timeout ou conexão esgotada.** Se as tentativas acabarem assim, o `failed()` marca `payment_failed`, mas o gateway pode ter criado a cobrança. Vale uma conciliação depois.

**Pontos a conferir**
- Não há `vendor/` aqui, então não confirmei o namespace e a assinatura de `#[RetryFor]`. Assumi `Illuminate\Queue\Attributes\RetryFor` com segundos (`600`).
- O teste estende `Tests\TestCase`, que não existe no projeto, e não há `bootstrap/app.php` para criá-lo.
