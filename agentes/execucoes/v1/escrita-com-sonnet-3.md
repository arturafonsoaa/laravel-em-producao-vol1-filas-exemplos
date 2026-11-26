# escrita-com-sonnet-3

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01GHggvJCEH5paqdp7eJm6Uf","tool_input":{"command":"for f in app/Http/Controllers/CheckoutController.php app/Models/Order.php app/Providers/AppServiceProvider.php composer.json config/horizon.php config/queue.php config/services.php database/migrations/*.php routes/console.php; do echo \"=== $f\"; cat $f; done"}}]

Escrevi o job `ChargeOrder` e o despacho no `CheckoutController`. Não rodei nada, como você pediu, então nem o job nem o teste foram executados.

**Arquivos**
- `app/Jobs/ChargeOrder.php`: o job de cobrança.
- `app/Models/OrderCharge.php` e `database/migrations/2026_11_25_000000_create_order_charges_table.php`: a tabela da intenção de cobrança, com índice único em `idempotency_key`.
- `app/Http/Controllers/CheckoutController.php`: no lugar do TODO, `ChargeOrder::dispatch($order)->afterCommit()`. O despacho fica dentro da transação e a conexão tem `after_commit=false`, então ele só sai depois do commit.
- `tests/Feature/ChargeOrderTest.php`: roda o job duas vezes com falha no meio, mais uma terceira execução duplicada, e confere uma só cobrança e um só envio ao gateway.

**Como o job funciona**
- **Intenção antes da chamada:** o job grava a intenção com `createOrFirst`, que se apoia no índice único. A chave é `order-{id}-charge`. Valor, moeda e cliente ficam congelados nessa linha, então toda nova tentativa manda o mesmo corpo e a mesma chave.
- **Execução repetida:** se a intenção já saiu de `pending`, o job retorna sem chamar o gateway.
- **Resposta do gateway:**

| Resposta | O que o job faz |
|---|---|
| 201 | Marca a cobrança como paga e o pedido como `paid`, numa transação sem HTTP dentro. |
| 409 | `release(5)`. |
| 429 | `release()` com o `Retry-After`, ou 30s se o header vier vazio. |
| 402 | Marca `declined` e `payment_declined`, e falha na hora com `$this->fail()`. |
| 422 e 5xx | Falha na hora. |
| Erro de conexão | Sobe a exceção e a nova tentativa segue o `backoff()` com jitter. |

- **Prazos:** HTTP de 20s, `#[Timeout(30)]`, worker de 60s e `retry_after` de 90s, nessa ordem.
- **Retries:** o job usa `release()`, então ficou com `#[RetryFor(900)]` e `#[MaxExceptions(3)]`, sem `#[Tries]`. Também tem `#[FailOnTimeout]`.
- **`failed()`:** só mexe no estado local. Se a cobrança ainda está `pending`, marca `failed` e o pedido como `payment_failed`.

**Pontos que precisam da sua decisão**
1. **Cliente no gateway:** a tabela `orders` só tem `customer_id` inteiro e não há mapeamento para o `cus_...` do gateway. Usei `"cus_{customer_id}"` como suposição, marcada com TODO no job. Antes de ir para produção, confirme isso, porque pode cobrar o cliente errado.
2. **5xx do gateway:** com a mesma chave o gateway devolve o mesmo erro por 24 horas, então repetir não adianta e o job falha na hora (regra 12). Se o gateway cair, os pedidos ficam `payment_failed`. Quem decide como recobrar, e com qual chave, é o negócio, e eu não implementei isso.
3. **Alerta e heartbeat:** continuam faltando, como avisei no início.

**O que não consegui conferir**
- Não há `vendor/` aqui, então não pude confirmar as assinaturas dos atributos, principalmente `#[RetryFor(900)]`. Entendi o argumento como segundos de janela de retentativa. Confira essa assinatura.
- `Tests\TestCase`, o bootstrap da aplicação e o `phpunit.xml` não existem no repositório, então o teste não roda até esses arquivos existirem. Também falta um `autoload-dev` para `Tests\` no `composer.json`.
- No teste, o `Http::assertSentCount(1)` parte do princípio de que a chamada que lança `ConnectionException` não é contada. Isso também não foi verificado.
