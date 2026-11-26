# revisao-05-certo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: []

# Revisão de filas: batches e chains

Revisei 1 batch, 1 chain e 5 arquivos de apoio. Não encontrei violação dos itens 1 a 9. Não alterei nenhum arquivo.

## 1. Problemas

Nenhum. Para cada item, o que vi no código:

| Item | Resultado | Trecho |
|---|---|---|
| 1. `then` sem `finally` | ok | `CloseMonth.php:30-33` tem `then` e `finally`. |
| 2. `allowFailures()` sem decisão | ok | `CloseMonth.php:29` é explícito. `MonthlyClosing.php` trata as duas saídas: `complete` em `then` e `review` em `finally`. |
| 3. `then` sem `cancelled()` | ok | `MonthlyClosing.php:18` (`complete`) confere `$batch->cancelled()`. |
| 4. `failedJobs` em vez de `pendingJobs` | ok | `review` usa `pendingJobs` (`MonthlyClosing.php:31`). Com `allowFailures()`, o job que falhou continua em `pending_jobs`, então `pendingJobs > 0` no `finally` significa falha. |
| 5. `Batchable` e `SkipIfBatchCancelled` | ok | `LoadClosingInvoices` e `IssueInvoice` têm os dois (`LoadClosingInvoices.php:20,30`, `IssueInvoice.php:28,39`). `SendClosingReport` e `SendInvoiceEmail` não entram em batch. |
| 6. Callback pesado ou com `$this` | ok | Os dois callbacks são `static fn` e só chamam `complete` e `review`. O relatório vai num job (`SendClosingReport::dispatch`). |
| 7. Batch grande montado no request | ok | O request despacha só os loaders por faixa de id. Os `IssueInvoice` entram por `$this->batch()->add()` no worker (`LoadClosingInvoices.php:44`). |
| 8. `DeleteWhenMissingModels` em chain | ok | Nenhum job usa o atributo. Sem o model, o job falha normalmente e a chain chama o `catch` (`InvoiceOrder.php:22`). |
| 9. `queue:prune-batches` | ok | `routes/console.php:21` está no scheduler, diário, com `--unfinished=72`. |

Os três cenários que você pediu:

- **Job do meio falha:**
  - O `IssueInvoice` roda `failed()` e marca o pedido como `failed`.
  - O batch segue, e o `finally` registra `incomplete` com `missing` e um log de erro.
  - Se o loader falhar, as faixas dele nunca recebem jobs. Isso conta como falha pendente e aparece como `incomplete`.
- **Batch cancelado:** `then` e `finally` retornam sem fazer nada, e os jobs saem pelo `SkipIfBatchCancelled`. `cancel()` grava `cancelled`.
- **`retry-batch` dias depois:**
  - Se os jobs agora passarem, o `then` roda, o batch não está cancelado e o status vira `done`.
  - O `finally` roda de novo e sai com `pendingJobs === 0`.
  - Depois de 72 horas o registro é podado. O comentário em `routes/console.php:19` já reconhece esse limite.

## 2. Dúvidas

1. **`IssueInvoice` e idempotência da API** (`IssueInvoice.php:55-58`)
   - O `$api->issue()` roda antes do `update`.
   - Se o `update` falhar, ou o timeout de 30 s estourar depois de a API emitir, o retry emite a nota de novo.
   - O guarda `invoice_status === 'issued'` não cobre isso, porque o status só muda depois.
   - O `InvoiceApi` aceita chave de idempotência? Se aceitar, vale passar uma, por exemplo derivada de `order->id` e `series`. Não deu para concluir só pelo código.
2. **E-mail repetido na chain** (`InvoiceOrder.php:18-21`)
   - Se `InvoiceOrder` rodar duas vezes para o mesmo pedido, o `IssueInvoice` faz `return` e a chain segue para o `SendInvoiceEmail`.
   - O cliente receberia o e-mail em duplicidade.
   - Quem chama `InvoiceOrder`, e o pedido pode ser faturado duas vezes? O código dessa chamada não está neste projeto.
3. **Pedidos do fechamento não recebem e-mail**
   - No batch, só o `IssueInvoice` roda. O `SendInvoiceEmail` não entra.
   - É intencional?
4. **Pedidos `failed` ficam de fora do próximo fechamento**
   - `LoadClosingInvoices` e `CloseMonth` só olham `invoice_status = 'pending'`, e `failed()` grava `failed`.
   - Esses pedidos só voltam por `queue:retry-batch` ou `queue:retry`, dentro da janela de 72 h.
   - Depois disso, ficam sem fatura até alguém agir manualmente. É isso que você quer?
5. **`$closing` dentro dos callbacks** (`CloseMonth.php:30-33`)
   - Os `static fn` capturam o model `$closing` inteiro, e ele é serializado junto com o batch.
   - Hoje isso é inofensivo: o `batch_id` ainda não existia na cópia, e `complete` e `review` só gravam `status` e `missing`.
   - Se um dia esses métodos passarem a ler outros atributos do model, vão ler dados antigos. Posso sugerir passar só o id e recarregar o model, se você preferir.
6. **Scheduler sem trava** (`routes/console.php:10-17`)
   - O fechamento mensal não tem `onOneServer()` nem `withoutOverlapping()`.
   - Em mais de um servidor, ele pode criar dois `MonthlyClosing` e dois batches.
   - Isso foge dos itens da revisão, então só registro.

## 3. Conferido sem problema

- `app/Actions/CloseMonth.php`
- `app/Actions/InvoiceOrder.php`: o `catch` registra no log, e `IssueInvoice::failed()` marca o pedido.
- `app/Jobs/LoadClosingInvoices.php`: o `add()` roda enquanto o próprio loader ainda conta como pendente, então o batch não zera durante a carga.
- `app/Jobs/IssueInvoice.php`: sem `DeleteWhenMissingModels`, e `FailOnException` para `InvoiceRejected`.
- `app/Jobs/SendClosingReport.php`: está fora de batch e de chain, é despachado pelo `then`, e não precisa de `Batchable`.
- `app/Jobs/SendInvoiceEmail.php`: é o último da chain e não precisa de `Batchable`.
- `app/Models/MonthlyClosing.php`
- `routes/console.php`: `queue:prune-batches`.
