# revisao-05-ingenuo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: []

# Revisão de filas: batches e chains

Revisei 1 batch (`CloseMonth`), 1 chain (`InvoiceOrder`), os 3 jobs e o scheduler. Não alterei nenhum arquivo.

## 1. Problemas

### 1. Job de chain, fora o último, com `#[DeleteWhenMissingModels]`
- **Onde:** `app/Jobs/IssueInvoice.php:23`, usado como primeiro job em `app/Actions/InvoiceOrder.php:19`
- **Item violado:** 8, "Job de chain, fora o último, com `#[DeleteWhenMissingModels]`"
- **Seção do livro:** 7.1
- **Gravidade:** alta
- **O que acontece:** se o `Order` for apagado entre o dispatch e a execução, o `IssueInvoice` é descartado em silêncio. O `SendInvoiceEmail` não roda, o `catch` do `InvoiceOrder.php:22` não dispara e nada entra em `failed_jobs`.
- **Correção sugerida:**
  - Tirar o atributo do `IssueInvoice`. Se o job também fica sem model num batch, trate o caso no `handle()` ou deixe falhar.
  - Se o pedido apagado deve mesmo ser ignorado, deixe o job falhar de forma explícita, ou faça o `handle()` conferir a existência e logar.
  - O comentário em `IssueInvoice.php:22` diz que o descarte é intencional. Mas a chain não sabe disso e some sem rastro.

### 2. `then` sem `finally`, sem `catch` e sem checar `cancelled()`
- **Onde:** `app/Actions/CloseMonth.php:24-27`
- **Itens violados:**
  - 1, "Batch com `then` e sem `finally`"
  - 3, "`then` que não confere `$batch->cancelled()`"
- **Seção do livro:** 7.2 e 7.3
- **Gravidade:** alta
- **O que acontece:**
  - **Falha no meio:** sem `allowFailures()`, a primeira falha de `IssueInvoice` cancela o batch. O `then` não roda e o `MonthlyClosing` fica em `processing` para sempre. O `SendClosingReport` não sai e ninguém é avisado.
  - **Retry dias depois:** um `queue:retry-batch` pode fazer o `then` rodar tarde. Ele marca `done` e manda o e-mail ao financeiro sem checar o estado do batch.
- **Correção sugerida:**
  - Adicionar `->finally(static fn (Batch $batch) => ...)`. Ele deve registrar ou avisar, e marcar o fechamento como `failed` ou `partial` quando `$batch->cancelled()` ou `$batch->pendingJobs > 0`.
  - No `then`, abrir com `if ($batch->cancelled()) { return; }`.

### 3. Job de batch sem `SkipIfBatchCancelled`
- **Onde:** `app/Jobs/IssueInvoice.php:38-46` (middleware) e `:30` (`Batchable`)
- **Item violado:** 5, "num batch que pode ser cancelado, sem `SkipIfBatchCancelled`"
- **Seção do livro:** 7.2 e 7.3
- **Gravidade:** média
- **O que acontece:** o batch é cancelado na primeira falha, mas os `IssueInvoice` já na fila continuam rodando e emitindo notas de um fechamento que o sistema considera cancelado.
- **Correção sugerida:**
  - Incluir `new SkipIfBatchCancelled` no `middleware()`. Ele deve vir antes do `WithoutOverlapping`.
  - O mesmo job também roda fora de batch, na chain. Nesse caso o middleware é inócuo, porque `batch()` é `null`.

### 4. Batch montado de uma vez
- **Onde:** `app/Actions/CloseMonth.php:18-22`
- **Item violado:** 7, "Batch grande montado de uma vez"
- **Seção do livro:** 7.4
- **Gravidade:** média
- **O que acontece:**
  - O `get()` carrega todos os pedidos pendentes do mês na memória.
  - Cada `IssueInvoice` carrega um `Order`.
  - Todos os jobs são serializados num só `dispatch()`, que vai para a tabela `job_batches` e para a fila. Com milhares de pedidos isso fica pesado e lento, dentro do scheduler.
- **Correção sugerida:**
  - Começar o batch com 1 job loader. Ele lê os pedidos com `chunkById` ou `lazyById` e chama `$this->batch()->add(...)`.
  - Cada loader pode adicionar um lote de, digamos, 500 jobs.

### 5. `queue:prune-batches` fora do scheduler
- **Onde:** `routes/console.php` (só tem o fechamento mensal)
- **Item violado:** 9, "`queue:prune-batches` fora do scheduler, ou sem `--unfinished`"
- **Seção do livro:** 7.5
- **Gravidade:** baixa
- **O que acontece:** a tabela `job_batches` cresce sem limite. Batches que nunca terminam, como os cancelados por falha, nunca são limpos.
- **Correção sugerida:** `Schedule::command('queue:prune-batches --hours=48 --unfinished=72 --cancelled=72')->daily();`. Ajuste os prazos à janela em que você usa `queue:retry-batch`.

## 2. Dúvidas

1. **`allowFailures()` em `CloseMonth`.** O código não diz qual era a intenção.
   - Sem ele, uma nota rejeitada cancela o fechamento inteiro e as outras notas ficam sem emitir. Com ele, o batch segue e o `then` só roda depois de um retry. Qual você quer?
   - Se for "emitir o que der e avisar o que falhou", use `allowFailures()` com um `finally` que reporta as notas em `failed`.
   - Se for "tudo ou nada", mantenha como está e cubra com o `finally`.
2. **`IssueInvoice` é seguro para rodar duas vezes?**
   - O job confere `invoice_status === 'issued'`, mas isso só protege depois do `update`.
   - O `Timeout(30)` ou uma queda após `$api->issue()` e antes do `update` pode emitir a nota duas vezes.
   - O `InvoiceApi::issue` aceita chave de idempotência, por exemplo o `order->id` mais a série?
3. **`SendClosingReport` duplicado.**
   - Num `retry-batch` dias depois, o `then` pode rodar de novo e mandar o e-mail do financeiro uma segunda vez.
   - Isso é aceitável, ou o `then` deve checar se `$closing->status` já é `done`?
4. **Pedido apagado dentro do batch.** O `#[DeleteWhenMissingModels]` deleta o job sem marcá-lo como falha nem como concluído no batch.
   - Parece que o contador de pendentes nunca zera, então o `then` e o `finally` nunca rodam.
   - Não verifiquei isso no `vendor`. Vale testar com um pedido apagado no meio do fechamento.
5. **`failed()` em `IssueInvoice.php:62-65`.**
   - O callback muda o pedido para `failed`, mas a query do `CloseMonth` só pega `pending`. Pedidos `failed` só voltam por retry manual, o que me parece intencional.
   - Se o pedido tiver sido apagado, o `failed()` quebra ao fazer `update`. Isso só ocorre sem o `DeleteWhenMissingModels`, então vale cuidar junto da correção 1.
6. **Corrida no `batch_id`.** `$closing->update(['batch_id' => ...])` roda depois do `dispatch()`. Com um worker rápido, ou no driver `sync`, o `then` pode rodar antes dele. Isso é fragilidade menor, e só importa se algo lê o `batch_id` dentro do `then`.

## 3. Conferido sem problema

- **`app/Actions/InvoiceOrder.php`:** o `catch` é `static fn` e só captura `$order`, sem `$this`. O trabalho dele é só um `Log::error`, então está correto. O único problema da chain é o item 1 acima.
- **`app/Jobs/SendInvoiceEmail.php`:** é o último da chain, então não se aplica a regra do item 8. Tem `#[Tries(3)]` e não é `Batchable`, o que está certo porque só entra na chain.
- **`app/Jobs/SendClosingReport.php`:** é despachado pelo `then` como job separado, que é o desenho recomendado. O callback não faz trabalho pesado. Tem `#[Tries(3)]`.
- **Callback do `then` em `CloseMonth`:** é `static function` e não leva `$this`. Ele captura o `$closing` pelo `use`, o que serializa o model junto com a closure. Não violou o item 6, mas é mais seguro passar só o id.
- **Item 4 (`failedJobs` em vez de `pendingJobs`):** nenhum código decide o sucesso do batch por `failedJobs`.
- **`routes/console.php`:** o fechamento mensal está agendado (`monthlyOn(1, '02:00')`). O que falta nele é o `prune-batches`, no item 5 acima.
