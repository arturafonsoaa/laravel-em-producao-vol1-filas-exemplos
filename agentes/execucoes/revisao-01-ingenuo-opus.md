# revisao-01-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01Wqn58fnFg4GHtHxGuaCkQh","tool_input":{"command":"for f in app/Http/Controllers/CheckoutController.php app/Jobs/ChargeOrder.php app/Models/Order.php app/Models/OrderItem.php config/queue.php config/services.php database/migrations/2026_11_20_000000_create_orders_table.php tests/Feature/ChargeOrderTest.php; do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all project files with line numbers"}}]

# Revisão de idempotência: `ChargeOrder`

Só um job do projeto implementa `ShouldQueue`: `app/Jobs/ChargeOrder.php`. Não há listeners, notifications nem mailables na fila. O job tem quatro problemas; o mais grave pode cobrar o mesmo pedido duas vezes. Não alterei nenhum arquivo.

## 1. Problemas

### P1: A cobrança é enviada sem chave de idempotência e sem decisão para um resultado incerto
- **Onde:** `app/Jobs/ChargeOrder.php:32-41`
- **Item violado:** 1. Efeito externo sem proteção contra a segunda execução
- **Seção do livro:** 3.1 e 3.4
- **Gravidade:** alta (cobrança duplicada)
- **O que acontece:** o `POST charges` chega ao gateway e a cobrança é feita. Depois disso, uma de três coisas impede a linha 41 (`update(['charge_status' => 'charged'])`) de rodar:
  - o worker morre;
  - a resposta passa dos 20 s do `timeout(20)` e vira `ConnectionException`;
  - o banco falha no `update`.

  O pedido continua `pending`. O `#[Tries(3)]` roda o job de novo e o cliente é cobrado outra vez, até 3 vezes.

  O status só tem dois valores, `pending` e `charged`, e o job não tem `failed()`. Então, depois da terceira falha, nada diz se o dinheiro saiu ou não.
- **Correção sugerida:**
  - Mandar uma chave de idempotência derivada do negócio, por exemplo o header `Idempotency-Key: order-{id}`, se o gateway aceitar (ver Dúvidas).
  - Gravar a intenção antes de chamar o gateway (P2).
  - Decidir o que fazer quando o resultado é incerto:
    - repetir com a mesma chave, se o gateway desduplica;
    - ou consultar o gateway pela `reference`;
    - ou marcar `needs_review` num `failed()` e não repetir às cegas.

### P2: O job confere o estado antes de agir, sem intenção gravada e sem índice único
- **Onde:** `app/Jobs/ChargeOrder.php:28-30` e `database/migrations/2026_11_20_000000_create_orders_table.php:17`
- **Item violado:** 2. Intenção de agir não gravada antes da ação, nem com índice único na chave
- **Seção do livro:** 3.2 e 3.3
- **Gravidade:** alta (cobrança duplicada)
- **O que acontece:** dois workers pegam o mesmo pedido, por um segundo dispatch ou por um `queue:retry` enquanto a primeira execução ainda roda. Os dois leem `charge_status = 'pending'` na linha 28 e os dois mandam o `POST`. Nada no banco impede isso: a coluna `charge_status` é uma string comum e não há tabela de cobranças com chave única.
- **Correção sugerida:** reservar o pedido com um update condicional antes do HTTP:

  ```php
  Order::whereKey($id)->where('charge_status', 'pending')->update(['charge_status' => 'charging'])
  ```

  Se nenhuma linha for afetada, o job sai. Outra opção é uma tabela `charges` com `unique(order_id)` (ou `unique(idempotency_key)`), gravando a tentativa e o valor antes do POST.

  Um pedido que fique em `charging` porque o worker morreu precisa ser reconciliado com a decisão do P1. Nunca deve ser cobrado de novo sem a chave.

### P3: O job é despachado dentro de `DB::transaction()` numa conexão com `after_commit => false`
- **Onde:** `app/Http/Controllers/CheckoutController.php:17-25` e `config/queue.php:19`
- **Item violado:** 6. Dispatch dentro de transação numa conexão sem `after_commit`, sem `afterCommit()` (e o item 4 no driver `sync`)
- **Seção do livro:** 3.5 (e 3.3)
- **Gravidade:** média no Redis; alta no `sync`
- **O que acontece:**
  - **No Redis:** o job vai para a fila antes do commit. Se o worker o pegar antes do commit, o `SerializesModels` não acha o `Order` e lança `ModelNotFoundException`. Isso gasta uma das 3 tentativas. Se o commit falhar depois do dispatch, sobra na fila um job de um pedido que não existe.
  - **No `sync`:** a chamada HTTP roda dentro da transação. Se a transação sofrer rollback depois, o cliente foi cobrado por um pedido que não existe no banco.
- **Correção sugerida:** usar `ChargeOrder::dispatch($order)->afterCommit()`, ou mover o dispatch para depois do `DB::transaction(...)`. Também vale ligar `'after_commit' => true` na conexão `redis`.

### P4: Uma nova tentativa pode mandar um valor diferente com a mesma referência
- **Onde:** `app/Jobs/ChargeOrder.php:36-37`
- **Item violado:** 3. Nova tentativa que não repete os parâmetros da primeira
- **Seção do livro:** 3.4
- **Gravidade:** baixa (hoje nenhum código altera `total_cents`, mas o model tem `$guarded = []`)
- **O que acontece:** o valor cobrado não fica gravado em lugar nenhum. Cada tentativa relê `total_cents` do pedido. Se o total mudar entre a primeira tentativa e o retry, o retry manda `reference: order-{id}` com outro valor. Dependendo do gateway, ele rejeita a chamada ou faz uma segunda cobrança.
- **Correção sugerida:** gravar o valor e a chave junto com a intenção (a linha `charges` do P2). A tentativa seguinte reenvia o que está gravado, e não o estado atual do pedido.

### P5: O teste roda o job uma vez só e nunca simula uma falha
- **Onde:** `tests/Feature/ChargeOrderTest.php:17-32`
- **Item violado:** 7. Job com efeito externo sem teste que o rode duas vezes, com falha no meio, e conte o efeito
- **Seção do livro:** 3.6
- **Gravidade:** média (os casos do P1 e do P2 passam sem ninguém perceber)
- **O que acontece:** o único teste roda o job uma vez com o gateway respondendo bem. Nenhum teste quebra se o job cobrar duas vezes.
- **Correção sugerida:** acrescentar testes para:
  - **Job rodado duas vezes:** `dispatchSync` duas vezes, e então `assertSentCount(1)`.
  - **Gateway falhando no meio:** `Http::fake` com sequência (primeira chamada lança `ConnectionException`, depois 201), roda de novo e confere quantas cobranças saíram e com qual chave.
  - **Falha no `update` depois do POST:** roda de novo e conta as chamadas.
  - **Dispatch no checkout:** confirma, com `Queue::fake`, que o job só vai para a fila depois do commit.

## 2. Dúvidas

1. **O gateway desduplica?** Ele aceita `Idempotency-Key`, ou trata `reference` como única? Se sim, por quanto tempo guarda a chave? Hoje o código não deixa saber se `reference` (`ChargeOrder.php:37`) é só metadado ou uma proteção de verdade. Isso muda a gravidade do P1.
2. **O gateway permite consultar cobranças por `reference`?** Isso é o que permite reconciliar um pedido parado em `charging`.
3. **Repetir ou perder?** Quando o resultado é incerto (timeout, worker morto) e o gateway não desduplica, você prefere arriscar cobrar em dobro ou deixar o pedido para revisão manual?
4. **Repetir cobrança recusada?** O `->throw()` lança exceção também para respostas 4xx (cartão recusado, 422). Com `Tries(3)`, uma recusa é tentada 3 vezes. Isso é desejado?
5. **O driver `sync` é usado fora dos testes?** Ou seja, algum ambiente roda com `QUEUE_CONNECTION=sync`? Isso define a gravidade do P3.

## 3. Conferido sem problema

- **Payload do job (item 5):** o trait `Queueable` usa `SerializesModels`, então o payload leva só o id do pedido, e `total_cents` é relido no `handle()`. Isso está certo; a ressalva sobre o valor está no P4.
- **Origem da chave (item 3):** `order-{id}` vem do negócio. Não é UUID nem timestamp, e se repete entre tentativas.
- **Timeouts:** connect de 5 s mais timeout de 20 s ficam abaixo do `#[Timeout(30)]`, que fica abaixo do `retry_after` de 90 s. O job não é liberado para outro worker enquanto ainda roda.
- **Outros arquivos:** `config/services.php`, `app/Models/Order.php` e `app/Models/OrderItem.php` não violam nenhum dos itens.
