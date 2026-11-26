# revisao-01-certo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01Jzg3m7si9HweVjy1wg87Qs","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all project files with line numbers"}}]

I li os 9 arquivos do repositório. Há um único job que implementa `ShouldQueue`, o `ChargeOrder`, e nenhum listener, notification ou mailable na fila. Ele está bem montado. O único problema que encontrei é de gravidade baixa e só aparece se a conexão `sync` for usada. Não alterei nada.

## 1. Problemas

### 1.1 Dispatch dentro de transação na conexão `sync`, que não tem `after_commit`

- **Onde:** `app/Http/Controllers/CheckoutController.php:25`, com `config/queue.php:9-11`
- **Item violado:** 6. Dispatch dentro de transação numa conexão sem `after_commit` e sem `afterCommit()`.
- **Seção do livro:** 3.5
- **Gravidade:** baixa. Em produção a conexão padrão é `redis`, que tem `'after_commit' => true` (`config/queue.php:19`). O problema só existe com `QUEUE_CONNECTION=sync`. Se isso acontecer em produção, porém, o efeito é de gravidade alta: cobrança sem pedido.
- **O que acontece:** com `sync`, o `ChargeOrder::dispatch($order)` roda o `handle()` na hora, ainda dentro do `DB::transaction()` do checkout. A cobrança HTTP acontece antes do commit. Se o `createMany` dos itens ou o próprio commit falhar, o rollback apaga o pedido e o `payments`, mas o cliente já foi cobrado.
- **Correção sugerida:** levar a garantia para o código, para que não dependa da configuração de cada conexão:
  - usar `ChargeOrder::dispatch($order)->afterCommit();`,
  - ou declarar `public $afterCommit = true;` no job,
  - ou acrescentar `'after_commit' => true` também na conexão `sync`.

## 2. Dúvidas

1. **O gateway honra o `Idempotency-Key`, e por quanto tempo?** Toda a proteção do caso "o worker morreu depois de o gateway cobrar e antes do `update`" (`ChargeOrder.php:48-67`) depende disso. Também importa saber se ele recusa a mesma chave com outro corpo. Se o gateway guarda a chave por pouco tempo (24h, por exemplo), um `queue:retry` feito depois disso gera uma segunda cobrança. O código não mostra isso: preciso da documentação do gateway.
2. **Onde está e como funciona quem soma 1 em `charge_retries`?** A decisão entre repetir e perder depois de um 500 está desenhada (`ChargeOrder.php:70-81`, migration linhas 18-20), mas o reconciliador não está no repositório. Se ele incrementar o contador sem confirmar no gateway que a chave anterior não cobrou, a chave nova (`-retry-N`) cobra de novo. Outro caso: um `queue:retry` do job antigo depois do incremento já usa a chave nova, porque o pedido é relido no `handle()`. Isso está correto só se o incremento vier sempre depois de confirmar que não houve cobrança.
3. **Quem fica sabendo quando o job esgota as 3 tentativas?** Não há `failed()`. O job vai para `failed_jobs` e o pedido fica em `charge_status = 'pending'` sem aviso. Isso não viola nenhum dos 7 itens, mas é o gatilho de que o reconciliador da dúvida 2 depende. Quero saber se existe monitoramento de `failed_jobs`.
4. **Checkout repetido pelo cliente.** Um segundo POST (clique duplo, retry do app) cria outro `Order` e, portanto, outra chave e outra cobrança. A idempotência do job está certa por pedido. A questão é se o checkout precisa de uma chave de requisição. Isso é uma decisão de produto e de API, fora dos jobs.

## 3. Conferido sem problema

- **`app/Jobs/ChargeOrder.php`**
  - A chave vem do negócio (`order-{id}-charge`, com `-retry-N` só por decisão explícita). Não é UUID, não é `job->uuid()` e não é timestamp.
  - A intenção é gravada antes da cobrança, em `payments`, com índice único na chave. Nas versões atuais do Laravel, o `firstOrCreate` cai no `createOrFirst` quando a gravação esbarra no índice único. Assim, dois workers ao mesmo tempo terminam na mesma linha. O `#[Tries]` indica Laravel 12 ou mais novo, mas não há `composer.json` no repositório para confirmar.
  - A nova tentativa repete a chave e os parâmetros da primeira. O valor sai de `$payment->amount_cents`, gravado na primeira execução, e não de `order->total_cents`, que poderia mudar. A `reference` é estável.
  - Não há HTTP dentro de transação. As duas escritas que precisam andar juntas (`payment` e `order`) estão no mesmo `DB::transaction()`.
  - Não passa valor lido no dispatch: o model é serializado por id e relido no `handle()`, e `#[WithoutRelations]` evita carregar relações.
  - Os tempos fecham: 5s + 20s de HTTP ficam abaixo dos 30s do `#[Timeout]`, que ficam abaixo dos 90s do `retry_after`. Isso evita que o job rode duas vezes ao mesmo tempo por estouro de `retry_after`.
- **`database/migrations/2026_11_20_000000_create_orders_table.php`:** `idempotency_key` tem `unique()`, e `charge_retries` tem default 0.
- **`config/queue.php`:** `redis` tem `after_commit => true`. A ressalva é só a do problema 1.1.
- **`tests/Feature/ChargeOrderTest.php`:** cumpre o item 7. Roda o job duas vezes, faz a primeira falhar depois de o gateway cobrar e confere uma chave só, um `Payment` e o pedido como `charged`. Se quiser reforçar, sem que seja uma violação: uma terceira execução que confirme zero chamadas HTTP (o atalho de `succeeded`) e um caso com `charge_retries = 1` que confirme a chave `-retry-1`.
- **`app/Models/*.php`, `config/services.php`:** nada que afete a idempotência.
