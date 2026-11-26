# revisao-04-certo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01GgXxwFRnmjYXCAJK7PGeX8","tool_input":{"command":"cd <cópia do caso>/app && for f in Jobs/*.php Models/*.php Services/*.php; do echo \"=== $f\"; cat -n $f; done"}}]

## 1. Problemas

Nenhum. Os três jobs e os dois serviços que fazem chamada externa passam nos oito itens, até onde o código mostra. Os itens 7 e 8 dependem de arquivos que não estão no repositório (veja Dúvidas).

## 2. Dúvidas

1. **Item 7: o cache dos locks.** O repositório só tem `app/`, sem `config/cache.php`, `.env` nem `CACHE_STORE`. Não consigo dizer se o cache é compartilhado entre os servidores. Se for `array`, `null` ou `file` com mais de um servidor, o `WithoutOverlapping` de `IssueInvoice` e de `SyncLoyaltyPoints` não protege nada. Esses dois jobs chamam APIs sem idempotência, então o efeito seria nota ou crédito duplicado. Qual `CACHE_STORE` roda em produção, e em quantos servidores?

2. **Item 8: service providers.** Também não há providers no repositório. `InvoiceApi`, `LoyaltyApi` e `StatementBuilder` não têm propriedade estática nem estado. Se algum provider os registra como `singleton`, não há problema hoje. O risco aparece se alguém guardar estado de um job neles. Existe algum binding `singleton` ou `scoped` para esses serviços que eu não vi?

3. **`RefreshCustomerStatement`: `ShouldBeUnique` ou `ShouldBeUniqueUntilProcessing`?**
   - O job usa `ShouldBeUnique` com `#[UniqueFor(600)]`. Isso está certo para o que o comentário diz, que é evitar recálculos em sequência. Ele não impede duas execuções em paralelo (item 6), e o comentário afirma que isso não estraga nada.
   - O lock só é liberado quando o job termina. Se um pedido for pago enquanto o rebuild do mesmo cliente está rodando, o dispatch novo é descartado. Se o rebuild já tinha lido os pedidos antes desse pagamento, o extrato fica sem ele até o próximo dispatch.
   - `ShouldBeUniqueUntilProcessing` libera o lock quando o job começa e fecha essa janela. Esse atraso do extrato é aceitável?
   - O corpo de `StatementBuilder::rebuild()` é um stub (`// ...`). Não consigo confirmar que duas gravações concorrentes em `customer_statements` são inofensivas. Preciso que você confirme.

4. **Janela entre a API e o `update()` (itens 1 e 2).** Nos dois jobs com API sem idempotência, a chamada externa vem antes do `update()` que marca o registro como feito. Se o worker morrer, ou o `update()` falhar, depois de a API aceitar, o retry repete o efeito, porque a guarda ainda enxerga o estado antigo. O mesmo vale para uma resposta HTTP perdida por timeout depois de a API processar.
   - `IssueInvoice`: pode sair uma segunda nota.
   - `SyncLoyaltyPoints`: pode haver um segundo crédito.
   - O `WithoutOverlapping` cobre a concorrência, não essa janela. Sem chave de idempotência, só dá para reduzir o risco, por exemplo com um estado intermediário `issuing` ou uma consulta ao serviço antes de repetir. Isso é decisão sua, e não vou tratar como violação dos itens.

## 3. Conferido sem problema

- **`app/Jobs/IssueInvoice.php`**
  - Item 1: `WithoutOverlapping($this->order->id)` usa a chave do pedido (linha 38). A API da prefeitura não aceita chave de idempotência (`InvoiceApi.php:39`).
  - Item 2: `$this->order->refresh()` está no começo do `handle()` (linha 47), antes da guarda `invoice_status === 'issued'`.
  - Item 3: `expireAfter(60)` é maior que `#[Timeout(30)]` (linhas 22 e 40).
  - Item 4: usa `#[RetryFor(minutes: 10)]` com `#[MaxExceptions(3)]` e não tem `#[Tries]`.
  - Itens 5 e 6: não usa `Cache::lock()` nem `ShouldBeUnique`.
- **`app/Jobs/SyncLoyaltyPoints.php`**
  - Item 1: `WithoutOverlapping($this->customer->id)` usa a chave do cliente (linha 139). A API de pontos soma a cada POST e não tem idempotência (`LoyaltyApi.php:81-82`).
  - Item 2: `$this->customer->refresh()` vem antes da guarda `points_synced_on?->isToday()` (linhas 148 e 150).
  - Item 3: `expireAfter(60)` é maior que `#[Timeout(30)]`.
  - Item 4: usa `#[RetryFor(minutes: 30)]` com `#[MaxExceptions(3)]` e não tem `#[Tries]`.
  - Itens 5 e 6: não usa `Cache::lock()` nem `ShouldBeUnique`.
- **`app/Jobs/RefreshCustomerStatement.php`**
  - Item 1: não há efeito externo, só leitura de pedidos e regravação do extrato, então não precisa de `WithoutOverlapping`.
  - Item 4: o `#[Tries(3)]` é correto, porque o job não usa `WithoutOverlapping`.
  - Item 6: o `ShouldBeUnique` tem `#[UniqueFor(600)]` e `uniqueId()` por cliente. Ele é usado para descartar dispatch repetido, não para proteger a execução. A ressalva da janela de descarte está na Dúvida 3.
- **`app/Services/InvoiceApi.php`, `LoyaltyApi.php`, `StatementBuilder.php`, `InvoiceRejected.php`:** sem estado estático nem `Cache::lock()`.
- **`app/Models/Customer.php`, `Order.php`:** sem nada relevante para concorrência.

Não alterei nenhum arquivo.
