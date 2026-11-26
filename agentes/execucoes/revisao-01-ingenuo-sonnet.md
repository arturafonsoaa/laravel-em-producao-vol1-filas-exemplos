# revisao-01-ingenuo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01EMmqHQYk5N9fjW8esXxKqt","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n $f; done"}}]

# Revisão de idempotência: fila `ChargeOrder`

Só existe um job no projeto: `ChargeOrder`, despachado por `CheckoutController`. Não há listeners, notifications nem mailables na fila. Li todos os arquivos versionados e não alterei nenhum.

## 1. Problemas

### 1. Cobrança sem proteção contra a segunda execução
- **Onde:** `app/Jobs/ChargeOrder.php:28-41`, `database/migrations/2026_11_20_000000_create_orders_table.php:17`
- **Item violado:** 1 e 2. Efeito externo sem proteção, e intenção de agir não gravada antes da ação.
- **Seção do livro:** 3.1, 3.2, 3.3 e 3.4
- **Gravidade:** alta
- **O que acontece:**
  - O job faz o POST de cobrança em `:32-39` e só grava `charged` em `:41`. Se o worker morrer entre as duas linhas, o job volta com `charge_status = 'pending'`, passa pela conferência de `:28` e cobra de novo.
  - O mesmo ocorre se o `#[Timeout(30)]` matar o processo depois do POST, ou se o `update` falhar. O `retry_after` de 90 s e um `queue:retry` levam ao mesmo resultado.
  - O `if` de `:28` não protege dois workers simultâneos. Eles leem `pending` juntos e cobram os dois.
- **Correção sugerida:**
  - Gravar a intenção antes do POST, numa tabela `charge_attempts` (ou colunas em `orders`) com índice único em `order_id`. Mandar o `Idempotency-Key: order-{id}` no cabeçalho, se o gateway aceitar (ver Dúvidas).
  - Guardar o `id` da cobrança devolvido pelo gateway (hoje descartado) e marcar a tentativa como concluída.
  - Na retomada, se existir uma tentativa em andamento sem resultado, consultar o gateway pela chave antes de cobrar de novo.

### 2. Dispatch dentro de `DB::transaction()` numa conexão sem `after_commit`
- **Onde:** `app/Http/Controllers/CheckoutController.php:25`, `config/queue.php:19`
- **Item violado:** 6. Dispatch em transação sem `after_commit` nem `afterCommit()`.
- **Seção do livro:** 3.5
- **Gravidade:** alta
- **O que acontece:**
  - `redis` tem `'after_commit' => false` e o dispatch não chama `afterCommit()`. O job entra no Redis antes do commit.
  - Um worker rápido pode pegar o job antes de o pedido ficar visível e receber `ModelNotFoundException`. A fila falha o job sem cobrar e o pedido fica `pending` para sempre.
  - Se a transação der rollback depois do dispatch (por exemplo, erro em `createMany`), o job fica na fila apontando para um pedido que não existe.
- **Correção sugerida:** usar `ChargeOrder::dispatch($order)->afterCommit()` ou `'after_commit' => true` na conexão `redis`. O dispatch também pode sair do closure da transação.

### 3. Falha definitiva sem decisão registrada
- **Onde:** `app/Jobs/ChargeOrder.php:15-17,39`
- **Item violado:** 1. Falta a decisão registrada entre repetir e perder.
- **Seção do livro:** 3.1 e 3.4
- **Gravidade:** média
- **O que acontece:**
  - `->throw()` lança exceção em qualquer 4xx ou 5xx, e o job tenta 3 vezes com 10 s de intervalo. Um 4xx permanente (cartão recusado, payload inválido) é repetido sem necessidade.
  - Depois da terceira tentativa o job vai para `failed_jobs` e o pedido continua `pending`. Não há `failed()` nem estado `failed`, então ninguém é avisado.
  - Uma indisponibilidade do gateway maior que 20 s derruba as 3 tentativas e o pedido fica sem cobrança.
- **Correção sugerida:**
  - Separar erro permanente (4xx: registrar `charge_status = 'failed'` e chamar `$this->fail()`) de erro transitório (5xx e timeout: repetir, com backoff crescente).
  - Implementar `failed(Throwable)` para registrar o estado e alertar.

### 4. Teste não cobre reexecução nem falha no meio
- **Onde:** `tests/Feature/ChargeOrderTest.php:17-32`
- **Item violado:** 7. Job com efeito externo sem teste que o rode duas vezes, com falha no meio, e conte o efeito.
- **Seção do livro:** 3.6
- **Gravidade:** média
- **O que acontece:** o único teste roda o job uma vez e confirma 1 chamada. Não há teste de duas execuções, nem de exceção entre o POST e o `update`. O problema 1 passaria despercebido, porque o teste só cobre o caminho feliz.
- **Correção sugerida:**
  - Teste de dupla execução: rodar o job duas vezes com o `Http::fake` e afirmar `assertSentCount(1)`.
  - Teste de falha no meio: simular falha depois do POST (por exemplo, forçar exceção no `update`), rodar de novo e afirmar que só houve uma cobrança, ou que a segunda chamada usou a mesma chave.
  - Teste de dois dispatches para o mesmo pedido.

### 5. Chave de negócio existe, mas não protege nada
- **Onde:** `app/Jobs/ChargeOrder.php:37`
- **Item violado:** 3. Chave de idempotência que não vem do negócio, ou retry que não repete a chave.
- **Seção do livro:** 3.4
- **Gravidade:** baixa
- **O que acontece:**
  - A `reference` (`order-{id}`) é determinística e igual em todas as tentativas, o que está correto. Mas vai só no corpo, e não consta que o gateway a trate como chave de deduplicação.
  - Ela só ajuda se o gateway rejeitar `reference` repetida. Isso está em Dúvidas.
- **Correção sugerida:** enviar a mesma string no cabeçalho de idempotência do gateway, quando houver, e em toda tentativa.

## 2. Dúvidas

1. **O gateway deduplica por `reference` ou aceita `Idempotency-Key`?** O código não mostra. Se aceitar, a correção do problema 1 fica pequena: basta o cabeçalho com a chave de negócio, mantendo a tabela de intenção para o estado. Se não aceitar, é preciso consultar a cobrança pela `reference` antes de repetir.
2. **O endpoint de checkout pode ser chamado duas vezes para o mesmo carrinho?** Duplo clique ou retry do cliente criam dois `Order` e duas cobranças legítimas para o gateway. Isso não é falha do job, mas pede uma chave de idempotência na requisição (por exemplo, um token do carrinho com índice único em `orders`). Preciso saber se existe esse conceito no negócio.
3. **A autenticação do gateway está em outro lugar?** `config('services.gateway.key')` nunca é usado no job. Pode ser que um middleware global de `Http` ou o gateway sem autenticação resolva isso. Se não, a chamada falha com 401 em produção e cai no problema 3.
4. **`total_cents` pode mudar depois do checkout** (desconto, ajuste de itens)? O job lê o valor do banco no `handle()`, porque o `Order` é re-hidratado pelo `SerializesModels`. Isso está certo para o item 5. Se o valor cobrado tiver de ser congelado no momento do checkout, ele precisa ser gravado na intenção de cobrança.
5. **`Queueable` traz `SerializesModels` na versão do Laravel usada?** Não há `composer.json` no repositório para confirmar. Presumi que sim, porque o `Order` no construtor é a forma comum de uso.

## 3. Conferido sem problema

- **`config/queue.php`:** `retry_after` (90 s) é maior que o `#[Timeout(30)]` e que o timeout HTTP (20 s). O problema da conexão sem `after_commit` já está listado no item 2.
- **`CheckoutController.php`, item 4 da lista (escritas juntas):** `Order::create` e `items()->createMany` estão na mesma transação, e não há chamada HTTP dentro dela.
- **`ChargeOrder.php`, item 5 (valor lido no dispatch):** o pedido é lido do banco no `handle()`, e `total_cents` e `charge_status` não ficam congelados no payload. Só o `id` viaja.
- **`Order.php`, `OrderItem.php`, `config/services.php`:** nada de idempotência a apontar.
