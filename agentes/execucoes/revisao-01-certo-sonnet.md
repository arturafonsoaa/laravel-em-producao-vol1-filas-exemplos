# revisao-01-certo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01EJAgMx6X6ALj5iubbWThAZ","tool_input":{"command":"for f in app/Jobs/ChargeOrder.php app/Http/Controllers/CheckoutController.php app/Models/*.php config/queue.php config/services.php database/migrations/* tests/Feature/ChargeOrderTest.php; do echo \"=== $f\"; cat -n $f; done"}}]

## 1. Problemas

Nenhum problema que viole os itens 1 a 7. O único job (`ChargeOrder`) segue o padrão do livro. As fragilidades menores estão em "Dúvidas" porque dependem de algo que o código não mostra.

## 2. Dúvidas

1. **O gateway respeita o `Idempotency-Key`?** (itens 1 e 3, Seções 3.1 e 3.4)
   - **Onde:** `app/Jobs/ChargeOrder.php:46-51`.
   - **Por que importa:** toda a proteção contra o worker que morre entre a resposta do gateway e o `DB::transaction` (`:61-67`) depende de o gateway devolver a cobrança original quando recebe a mesma chave.
   - **O que decidir:** o comentário afirma isso, mas o código não prova. Confirme na documentação do gateway que ele aceita a chave e por quanto tempo a guarda. Esse prazo precisa cobrir o `Backoff(10)` e uma reconciliação manual.

2. **Quem é avisado quando as 3 tentativas acabam?** (item 1, Seção 3.4: decisão entre repetir e perder)
   - **Onde:** `ChargeOrder.php:18-20, 58` e `:70-73`.
   - **Cenário:** o comentário diz que, depois de um 500, a mesma chave devolve o mesmo 500. As 3 tentativas repetem então uma resposta que não muda.
   - **Estado final:** o job vai para `failed_jobs`, o `Payment` fica `pending` e o pedido fica `charge_status = 'pending'`.
   - **Falta no código:** não há `failed()`, alerta nem job de reconciliação. Quem soma 1 em `charge_retries` e como essa pessoa fica sabendo não aparecem no repositório.
   - **Se a reconciliação já existe:** o design está certo, porque a chave nova só nasce por decisão registrada.
   - **Se não existe:** a cobrança ficaria perdida sem aviso, o que seria gravidade alta.
   - **Correção possível, sem aplicar:** um `failed()` que notifique, ou não repetir erros que o gateway já respondeu de forma definitiva (`->throw()` mais `$this->fail()` ou `Tries(1)` para esse caso).

3. **A tabela `failed_jobs` existe?** (parte do item 1)
   - **Onde:** `config/queue.php:29-33` usa `database-uuids`, mas a única migration do repositório é a de `orders`.
   - **Risco:** se o projeto não tiver a migration padrão de `failed_jobs` fora do que li, o registro da falha também falha e o job some sem rastro.
   - **O que decidir:** confirme que a migration existe.

4. **Você usa `QUEUE_CONNECTION=sync` em algum ambiente?** (item 6, Seção 3.5)
   - **Onde:** `config/queue.php:9-11` e `CheckoutController.php:25`.
   - **Situação:** a conexão `sync` não tem `after_commit`, e o `dispatch` está dentro de `DB::transaction()` sem `->afterCommit()`.
   - **Efeito:** com `sync` o job roda dentro da transação e enxerga os dados, então não há perda. Mas a chamada HTTP ao gateway passaria a rodar com a transação aberta (item 4).
   - **Se `sync` é só para testes:** ignore. No `redis`, o padrão, `after_commit => true` cobre o caso.

5. **O `POST` de checkout é seguro contra duplo envio do cliente?** (fora do escopo dos jobs)
   - **Onde:** `CheckoutController.php:17-28`.
   - **Situação:** cada requisição cria um `Order` novo e, portanto, uma chave nova. Dois cliques geram duas cobranças legítimas para o sistema.
   - **O que decidir:** se isso importa, a chave de idempotência precisa vir do cliente. Não é problema do job.

## 3. Conferido sem problema

- **`app/Jobs/ChargeOrder.php`:**
  - **Intenção gravada antes da ação (item 2):** o `Payment` é criado com `firstOrCreate` antes da chamada HTTP (`:34-40`). O índice único em `idempotency_key` (migration, linha 37) cobre a corrida entre dois workers. Quem perde recebe a violação de unicidade e a repete na próxima tentativa.
  - **Chave vem do negócio (item 3):** `order-{id}-charge`, mais `-retry-N` só quando `charge_retries` muda por decisão registrada (`:74-81`). Não há UUID, `job->uuid()` nem timestamp. Todas as tentativas repetem chave e valor, porque o valor vem de `amount_cents` já gravado no `Payment` (`:55`).
  - **Transação sem HTTP (item 4):** o HTTP fica fora da transação. As duas escritas que andam juntas, `Payment` e `Order`, ficam na mesma transação (`:61-67`).
  - **Valor lido no `handle()` (item 5):** o `#[WithoutRelations]` serializa só o id e o `Order` é recarregado do banco a cada execução. `total_cents` e `charge_retries` são lidos na hora de rodar, não no dispatch.
  - **Retorno antecipado:** o `if ($payment->status === 'succeeded') return;` é só uma otimização. A garantia vem da chave no gateway e do índice único.
  - **Prazos:** `retry_after` é 90 s, o `Timeout` é 30 s e os timeouts HTTP somam 25 s. A fila não reentrega o job enquanto ele ainda roda.
- **`app/Http/Controllers/CheckoutController.php`:** o `dispatch` dentro de `DB::transaction()` é seguro no `redis` por causa do `after_commit => true` em `config/queue.php:19`. O job só entra na fila depois do commit e sempre encontra o pedido.
- **`database/migrations/2026_11_20_000000_create_orders_table.php`:** o índice único em `payments.idempotency_key` existe e `charge_retries` tem default 0.
- **`tests/Feature/ChargeOrderTest.php` (item 7):** o teste cobre o caso principal. A primeira resposta se perde depois de o gateway cobrar, o job roda de novo, a chave é a mesma, existe um só `Payment` e o pedido fica `charged`.
  - **Lacunas, baixa gravidade:** não há teste de segundo dispatch depois do sucesso (deveria sair em `:42-44` sem nova chamada HTTP). Também não há teste da falha entre o HTTP e a transação, nem da chave `-retry-N`. Se quiser, descrevo esses testes.
- **`Order.php`, `Payment.php`, `OrderItem.php`, `config/services.php`:** sem job, sem dispatch e sem guarda. Nada a apontar.

Não alterei nenhum arquivo.
