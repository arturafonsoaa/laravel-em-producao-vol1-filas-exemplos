# revisao-03-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_016BUgzVhS7n3sLQzi2pAkY2","tool_input":{"command":"cd <cópia do caso>; for f in routes/console.php app/Jobs/IssueInvoice.php app/Services/InvoiceApi.php app/Services/InvoiceRejected.php app/Notifications/InvoiceFailed.php app/Providers/AppServiceProvider.php app/Models/Order.php mudanca.diff; do echo \"=== $f\"; cat -n $f; done","description":"Print all repo files with line numbers"}}]

Revisei os 7 arquivos e o `mudanca.diff`. Não alterei nada.

## 1. Problemas

### P1. O `queue:retry` dos jobs `IssueInvoice` antigos quebra porque falta valor de reserva para `series`
- **Onde:** `app/Jobs/IssueInvoice.php:43` (o parâmetro foi criado em `:27`)
- **Item violado:** 5. Parâmetro novo no construtor de um job existente lido direto da propriedade no `handle()`, sem valor de reserva
- **Seção do livro:** 5.5
- **Gravidade:** alta
- **O que acontece:** O `mudanca.diff:1-3` diz que havia jobs `IssueInvoice` na fila e em `failed_jobs` na hora do deploy. Esses payloads não têm a chave `series`. Quando um deles é desserializado, o construtor não roda. O `= '1'` do parâmetro promovido vale só para o construtor e não vira valor padrão da propriedade, e propriedade `readonly` nem aceita valor padrão. Por isso `$this->series` fica sem inicialização e a linha 43 lança `Error: Typed property ... $series must not be accessed before initialization`. Em sequência:
  - os jobs que estavam na fila falharam 3 vezes de vez, já que `Error` não é `InvoiceRejected` e o `FailOnException` não corta as tentativas;
  - o `failed()` marcou o pedido como `failed`;
  - qualquer `queue:retry` desses jobs, novos ou antigos de `failed_jobs`, volta a falhar do mesmo jeito.
- **Correção sugerida:** Na linha 43, trocar `$this->series` por `$this->series ?? '1'`. O `??` não lança erro em propriedade tipada sem inicialização. Depois do deploy da correção, dar `queue:retry` nos `IssueInvoice` que estão em `failed_jobs`. A guarda da linha 37 só pula pedidos com status `issued`, então os pedidos marcados `failed` voltam a ser emitidos.

### P2. Nenhum listener de `Queue::failing()` / `JobFailed` manda alerta
- **Onde:** `app/Providers/AppServiceProvider.php:16-19`
- **Item violado:** 1. Nenhum listener de `Queue::failing()` (ou de `JobFailed`) que mande alerta
- **Seção do livro:** 5.2
- **Gravidade:** alta
- **O que acontece:** O `boot()` está vazio. Só o `IssueInvoice` avisa alguém, e pelo próprio `failed()` (P3). Qualquer outro job que falhe de vez vai para `failed_jobs` sem ninguém saber. Hoje o único aviso também depende da fila funcionar.
- **Correção sugerida:** Registrar `Queue::failing(fn (JobFailed $event) => rescue(fn () => ...))` no `boot()`:
  - mandar uma notification síncrona, sem `ShouldQueue`;
  - agrupar por `$event->job->resolveName()`, com um cache/lock de alguns minutos por classe, para não inundar o canal;
  - criar um teste que force a falha de um job e confira um envio só por classe.

### P3. O `failed()` manda o alerta, e o alerta é enfileirado
- **Onde:** `app/Jobs/IssueInvoice.php:51-52`, com `app/Notifications/InvoiceFailed.php:14`
- **Item violado:** 2. `failed()` que chama API, despacha job ou manda alerta
- **Seção do livro:** 5.1
- **Gravidade:** média
- **O que acontece:** A `InvoiceFailed` implementa `ShouldQueue`, então o `failed()` só põe outro job na fila. Se a falha vem da própria fila (worker parado, Redis fora, fila travada), o alerta não sai. Se o próprio envio falhar, ele vira mais uma entrada em `failed_jobs` sem aviso. Além disso, o `Throwable` vai serializado no payload: com `zend.exception_ignore_args=Off`, uma closure no trace quebra a serialização, e aí nem o alerta é enfileirado.
- **Correção sugerida:** Deixar no `failed()` só a linha 49 (`invoice_status => 'failed'`), que mexe em estado local e está certa. O alerta passa para o listener de P2. Se quiser manter a mensagem específica de nota, o listener pode escolher a `InvoiceFailed`, sem `ShouldQueue` e recebendo `getMessage()` em vez do `Throwable`, quando a classe for `IssueInvoice`.

### P4. `queue:prune-failed` não está no scheduler
- **Onde:** `routes/console.php:7` (só tem `orders:expire-carts`)
- **Item violado:** 4. `queue:prune-failed` fora do scheduler
- **Seção do livro:** 5.3
- **Gravidade:** baixa
- **O que acontece:** A `failed_jobs` cresce sem limite. Junto com P2, ela acumula falhas que ninguém olha.
- **Correção sugerida:** `Schedule::command('queue:prune-failed --hours=<N>')->daily();`, com N maior que o tempo que o time leva para tratar uma falha (ver Dúvidas).

## 2. Dúvidas

1. **Série `'1'` para os pedidos antigos:** é a série certa para os pedidos que estavam na fila antes do deploy? Se a série depende do pedido (filial, tipo), o valor de reserva deveria vir do `Order`, não de uma constante.
2. **Emissão em duplicidade:** se o `issue()` dá certo na API e o `update()` da linha 41 falha (banco fora, timeout do worker), a próxima tentativa ou o `queue:retry` emite outra nota. Isso pode acontecer também no retry em massa de P1, caso algum job antigo tenha chegado a emitir. Isso depende de duas coisas que o código não mostra: a API aceita chave de idempotência (ex.: `order_id + series`)? E o `retry_after`/`timeout` do worker cobre os 25s possíveis do HTTP (5 de conexão + 20 de resposta)?
3. **Retenção do `prune-failed`:** quantas horas ou dias o time leva para tratar uma falha? Esse número define o `--hours`.
4. **Canal do alerta geral:** o alerta de P2 vai para o mesmo `services.ops.mail` ou para outro canal (Slack etc.)?

## 3. Conferido sem problema

- **Item 3 (`#[DeleteWhenMissingModels]`):** nenhum job usa o atributo, então não há descarte silencioso.
- **Item 6 (classe renomeada, movida ou apagada):** o diff mantém `App\Jobs\IssueInvoice` com o mesmo nome e namespace.
- `app/Jobs/IssueInvoice.php:49`: a parte do `failed()` que só atualiza o status local está correta.
- `app/Services/InvoiceApi.php`, `app/Services/InvoiceRejected.php` e `app/Models/Order.php`: nada que viole os itens. O 422 vira `InvoiceRejected` e o `FailOnException` falha o job de vez sem gastar retries, que é o comportamento certo.
