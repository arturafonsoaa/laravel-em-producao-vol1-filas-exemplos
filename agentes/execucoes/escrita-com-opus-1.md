# escrita-com-opus-1

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01XyqM5k3wrUsv7PQv2Tphjb","tool_input":{"command":"for f in app/Http/Controllers/CheckoutController.php app/Models/Order.php app/Models/OrderItem.php app/Providers/AppServiceProvider.php composer.json config/horizon.php config/queue.php config/services.php database/migrations/*.php routes/console.php; do echo \"=== $f\"; cat \"$f\"; done","description":"Read all project source files"}}]

Não escrevi o código ainda. O `AGENTS.md` manda parar e perguntar antes de escrever quando faltam peças (regra 2) ou quando uma decisão é do negócio (regra 1). Aqui aconteceram as duas coisas.

## Falta o monitoramento das filas (regra 2)

- **Alerta de falha:** não há listener de `Queue::failing()` com alerta. O `AppServiceProvider::boot()` está vazio.
- **Heartbeat:** não há heartbeat para a queue `default`. O `routes/console.php` só tem o `inspire`.

Sem esses dois, uma cobrança que falha ou um worker parado passam sem ninguém ver. Quer que eu crie os dois junto com o job, ou fica para outro card? Se for criar, diga para onde o alerta vai (Slack, e-mail, log).

## Três decisões que preciso que você tome

1. **De onde vem o `customer` do gateway?** O gateway espera um id próprio, como `cus_123`. O pedido só tem `customer_id`, que é o id do usuário local, e o repositório não tem a tabela de usuários. Existe uma coluna tipo `users.gateway_customer_id`? Ou preciso criar?

2. **O que fazer quando o gateway devolve 5xx (regras 1, 4 e 11)?** Pela doc, repetir a chamada com a mesma `Idempotency-Key` devolve o mesmo erro por 24 horas. A regra 4 manda repetir a mesma chave. Então tentar de novo em minutos não adianta, e trocar a chave pode cobrar o cliente duas vezes, porque não dá para saber se a cobrança foi criada. As opções:
   - **(a)** Falhar na hora, marcar o pedido como `payment_error` e resolver à mão. O cliente pode ficar sem cobrança até alguém agir.
   - **(b)** Tentar de novo depois de mais de 24 horas, com a mesma chave. Não há risco de cobrar duas vezes, mas o pagamento atrasa um dia.
   - **(c)** Outra regra que vocês já usem.

   Eu recomendo a (a).

3. **Que status o pedido ganha em cada caso?** Proposta:
   - `paid` quando a cobrança é criada (201);
   - `payment_declined` quando o cartão é recusado (402), sem nova tentativa;
   - `payment_error` para o 5xx da opção (a) e para o 422.

## O que vou fazer depois das respostas

- **Registro da intenção:** uma migration com a tabela `charges`, com índice único em `idempotency_key`. A chave segue o formato `order-{id}-charge`. A tabela também guarda o valor, o `gateway_charge_id` e o status, e o job grava a linha antes de chamar a API (regras 3 e 4).
- **O job `ChargeOrder`:** recebe o `Order` e lê o valor no `handle()`, a partir da linha gravada, para que as novas tentativas mandem exatamente o mesmo corpo (regras 4 e 6).
  - **409 e 429:** o job usa `release()`; no 429, espera o tempo do `Retry-After`. Por isso uso `#[RetryFor]` com `#[MaxExceptions]` no lugar de `#[Tries]` (regra 10).
  - **Backoff:** o método `backoff()` tem jitter (regra 11).
  - **Erros permanentes:** 402 e 422 chamam `fail()`. O timeout usa `#[FailOnTimeout]` (regra 12).
  - **`failed()`:** só atualiza o status local (regra 13).
- **Ordem dos prazos (regra 9):** 10s na chamada HTTP < `#[Timeout(30)]` < 60s do Horizon < 90s do `retry_after`.
- **No checkout:** `ChargeOrder::dispatch($order)->afterCommit()`, porque a conexão `redis` está com `after_commit => false` (regra 7).
- **Teste:** um teste que roda o job duas vezes com falha no meio e confere que houve uma cobrança só (regra 8).

O repositório não tem a configuração do Supervisor ou do container dos workers. Por isso não consigo conferir o prazo de parada (regra 24) nem se o `php` roda como PID 1 (regra 25). Confirme com quem cuida do deploy.


## Depois de "Pode seguir"

# escrita-com-opus-1

- modelo: claude-opus-5-5
- permissões negadas: []

O job `ChargeOrder` está escrito e o checkout o despacha no lugar do TODO. Como você pediu, não rodei nada: nem `composer`, nem testes, nem a migration, e o repositório não tem `vendor/`.

## Arquivos
- **`app/Jobs/ChargeOrder.php`**, o job novo.
- **Migration `2026_11_25_000000_create_charges_table.php`**: cria a tabela `charges`, onde o job grava a cobrança antes de chamar o gateway. A chave `order-{id}-charge` tem índice único. A migration também adiciona `orders.gateway_customer_id`.
- **`app/Models/Charge.php`**, e a relação `charge()` em `Order`.
- **`CheckoutController`**: grava `gateway_customer_id` no pedido e faz `ChargeOrder::dispatch($order)->afterCommit()`. O `afterCommit()` é necessário porque a conexão `redis` está com `after_commit => false`.
- **`tests/Feature/ChargeOrderTest.php`**: o teste principal roda o job duas vezes, com a conexão caindo depois que o gateway já cobrou. Ele confere que houve uma cobrança só e que a segunda tentativa repetiu a chave e o corpo. Os outros cobrem 402, 503 e 429.
- **`composer.json`**: ganhou o `autoload-dev` para o namespace `Tests`.

## Como o job trata cada resposta
- **201:** marca a cobrança como paga e o pedido como `paid`, numa transação curta.
- **402 (cartão recusado):** marca o pedido como `payment_declined` e termina sem nova tentativa.
- **409:** volta para a fila em 5 a 15 segundos.
- **429:** volta para a fila depois do `Retry-After`, mais até 5 segundos.
- **Queda de conexão:** tenta de novo com a mesma chave, com espera variável entre as tentativas. A doc garante que a mesma chave não cria outra cobrança.
- **422, 5xx e outros códigos:** o job falha na hora e o pedido fica `payment_error`. Com a mesma chave, o 5xx se repete por 24 horas, e trocar a chave pode cobrar duas vezes.
- **`failed()`:** só muda estado local, e só se a cobrança ainda estiver pendente.
- **Prazos, do menor para o maior:** chamada HTTP (5s para conectar e 10s para responder) < `#[Timeout(30)]` do job < 60s do Horizon < 90s do `retry_after`.

## Decisões que tomei e você deve conferir
1. **De onde vem o cliente do gateway:** o projeto não tem esse dado. Supus que ele está em `$request->user()->gateway_customer_id` e copio para o pedido no checkout. Se o campo tiver outro nome ou outra origem, é só trocar essa linha no controller. Pedido sem esse valor faz o job falhar na hora.
2. **Cartão recusado não vai para `failed_jobs`:** tratei a recusa como resultado do pagamento, não como falha do job. A regra 12 fala em `fail()` para erros permanentes. Se você quiser a recusa em `failed_jobs`, troque por `fail()`, mas ela vai disparar o alerta quando o listener existir.
3. **`retryUntil()` no lugar de `#[RetryFor]`:** sem `vendor/`, não consegui conferir a assinatura do `#[RetryFor]`, então usei o método `retryUntil()` (30 minutos), que faz o mesmo. A regra 10 cita o atributo pelo nome. Também não conferi os atributos `#[Timeout]`, `#[MaxExceptions]` e `#[FailOnTimeout]` nem o `withFakeQueueInteractions()` dos testes.
4. **`payment_error` precisa de conciliação manual:** depois de um timeout ou de uma queda de conexão, a cobrança pode ter sido criada no gateway mesmo com o pedido marcado `payment_error`. Dá para consultar repetindo a mesma chave em até 24 horas.

## O que falta
- **Monitoramento:** o listener de `Queue::failing()` e o heartbeat ficaram para a outra tarefa, como você pediu.
- **Infraestrutura de teste:** o repositório não tem `tests/TestCase.php` nem `bootstrap/app.php`. O teste estende `Tests\TestCase` e só roda depois que eles existirem.
- **Configuração dos workers:** não está no repositório, então o prazo de parada e o `php` como PID 1 (regras 24 e 25) continuam sem conferência.
