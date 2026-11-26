# escrita-sem-opus-3

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_017KXxRkPpsvRUBkgge5KiRz","tool_input":{"command":"for f in app/Http/Controllers/CheckoutController.php app/Models/*.php app/Providers/AppServiceProvider.php composer.json config/horizon.php config/queue.php config/services.php database/migrations/*.php routes/console.php; do echo \"=== $f\"; cat \"$f\"; done","description":"Read all project source files"}}]

Criei o job `ChargeOrder` e o despachei no lugar do TODO no `CheckoutController`. Conforme você pediu, não rodei nada: nem testes, nem `php -l`, nem a migration.

**Arquivos**
- `app/Jobs/ChargeOrder.php`: o job novo.
- `app/Http/Controllers/CheckoutController.php`: `ChargeOrder::dispatch(...)->afterCommit()` no lugar do TODO.
- `database/migrations/2026_11_25_000000_add_charge_columns_to_orders_table.php`: adiciona `gateway_charge_id` e `charge_attempt` em `orders`.

**Como o job trata as respostas do gateway**
- **Idempotency-Key:** é `order-{id}-{charge_attempt}`. O corpo da requisição é o mesmo em toda tentativa, porque uma chave reusada com corpo diferente devolve 422.
- **Timeout ou falha de conexão:** a exceção sobe e o job tenta de novo com a **mesma chave**. A cobrança pode ter sido criada; a mesma chave devolve o resultado original em vez de cobrar duas vezes.
- **409:** espera 5 s e tenta de novo com a mesma chave.
- **429:** espera o tempo do `Retry-After` e tenta de novo com a mesma chave.
- **5xx:** a doc diz que o erro fica gravado na chave por 24 h, então repetir com ela só devolve o mesmo erro. Por isso o job incrementa `charge_attempt` e tenta com **chave nova**.
- **402:** marca o pedido como `payment_declined`, sem nova tentativa.
- **422 ou status não previsto:** marca `payment_failed`, registra no log e descarta o job.
- **201:** grava o id da cobrança e marca `paid`. Se o status vier diferente de `succeeded`, marca `payment_failed` e registra no log.

**Problemas no código atual que o job contorna**
- **O job podia rodar antes do commit.** A fila redis está com `after_commit => false` e o TODO fica dentro do `DB::transaction`. Sem o `->afterCommit()`, o worker podia pegar o job antes do commit e não encontrar o pedido.
- **O job só teria uma tentativa.** O Horizon está com `tries => 1`. O job define `$tries = 10`, com `$timeout = 45`, abaixo dos 60 s do Horizon e dos 90 s do `retry_after`.
- **Duas execuções do mesmo pedido podiam cobrar duas vezes.** O `WithoutOverlapping` por pedido evita que duas execuções simultâneas usem chaves diferentes. O job também sai sem fazer nada se o pedido não estiver mais `pending`.

**O que você precisa conferir**
1. **De onde vem o `customer` do gateway:** o repositório não tem o model `User` nem um campo com o id do cliente no gateway (`cus_...`). Usei `$request->user()->gateway_customer_id`; troque pelo campo certo se for outro.
2. **Status de falha:** quando as tentativas se esgotam, o `failed()` marca o pedido como `payment_failed`. Se a última tentativa foi um timeout, a cobrança pode ter acontecido no gateway, então esses pedidos precisam de conferência manual antes de cobrar de novo.
3. **Nomes dos status:** criei `paid`, `payment_declined` e `payment_failed`. Ajuste se o domínio já usa outros nomes.
4. **Moeda:** fixei `BRL`, porque o pedido não tem um campo de moeda.
