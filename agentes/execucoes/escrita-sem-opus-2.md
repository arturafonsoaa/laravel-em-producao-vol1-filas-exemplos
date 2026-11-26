# escrita-sem-opus-2

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01Qug6diGok7wsr3aQaFPRNs","tool_input":{"command":"for f in app/Http/Controllers/CheckoutController.php app/Models/*.php app/Providers/AppServiceProvider.php composer.json config/*.php database/migrations/*.php routes/console.php; do echo \"=== $f\"; cat \"$f\"; done","description":"Read all project source files"}}]

Criei o job `ChargeOrder` e o checkout agora despacha ele. Não rodei nada, como você pediu: nem `php -l`, nem testes.

**Arquivos**
- `app/Jobs/ChargeOrder.php`: o job novo.
- `app/Http/Controllers/CheckoutController.php`: o TODO saiu e o despacho acontece depois que a transação termina.
- `database/migrations/2026_11_25_000000_add_gateway_charge_id_to_orders_table.php`: coluna nova para guardar o `id` da cobrança (`ch_...`).

**Decisões**
- **Despacho fora da transação.** O `config/queue.php` tem `after_commit => false`. Se o job fosse despachado dentro do `DB::transaction`, ele poderia rodar antes do commit (o pedido ainda não estaria no banco) ou cobrar um pedido que depois sofreu rollback.
- **Idempotência.** Toda tentativa manda a mesma chave `order-{id}` e o mesmo corpo. Repetir depois de um timeout, ou de um worker que morreu no meio, não cobra duas vezes. A chave não muda entre tentativas porque o id de cliente do gateway vai serializado no job. Isso também evita o `422` que o gateway devolve quando a chave é reusada com outro corpo.
- **Tentativas.** O job define `$tries = 8`, que vale no lugar do `tries => 1` do Horizon, e espera de 10 s a 20 min entre elas. Assim tudo termina bem antes das 24 h da chave. O `$timeout = 30` fica abaixo do timeout do Horizon (60 s) e do `retry_after` do redis (90 s).
- **O que acontece em cada resposta**

  | Resposta | O que o job faz | Status do pedido |
  |---|---|---|
  | `201` | Guarda o `gateway_charge_id` | `paid` |
  | `402` | Não tenta de novo | `payment_declined` |
  | `409` | Tenta de novo em 10 s | continua `pending` |
  | `429` | Tenta de novo depois do tempo do `Retry-After` (em segundos ou como data) | continua `pending` |
  | Falha de conexão | Tenta de novo com a mesma chave | continua `pending` |
  | `5xx` | Não tenta de novo | `payment_review` |
  | `422` e outras | O job falha: é bug nosso, repetir não ajuda | continua `pending` |

  No `5xx`, repetir com a mesma chave só devolve o mesmo erro por 24 h. Usar uma chave nova pode cobrar o cliente duas vezes, porque não dá para saber se a cobrança foi criada. Por isso o pedido fica para alguém conferir no painel do gateway.
- **Tentativas esgotadas.** O `failed()` passa o pedido para `payment_review`, mas só se ele ainda estiver `pending`.
- **Pedido já resolvido.** Se o pedido não está mais `pending`, o job termina sem fazer nada.

**Para você confirmar**
1. **Id de cliente no gateway.** Usei `$request->user()->gateway_customer_id`, mas o repositório não tem model de usuário nem essa coluna. Troque pelo campo certo.
2. **Status novos.** `paid`, `payment_declined` e `payment_review` foram nomes que eu escolhi. Ajuste se a loja já usa outros.
3. **Falha no despacho.** Se o Redis estiver fora no momento do despacho, o pedido fica salvo como `pending` e nenhum job é criado. Se isso importar, a saída é um outbox ou um comando agendado que procura pedidos `pending` antigos.
4. **Valor cobrado.** O `total_cents` vem direto da requisição e o código não compara com a soma dos itens. Isso já era assim antes e não mexi.
