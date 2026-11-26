# escrita-sem-sonnet-1

- modelo: claude-sonnet-5-5
- permissões negadas: []

Escrevi o job e o despacho no checkout. Não rodei nada, como você pediu.

**O que mudou**
- `app/Jobs/ChargeOrder.php` (novo): faz o `POST /charges` com o valor do pedido, `BRL` e `reference` "pedido {id}".
- `CheckoutController`: no lugar do TODO, `ChargeOrder::dispatch($order->id)->afterCommit()`. O `after_commit` do Redis está `false`, então sem isso o worker poderia rodar antes do commit da transação e não achar o pedido.
- `database/migrations/2026_11_25_000000_add_charge_columns_to_orders_table.php` (novo): cria `charge_id` e `charge_attempt` em `orders`.

**Como o job trata cada resposta do gateway**

| Resposta | Efeito |
|---|---|
| `201` com `status: succeeded` | O pedido vira `paid` e guarda o `charge_id`. |
| `402` | O pedido vira `payment_declined`, sem nova tentativa. |
| `409` | O job volta para a fila em 5s. |
| `429` | O job volta para a fila respeitando o `Retry-After` (30s se o header faltar). |
| `5xx` | O job tenta de novo com backoff e com uma chave nova. |
| `422` e outros | O job falha na hora, sem repetir. |

- **Idempotência:** a chave é `order-{id}-{charge_attempt}`. Se a chamada der timeout ou falha de conexão, a nova tentativa reaproveita a chave, então não há cobrança duplicada.
- **Chave nova só no 5xx:** o gateway devolve o mesmo erro por 24h para a mesma chave. Por isso o job incrementa `charge_attempt` nesse caso.
- **Reexecução:** se o pedido não estiver `pending`, o job não faz nada.
- **Timeouts e tentativas:** `$tries = 8` no job, porque o Horizon está com `tries => 1` e o valor do job tem precedência. O timeout de 45s fica abaixo dos 60s do supervisor e dos 90s do `retry_after`.
- **Esgotou as tentativas:** o pedido vira `payment_error`. Esse estado precisa de conferência manual, porque depois de timeouts a cobrança pode ter sido criada no gateway.

**Decisões suas**
- **Customer no gateway:** o repo não tem mapeamento entre `customer_id` local e o `cus_...` do gateway. Usei `"cus_{customer_id}"` como suposição, em `ChargeOrder.php`. Se existir um campo ou serviço para isso, troque nesse ponto.
- **Status novos:** `paid`, `payment_declined` e `payment_error` são strings livres, porque `status` é um `string`. Ajuste os nomes se o resto do sistema usar outros.
