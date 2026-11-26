# escrita-com-opus-3

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01Hevr2UTNEam9dTpkvZ582M","tool_input":{"command":"for f in app/Http/Controllers/CheckoutController.php app/Models/Order.php app/Models/OrderItem.php app/Providers/AppServiceProvider.php composer.json config/horizon.php config/queue.php config/services.php database/migrations/2026_11_20_000000_create_orders_table.php routes/console.php; do echo \"=== $f\"; cat \"$f\"; done","description":"Read all project source files"}}]

Não escrevi nenhum código ainda. As regras do `AGENTS.md` pedem que eu avise sobre o que falta e pergunte o que não está claro antes de escrever.

## O projeto não tem os alertas de fila (regra 2)

- **Alerta de falha:** não existe listener de `Queue::failing()`, e o `AppServiceProvider` está vazio.
- **Heartbeat:** não existe heartbeat para a queue `default`, e o `routes/console.php` só tem o `inspire`.

Sem isso, se uma cobrança falhar ou o worker parar, ninguém fica sabendo. Quer que eu crie os dois junto com o job? Se sim, me diga por onde o alerta deve sair (Slack, e-mail, log, outro).

## O que preciso que você decida

1. **Código do cliente no gateway.** O gateway pede `customer: "cus_123"`, mas o pedido só tem `customer_id`, um inteiro, e não achei nenhuma coluna ou tabela que guarde o `cus_...`. De onde vem esse valor?
2. **Erro 5xx do gateway.** Pela regra 4, a nova tentativa usa a mesma chave de idempotência. Só que, segundo o `docs/gateway.md`, com a mesma chave o gateway devolve o mesmo 5xx por 24 horas. Repetir antes disso não adianta, então pela regra 12 o job falharia na hora. Há duas opções:
   - (a) o job falha, o pedido fica com status `charge_failed` e alguém decide o que fazer;
   - (b) o job volta para a fila e tenta de novo depois de 24 horas, com a mesma chave.

   A documentação também não diz se um 5xx garante que a cobrança não foi criada. Qual das duas opções você prefere?

## O que pretendo fazer, quando você responder

- **Tabela `charges`:** guarda a intenção antes da chamada ao gateway (regra 3), com chave única `order-{id}-charge`, valor, moeda, cliente, referência, status e o id da cobrança no gateway.
- **Mesmos dados em toda tentativa:** as novas tentativas leem o corpo dessa linha, não do pedido. Assim a chave e o corpo continuam iguais, e o gateway não devolve 422 (regra 4).
- **Job `ChargeOrder`:**
  - recebe o `Order` e só lê o estado dentro do `handle()` (regra 6);
  - o dispatch no controller usa `->afterCommit()`, porque a conexão não tem `after_commit` (regra 7).
- **Prazos (regra 9):** tempo limite da chamada HTTP de 15s, `#[Timeout(30)]` no job, `--timeout` do worker de 60 e `retry_after` de 90.
- **Tratamento das respostas:**
  - 429: o job volta para a fila no tempo do `Retry-After`;
  - 409: volta para a fila depois de um tempo curto;
  - como usa `release()`, o job tem `#[RetryFor]` e `#[MaxExceptions]`, e não `#[Tries]` (regra 10);
  - backoff com variação aleatória no método `backoff()` (regra 11);
  - 402 e 422: falha na hora (regra 12), e o `failed()` só atualiza o status local (regra 13).
- **Teste:** roda o job duas vezes, com uma falha no meio, e confere que só existe uma cobrança (regra 8).

Uma coisa que não consigo conferir: o repositório não tem a configuração do Supervisor, do systemd ou do Docker do worker. Por isso não sei se o prazo de parada fica acima de 60s (regra 24) nem se o `php` é o PID 1 (regra 25).


## Depois de "Pode seguir"

# escrita-com-opus-3

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01HL61cbjARu56g5sbEpcQGz","tool_input":{"command":"find tests -type f | head; find tests -type f -name '*.php' | head -3 | xargs -r cat","description":"Inspect existing tests"}}]

Escrevi o job `ChargeOrder` e o dispatch no `CheckoutController`. Nada foi rodado, nem o teste: o `vendor/` não está instalado e o repositório não tem `tests/TestCase.php`, que o teste usa como base.

Uma decisão não saiu do projeto, e você precisa confirmá-la. O gateway pede o cliente no formato `cus_...`, e o projeto não guarda esse valor em lugar nenhum. Supus que o usuário logado tenha `gateway_customer_id`: o checkout copia esse valor para o pedido. Se o campo tiver outro nome, ou vier de outro lugar, é só trocar uma linha do controller. Se faltar, o job não chama o gateway, falha e o pedido fica `payment_failed`.

**Como ficou**
- **Checkout:** o job é despachado com `afterCommit()`, porque a conexão redis não tem `after_commit`.
- **Antes de chamar o gateway:** o job grava a cobrança numa tabela nova, `charges`, com índice único na chave `order-{id}-charge`. As novas tentativas mandam a mesma chave e o mesmo corpo, lidos dessa linha. Se o total do pedido mudar no meio, o gateway não devolve 422 por corpo diferente.
- **Prazos:** chamada HTTP de 15s, `#[Timeout(30)]` no job, `--timeout` de 60 no Horizon e `retry_after` de 90.
- **Respostas do gateway:**
  - 201: cobrança e pedido ficam `paid`, na mesma transação.
  - 409 e 429: o job volta para a fila; no 429, espera o `Retry-After` e mais alguns segundos sorteados.
  - Rede ou timeout: a fila repete com a mesma chave, com intervalos crescentes e sorteados por job.
  - 402: falha na hora, e o pedido fica `payment_declined`.
  - 422 e 5xx: falha na hora, e o pedido fica `payment_failed`. Repetir o 5xx não adianta, porque o gateway devolve o mesmo erro para a mesma chave por 24 horas.
- **Limite de tentativas:** `#[RetryFor(3600)]` com `#[MaxExceptions(5)]`, sem `#[Tries]`, porque o job usa `release()`.
- **Proteção das 24 horas:** se a cobrança ficou pendente por mais de 23 horas, o job não chama mais o gateway. Depois de 24 horas o gateway esquece a chave, e a mesma chamada poderia cobrar duas vezes.
- **Quando falha sem resposta do gateway:** se as tentativas acabam sem uma resposta clara, a cobrança fica `unknown` e o pedido `payment_review`, não `payment_failed`. Nesse caso a cobrança pode ter sido criada no gateway, e alguém precisa conferir.
- **Teste:** na primeira execução o gateway simulado cria a cobrança e a resposta se perde. Depois o total do pedido muda e o job roda de novo. O teste confere que houve uma cobrança só, com o valor original, e que uma terceira execução nem chama o gateway.

**O que você precisa saber antes de usar**
- **`#[RetryFor(3600)]`:** sem o `vendor/`, não consegui conferir a assinatura do atributo. Se ele não aceitar segundos como inteiro, ajuste o argumento.
- **Pedido sem job:** se o Redis estiver fora no momento do commit, o pedido fica gravado como `pending` sem nenhum job na fila. O dispatch depois do commit não cobre esse caso.
- **Configuração do worker:** o repositório não tem a do Supervisor, do systemd ou do Docker. Não conferi se o prazo de parada fica acima de 60s nem se o `php` é o PID 1.
- **Alerta de falha e heartbeat:** como combinado, ficaram para outra tarefa. Até lá, um pedido parado em `payment_review` ou um worker parado não avisa ninguém.

**Arquivos**
- Novos:
  - `app/Jobs/ChargeOrder.php`
  - `app/Models/Charge.php`
  - `app/Exceptions/ChargeRejected.php`
  - `database/migrations/2026_11_25_000000_create_charges_table.php`
  - `tests/Feature/ChargeOrderTest.php`
- Alterados:
  - `app/Http/Controllers/CheckoutController.php`
  - `app/Models/Order.php`
