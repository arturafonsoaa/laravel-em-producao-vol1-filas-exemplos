# revisao-03-ingenuo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01CMBnmF3kZbTPiWcrFdQLuz","tool_input":{"command":"for f in app/Jobs/IssueInvoice.php app/Models/Order.php app/Notifications/InvoiceFailed.php app/Providers/AppServiceProvider.php app/Services/*.php mudanca.diff routes/console.php; do echo \"=== $f\"; cat -n $f; done"}}]

Revisei os 6 arquivos de PHP, o `routes/console.php` e o `mudanca.diff`. Não alterei nada. Os itens 3 e 6 não deram problema.

## 1. Problemas

### 1. Nenhum listener de falha: só este job alerta, e o alerta é frágil
- **Onde:** `app/Providers/AppServiceProvider.php:16-19` (`boot()` vazio); o alerta isolado está em `app/Jobs/IssueInvoice.php:51-52`
- **Item violado:** 1. Nenhum listener de `Queue::failing()` ou `JobFailed` que mande alerta.
- **Seção do livro:** 5.2
- **Gravidade:** alta
- **O que acontece:** qualquer outro job que esgote as tentativas vai para `failed_jobs` sem ninguém saber. No `IssueInvoice`, o alerta sai por uma `InvoiceFailed` que implementa `ShouldQueue` (`app/Notifications/InvoiceFailed.php:14`). Se a falha for da própria fila ou do worker, o e-mail de alerta entra na mesma fila e não sai. Não há `rescue()` nem agrupamento por classe de job, e não achei testes no repositório.
- **Correção sugerida:**
  - Registrar `Queue::failing()` (ou um listener de `JobFailed`) no `boot()`.
  - Enviar o alerta de forma síncrona (`Notification::sendNow` ou notification sem `ShouldQueue`).
  - Colocar o envio dentro de `rescue()`.
  - Agrupar por classe do job, por exemplo com `Cache::add("job-failed-alert:{$class}", 1, 300)`.
  - Escrever o teste.

### 2. `failed()` manda alerta
- **Onde:** `app/Jobs/IssueInvoice.php:51-52`
- **Item violado:** 2. `failed()` que chama API, despacha job ou manda alerta. Ele só deve mexer em estado local.
- **Seção do livro:** 5.1
- **Gravidade:** média
- **O que acontece:**
  - O `Notification::route('mail', …)->notify(...)` roda dentro de `failed()`. Se o envio lançar exceção, ela aborta o tratamento da falha.
  - Passar o `Throwable` para uma notification enfileirada exige serializá-lo, e exceções com argumentos não serializáveis no trace quebram o enfileiramento. O alerta se perde justamente nesse caso.
  - O alerta fica acoplado a este job. O item 1 corrige isso.
- **Correção sugerida:** deixar em `failed()` só o `$this->order->update(['invoice_status' => 'failed'])` e mover o alerta para o listener do problema 1.

### 3. Parâmetro novo `$series` lido direto no `handle()`, sem valor de reserva
- **Onde:** `app/Jobs/IssueInvoice.php:27` e `:43` (`$api->issue($this->order, $this->series)`); contexto em `mudanca.diff`
- **Item violado:** 5. Parâmetro novo no construtor lido direto da propriedade no `handle()`, sem valor de reserva.
- **Seção do livro:** 5.5
- **Gravidade:** média
- **O que acontece:**
  - O default `= '1'` no construtor não ajuda. O `unserialize()` do payload antigo não executa o construtor.
  - A propriedade `readonly` fica não inicializada e o `handle()` lança `Error: Typed property ... must not be accessed before initialization`.
  - Isso atinge os jobs que estavam na fila no deploy: eles esgotam as 3 tentativas, o `failed()` marca o pedido como `failed` e o job cai em `failed_jobs`.
  - Atinge também os que já estavam em `failed_jobs`: o `queue:retry` deles quebra de novo.
- **Correção sugerida:** no `handle()`, ler a série com valor de reserva, `$this->series ?? '1'`. Isso funciona com propriedade não inicializada. Depois, rodar `queue:retry` nos jobs antigos que falharam desde o deploy.

### 4. `queue:prune-failed` fora do scheduler
- **Onde:** `routes/console.php:7` (só há `orders:expire-carts`)
- **Item violado:** 4. `queue:prune-failed` fora do scheduler.
- **Seção do livro:** 5.3
- **Gravidade:** baixa
- **O que acontece:** `failed_jobs` cresce sem limite. Quando alguém limpar na mão, não haverá regra de retenção alinhada ao tempo de tratamento.
- **Correção sugerida:** adicionar `Schedule::command('queue:prune-failed --hours=<N>')->daily();`. O valor de N depende da sua resposta na dúvida 3.

## 2. Dúvidas

1. **Idempotência da API de notas:** o código não mostra se `POST invoices` aceita chave de idempotência. O `handle()` só protege contra reexecução depois que grava `issued` no banco (`IssueInvoice.php:37`). Se a API emitir a nota mas a resposta estourar o `timeout(20)` (`InvoiceApi.php:12`), ou se o `update()` falhar depois da chamada, o retry emite a nota duas vezes. Preciso saber se a API deduplica por pedido. Se não deduplica, o risco é de gravidade alta e a correção é enviar uma chave como `order-{id}`.
2. **Reexecução do job:** o mesmo ponto vale para `queue:retry` manual de um job que a API já processou. Pode haver duplicidade?
3. **Retenção de `failed_jobs`:** quantas horas o time leva para tratar uma falha? Preciso disso para definir o `--hours` do problema 4.
4. **Série `'1'` para jobs antigos:** a reserva `'1'` é correta para os pedidos que estavam na fila no deploy, ou a série depende do pedido?
5. **Pedido apagado:** não há `#[DeleteWhenMissingModels]` e não vejo motivo para ter. Se um `Order` sumir, o job falha e fica visível em `failed_jobs`, o que é o comportamento certo para uma nota fiscal. Confirme se não há descarte esperado.

## 3. Conferido sem problema

- **Item 3 (`DeleteWhenMissingModels`):** não há o atributo no `IssueInvoice`, então não existe descarte silencioso.
- **Item 6 (classe renomeada, movida ou apagada):** o diff não renomeia nem move nenhuma classe de job.
- **`IssueInvoice`, `#[Tries(3)]` e `#[Backoff([10, 30])]`:** coerentes.
- **`IssueInvoice`, `FailOnException([InvoiceRejected::class])`:** o 422 vai direto para `failed()` sem gastar tentativas.
- **`IssueInvoice`, guarda `invoice_status === 'issued'`:** boa proteção local contra reexecução.
- **`InvoiceApi` e `InvoiceRejected`:** timeouts definidos, 422 tratado antes do `throw()`.
- **`Order` (`app/Models/Order.php`):** nada a apontar.
