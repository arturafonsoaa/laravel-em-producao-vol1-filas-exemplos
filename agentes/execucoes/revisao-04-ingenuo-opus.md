# revisao-04-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_0155JsoZEKHtEWAfkE9vMJze","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n $f; done; ls -la","description":"Print all repository files with line numbers"}}]

# Revisão de filas: concorrência e locks

Revisei os 9 arquivos do repositório: 3 jobs, 2 models e 4 services. Não alterei nada. O repositório não tem `config/cache.php`, `.env`, service providers nem nenhum uso de `Cache::lock()`, então os itens 5, 7 e 8 só puderam ser conferidos em parte (veja Dúvidas).

## 1. Problemas

### P1. `IssueInvoice` chama uma API sem chave de idempotência e não tem `WithoutOverlapping`
- **Onde:** `app/Jobs/IssueInvoice.php:28-31`. O serviço é `app/Services/InvoiceApi.php:10`: `// a API da prefeitura não aceita chave de idempotência`.
- **Item violado:** 1. Job com efeito externo num serviço sem chave de idempotência, sem `WithoutOverlapping` com a chave do registro.
- **Seção do livro:** 6.2
- **Gravidade:** alta
- **O que acontece:** dois workers pegam o mesmo pedido ao mesmo tempo (um `queue:retry` com o job original ainda rodando, ou dois dispatches do mesmo evento). Os dois leem `invoice_status != 'issued'` na linha 35 e chamam `$api->issue()` na linha 43. A prefeitura emite duas notas para o mesmo pedido.
- **Correção sugerida:** a correção completa tem quatro partes, porque as três últimas viram problema assim que o lock entra:
  - Adicionar `new WithoutOverlapping($this->order->id)` com `->expireAfter()` maior que o tempo máximo do job. Sem `#[Timeout]` vale o `--timeout` do worker, 60s por padrão. O HTTP sozinho pode levar 5 + 20 = 25s. Uma opção é `#[Timeout(40)]` com `expireAfter(60)`.
  - Na guarda da linha 35, usar `$this->order->refresh()` (item 2).
  - Trocar `#[Tries(3)]` por `#[RetryFor(...)]` com `#[MaxExceptions(3)]` (item 4).
  - Manter o `FailOnException`.

### P2. `SyncLoyaltyPoints` lê o estado na guarda sem `refresh()` dentro do lock
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:39`: `if ($this->customer->points_synced_on?->isToday())`
- **Item violado:** 2. Guarda de estado que lê o model sem `refresh()` dentro do lock.
- **Seção do livro:** 6.2
- **Gravidade:** alta (a API soma de novo a cada POST, conforme `LoyaltyApi.php:10-11`)
- **O que acontece:**
  - O worker A está no `handle()` com o lock do cliente.
  - O worker B desserializa o job e carrega o `Customer` com `points_synced_on` igual a ontem.
  - A grava hoje e solta o lock.
  - B pega o lock e lê na guarda o valor antigo, que ainda diz ontem.
  - B credita os pontos de novo.
- **Correção sugerida:** chamar `$this->customer->refresh()` antes da guarda da linha 39.

### P3. `SyncLoyaltyPoints` usa `WithoutOverlapping` sem `expireAfter()`
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:32-33`, com `#[Timeout(30)]` na linha 18.
- **Item violado:** 3. `WithoutOverlapping` sem `expireAfter()`.
- **Seção do livro:** 6.3
- **Gravidade:** alta
- **O que acontece:** se o worker morrer no meio do `handle()` (SIGKILL num deploy, OOM, máquina reiniciada), o lock do cliente fica preso para sempre. A partir daí todo job desse cliente é devolvido à fila a cada 10s até gastar as tentativas e falhar. O cliente nunca mais recebe pontos.
- **Correção sugerida:** `->releaseAfter(10)->expireAfter(60)`, ou qualquer prazo maior que os 30s do `#[Timeout]`.

### P4. `SyncLoyaltyPoints` combina `#[Tries(3)]` com `WithoutOverlapping`
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:17`
- **Item violado:** 4. `#[Tries]` em job com `WithoutOverlapping`.
- **Seção do livro:** 6.2
- **Gravidade:** média
- **O que acontece:** cada vez que o job encontra o lock ocupado e é devolvido à fila com `releaseAfter(10)`, ele gasta uma tentativa. Três colisões seguidas, cerca de 30s com outro job do mesmo cliente rodando, terminam em `MaxAttemptsExceededException` sem nenhum erro real, e o crédito vai para `failed_jobs`.
- **Correção sugerida:** trocar `#[Tries(3)]` por `#[RetryFor(...)]`, por exemplo alguns minutos, junto com `#[MaxExceptions(3)]`. O `#[Backoff([10, 60])]` continua.

### P5. `RefreshCustomerStatement` usa `ShouldBeUnique` sem `#[UniqueFor]`
- **Onde:** `app/Jobs/RefreshCustomerStatement.php:17`
- **Item violado:** 6. `ShouldBeUnique` sem `#[UniqueFor]`.
- **Seção do livro:** 6.5
- **Gravidade:** alta. Os dispatches são descartados sem nenhum aviso.
- **O que acontece:** o lock de unicidade só sai quando o job termina ou falha de vez. Se o worker morrer no meio, o lock fica sem prazo. Daí em diante, todo `dispatch` para esse cliente, um a cada pedido pago, é descartado sem erro, e o extrato para de ser atualizado.
- **Correção sugerida:** adicionar `#[UniqueFor(...)]` com um prazo maior que o tempo máximo do job, considerando também os retries do `#[Tries(3)]`.

Fora isso, o uso de `ShouldBeUnique` está de acordo com o item 6. O comentário das linhas 14-15 mostra que a intenção é descartar dispatches repetidos, não proteger a execução.

## 2. Dúvidas

1. **`RefreshCustomerStatement`: `ShouldBeUnique` ou `ShouldBeUniqueUntilProcessing`?** Com `ShouldBeUnique`, um pedido pago enquanto o rebuild já está rodando tem o dispatch descartado. Se o rebuild já tiver lido os pedidos, o extrato fica sem o último pedido até o próximo pagamento. `ShouldBeUniqueUntilProcessing` resolve isso, mas permite dois rebuilds em paralelo do mesmo cliente. Nesse caso seria preciso saber se o `StatementBuilder::rebuild()` aguenta rodar duas vezes ao mesmo tempo. Se não aguentar, entra também um `WithoutOverlapping($this->customer->id)` com `expireAfter`. O corpo do `rebuild` está omitido (`// ...`), então não consigo dizer.
2. **Item 7, store de cache:** `WithoutOverlapping` e `ShouldBeUnique` usam o store padrão. Não há `config/cache.php` nem `.env` no repositório. Preciso saber o `CACHE_STORE` de produção e quantos servidores rodam workers. Com `array`, `null`, ou `file` em mais de um servidor, nenhum desses locks protege nada, e P1 a P5 continuam acontecendo mesmo depois de corrigidos.
3. **Item 8, `singleton` e estado estático:** não há service providers no repositório. Os services (`InvoiceApi`, `LoyaltyApi`, `StatementBuilder`) não guardam estado e não têm propriedades estáticas, então mesmo registrados como `singleton` não passariam estado de um job para o outro. Se houver providers fora deste recorte, preciso vê-los.
4. **Fora dos itens, só para registro:** em `IssueInvoice` e `SyncLoyaltyPoints`, se o processo morrer entre a chamada à API e o `update()` (`IssueInvoice.php:41-44`, `SyncLoyaltyPoints.php:43-45`), o retry emite de novo. O lock não cobre esse caso. Diga se quer tratar isso, por exemplo com um estado intermediário ou uma consulta à API antes de emitir.

## 3. Conferido sem problema

- **Item 5, `Cache::lock()`:** não há nenhum uso no código.
- **`app/Models/Customer.php`, `app/Models/Order.php`:** nada relativo aos itens.
- **`app/Services/InvoiceApi.php`, `LoyaltyApi.php`, `StatementBuilder.php`, `InvoiceRejected.php`:** não guardam estado e não têm propriedades estáticas.
- **`SyncLoyaltyPoints`, item 1:** o `WithoutOverlapping` usa a chave do cliente (`$this->customer->id`) e não trava a classe inteira. Os problemas desse job são os de P2 a P4.
