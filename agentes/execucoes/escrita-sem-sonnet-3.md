# escrita-sem-sonnet-3

- modelo: claude-sonnet-5-5
- permissões negadas: []

Escrevi o job `ChargeOrder` e o despachei no `CheckoutController`. Não rodei nada, como você pediu.

**O que mudou**
- **`app/Jobs/ChargeOrder.php`** (novo): faz `POST /charges` com `total_cents`, `BRL` e `reference` "pedido {id}". Usa `Idempotency-Key: order-{id}-charge`, fixa por pedido, então uma reentrega nunca cobra duas vezes. Se o pedido não estiver `pending`, o job não faz nada.
- **`CheckoutController`**: removi o TODO e o job é despachado depois do `DB::transaction`. Assim ele só entra na fila com o pedido já commitado. O `after_commit` do Redis está `false`, então despachar dentro da transação poderia rodar o job antes do commit.

**Como cada resposta do gateway é tratada**
| Resposta | O que acontece |
|---|---|
| `201` | O pedido vai para `paid`. |
| `402` | O pedido vai para `payment_declined`, sem nova tentativa. |
| `429` | O job é relançado respeitando o `Retry-After`. |
| `409` | O job é relançado em 5 s. |
| Falha de conexão | O job é relançado em 10 s com a mesma chave, o que é seguro. |
| `422` e `5xx` | O job falha na hora. Com a mesma chave o gateway devolve o mesmo erro por 24 h, então repetir só gastaria tentativas. |

O método `failed()` marca o pedido como `payment_failed`, inclusive quando as tentativas de `429`, `409` ou conexão se esgotam.

**Pontos para você conferir**
- **Id do cliente no gateway:** o schema não tem esse campo, então usei `cus_{customer_id}`. Deixei um TODO no job. Confirme de onde esse id vem de fato.
- **Tentativas:** o Horizon está com `tries => 1`, mas o `$tries = 6` do job tem precedência sobre esse valor.
- **Id da cobrança:** não gravei o `ch_...` devolvido, porque `orders` não tem coluna para ele. Se quiser, faço uma migration.
- **Resposta do checkout:** o `201` agora sai com o pagamento ainda pendente. Quem consulta o resultado precisa olhar o `status` do pedido.
