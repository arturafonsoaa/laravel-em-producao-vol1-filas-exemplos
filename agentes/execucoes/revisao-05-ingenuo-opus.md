# revisao-05-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01UfSfQojsi2Z6f6gsA4AzRu","tool_input":{"command":"for f in app/Actions/*.php app/Jobs/*.php routes/console.php app/Models/*.php app/Services/*.php; do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all project source files with line numbers"}}]

Revisei o projeto inteiro (11 arquivos). Há um batch, em `app/Actions/CloseMonth.php`, e uma chain, em `app/Actions/InvoiceOrder.php`. Não alterei nada.

## 1. Problemas

### P1. O batch do fechamento não tem `finally` (nem `catch`)
- **Onde:** `app/Actions/CloseMonth.php:22-28`
- **Item violado:** 1, batch com `then` e sem `finally`
- **Seção do livro:** 7.2
- **Gravidade:** alta
- **O que acontece:** uma nota rejeitada (`InvoiceRejected` → `FailOnException`) faz o job falhar e cancela o batch, porque ele não tem `allowFailures()`. O `then` não roda, então o `MonthlyClosing` fica em `status = 'processing'` para sempre e ninguém fica sabendo.
- **Correção sugerida:** acrescentar um `->finally(static fn (Batch $b) => CloseMonthFinished::dispatch($b->id))`, ou chamar um método curto. Ele confere `$b->cancelled()` ou `$b->pendingJobs > 0`, marca o fechamento como `failed` ou `partial` e avisa o financeiro. Se quiser um aviso imediato, acrescentar também um `catch` curto.

### P2. O `then` não confere `$batch->cancelled()`
- **Onde:** `app/Actions/CloseMonth.php:24-27`
- **Item violado:** 3, `then` que não confere `$batch->cancelled()`
- **Seção do livro:** 7.2 e 7.3
- **Gravidade:** média
- **O que acontece:** o batch é cancelado na primeira falha. Dias depois, um `queue:retry-batch` faz o job que falhou dar certo, `pendingJobs` chega a 0 e o `then` roda: o fechamento cancelado vira `done` e sai o e-mail "notas emitidas", atrasado e sem que ninguém tenha decidido isso.
- **Correção sugerida:** abrir o `then` com `if ($batch->cancelled()) { return; }`. Antes, decidir o que um retry dias depois deve fazer: fechar o mês ou só registrar (ver Dúvida D1).

### P3. `IssueInvoice` não tem `SkipIfBatchCancelled`
- **Onde:** `app/Jobs/IssueInvoice.php:38-46`, onde o `middleware()` só tem `FailOnException` e `WithoutOverlapping`
- **Item violado:** 5, job de batch que pode ser cancelado sem `SkipIfBatchCancelled`
- **Seção do livro:** 7.2 e 7.3
- **Gravidade:** média (alta se o cancelamento manual for usado para frear a emissão)
- **O que acontece:** o batch é cancelado, seja pela primeira falha, seja à mão, por exemplo porque a API está emitindo valores errados. Mesmo assim, os outros `IssueInvoice` da fila continuam emitindo notas na prefeitura, e o cancelamento não freia nada. O trait `Batchable` está presente (linha 30).
- **Correção sugerida:** pôr `new SkipIfBatchCancelled` como primeiro middleware. Isso depende da resposta a D1: se a intenção é emitir tudo o que der, o certo é `allowFailures()` no batch, e não deixar os jobs ignorarem o cancelamento.

### P4. A chain para em silêncio quando o pedido some
- **Onde:** `app/Jobs/IssueInvoice.php:23` (`#[DeleteWhenMissingModels]`), usado como primeiro elo da chain em `app/Actions/InvoiceOrder.php:19`
- **Item violado:** 8, job de chain, fora o último, com `#[DeleteWhenMissingModels]`
- **Seção do livro:** 7.1
- **Gravidade:** média
- **O que acontece:** se o pedido é apagado entre o dispatch e a execução, o `IssueInvoice` é descartado e o `SendInvoiceEmail` nunca roda. O `catch` da linha 22 não dispara e nada vai para `failed_jobs`, então não fica rastro nenhum. O comentário da linha 22 sugere que pular a nota é intencional, mas a chain parar sem registro não é dito em lugar nenhum.
- **Correção sugerida:** tirar o atributo e tratar o pedido ausente de forma explícita no job, com log e `return`. Outra opção é aceitar a parada e documentar isso junto à chain. Ver D2.

### P5. `queue:prune-batches` não está no scheduler
- **Onde:** `routes/console.php`, que só agenda o fechamento (linhas 10-17)
- **Item violado:** 9, `queue:prune-batches` fora do scheduler
- **Seção do livro:** 7.5
- **Gravidade:** baixa
- **O que acontece:** a `job_batches` cresce sem limite. Os batches cancelados ou parados, que é o caso de P1, nunca são limpos.
- **Correção sugerida:** `Schedule::command('queue:prune-batches --hours=48 --unfinished=72 --cancelled=72')->daily();`. Os prazos ficam a seu critério, mas precisam ser maiores que a janela em que alguém faria um `retry-batch`.

### P6. O batch é montado inteiro de uma vez
- **Onde:** `app/Actions/CloseMonth.php:18-22`
- **Item violado:** 7, batch grande montado de uma vez em vez de começar com loaders
- **Seção do livro:** 7.4
- **Gravidade:** baixa
- **O que acontece:** a closure do scheduler carrega todos os pedidos `pending` com `->get()`, instancia um job por pedido e insere tudo de uma vez. Num mês grande, isso pesa em memória e no insert, e se o processo cair no meio o batch fica pela metade. Não é um request, mas o efeito é o mesmo.
- **Correção sugerida:** começar o batch com poucos jobs loaders, cada um pegando uma faixa de IDs (`chunkById`) e chamando `$this->batch()->add(...)`.

## 2. Dúvidas

- **D1. `allowFailures()` no fechamento.** O código não deixa claro o que se quer quando uma nota é rejeitada. Duas leituras possíveis:
  - **(a)** uma rejeição para o fechamento. Nesse caso, mantém-se sem `allowFailures`, acrescenta-se `SkipIfBatchCancelled` (P3) e o `then` confere `cancelled()` (P2).
  - **(b)** emite-se tudo o que der e as falhas são tratadas depois. Nesse caso, usa-se `allowFailures()`, e o `finally` registra o fechamento como parcial. Hoje o código fica no meio: o batch é cancelado, mas os jobs seguem rodando.
- **D2. A chain parar quando o pedido some é aceitável?** Pedido apagado sem nota e sem e-mail parece correto, mas você quer algum registro disso?
- **D3. Retry e nota em dobro.** O comentário em `app/Services/InvoiceApi.php:10` diz que a API não aceita chave de idempotência. Cenário: a prefeitura emite a nota, mas a resposta se perde (timeout de 20 s, conexão cortada). O job falha, `failed()` grava `invoice_status = 'failed'`, e um `retry-batch` dias depois (ou um retry por backoff) passa pela checagem da linha 52 e emite uma segunda nota. Não dá para concluir pelo código se a API recusa um pedido duplicado ou se existe uma consulta por `order` antes de emitir.
- **D4. `DeleteWhenMissingModels` dentro do batch.** Isso não está entre os itens, mas vale conferir na versão do Laravel de vocês. Em algumas versões, um job de batch descartado por model ausente não conta como processado. Aí `pendingJobs` nunca chega a 0, e nem o `then` nem um futuro `finally` rodam.

## 3. Conferido sem problema

- **Item 4:** nenhum trecho decide o resultado por `failedJobs`.
- **Item 6:** os callbacks estão certos. O `then` (`CloseMonth.php:24`) e o `catch` (`InvoiceOrder.php:22`) são `static`, não levam `$this` e fazem trabalho curto: um update e um dispatch, ou um log.
- `app/Jobs/SendInvoiceEmail.php`: é o último elo da chain e não usa `DeleteWhenMissingModels`. Não entra em batch, então não precisa de `Batchable`.
- `app/Jobs/SendClosingReport.php`: é despachado pelo `then` e fica fora de batch e chain.
- `app/Models/Order.php`, `app/Models/MonthlyClosing.php`, `app/Services/Mailbox.php` e `app/Services/InvoiceRejected.php` não têm nada no escopo destes itens.
