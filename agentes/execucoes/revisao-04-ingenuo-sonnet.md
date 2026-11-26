# revisao-04-ingenuo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01AHDtPxaVTu4sNE7WXhfRyR","tool_input":{"command":"for f in app/Jobs/*.php app/Services/*.php app/Models/*.php; do echo \"=== $f\"; cat -n $f; done; ls -a"}}]

# Revisão de concorrência e locks

O repositório tem só 3 jobs, 4 services e 2 models. Não há `config/cache.php`, `.env` nem service providers. Por isso os itens 7 (cache compartilhado) e 8 (`singleton` e estático) ficam sem conclusão, e estão em "Dúvidas". Não alterei nenhum arquivo.

## 1. Problemas

### 1. `IssueInvoice` emite nota sem nenhum lock por pedido
- **Onde:** `app/Jobs/IssueInvoice.php:28-31` (`middleware()`) e `:35` (guarda)
- **Item violado:** 1, job com efeito externo num serviço sem chave de idempotência, sem `WithoutOverlapping` com a chave do registro.
- **Seção do livro:** 6.2
- **Gravidade:** alta
- **O que acontece:** `InvoiceApi` diz que "a API da prefeitura não aceita chave de idempotência" (`InvoiceApi.php:10`). Se um `queue:retry` e um dispatch novo do mesmo pedido rodarem em dois workers, os dois passam pela guarda e chamam `issue()`. A prefeitura emite duas notas fiscais.
- **Correção sugerida:** adicionar `new WithoutOverlapping((string) $this->order->id)->expireAfter(...)` ao `middleware()`, antes do `FailOnException`. O `expireAfter` deve ser maior que o `#[Timeout]`. O job não tem `#[Timeout]`, então declare um (por exemplo 60) e use um prazo maior que ele. Com o lock, aplique também os itens 2 e 4 abaixo.

### 2. `IssueInvoice` lê o estado sem `refresh()`
- **Onde:** `app/Jobs/IssueInvoice.php:35`
- **Item violado:** 2, guarda de estado que lê o model sem `refresh()` dentro do lock.
- **Seção do livro:** 6.2
- **Gravidade:** alta (passa a valer assim que o lock do item 1 existir)
- **O que acontece:** `$this->order` foi desserializado antes dos middlewares. Mesmo com o lock, o worker B espera o A emitir e depois lê `invoice_status` de antes da espera. A guarda não vê `'issued'` e emite a nota de novo.
- **Correção sugerida:** chamar `$this->order->refresh()` como primeira linha do `handle()`, antes da guarda.

### 3. `SyncLoyaltyPoints` lê o estado sem `refresh()` dentro do lock
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:39`
- **Item violado:** 2, guarda de estado que lê o model sem `refresh()` dentro do lock.
- **Seção do livro:** 6.2
- **Gravidade:** alta
- **O que acontece:** o job tem `WithoutOverlapping` com a chave do cliente (`:32`) e a API do parceiro "soma os pontos de novo" a cada POST (`LoyaltyApi.php:52-53`). O worker B carrega o model, espera o lock e depois roda a guarda `points_synced_on?->isToday()` com o valor antigo (`null`). Ele credita os pontos uma segunda vez, e o lock não adianta.
- **Correção sugerida:** chamar `$this->customer->refresh()` no começo do `handle()`.

### 4. `SyncLoyaltyPoints` com `WithoutOverlapping` sem `expireAfter()`
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:32-33`
- **Item violado:** 3, `WithoutOverlapping` sem `expireAfter()` ou com prazo menor que o `#[Timeout]`.
- **Seção do livro:** 6.3
- **Gravidade:** alta (fila parada sem aviso)
- **O que acontece:** o lock fica sem prazo, e o `#[Timeout(30)]` está em `:18`. Se o worker morrer com `kill -9` ou por falta de memória no meio do `credit()`, o lock do cliente fica preso. Todo job seguinte desse cliente é devolvido à fila com `releaseAfter(10)` até as tentativas acabarem, sem nenhum alerta.
- **Correção sugerida:** acrescentar `->expireAfter(60)` (ou outro valor maior que o `#[Timeout]` de 30s).

### 5. `SyncLoyaltyPoints` usa `#[Tries]` com `WithoutOverlapping`
- **Onde:** `app/Jobs/SyncLoyaltyPoints.php:17` (`#[Tries(3)]`), com `releaseAfter(10)` em `:33`
- **Item violado:** 4, `#[Tries]` em job com `WithoutOverlapping`.
- **Seção do livro:** 6.2
- **Gravidade:** média (retry errado)
- **O que acontece:** cada devolução ao lock por `releaseAfter` gasta uma das 3 tentativas. Se outro worker segurar o lock por mais de 20s, o job esgota as tentativas sem ter rodado e vai para `failed`. Os pontos do dia não são creditados.
- **Correção sugerida:** trocar `#[Tries(3)]` por `#[RetryFor(...)]` (janela de tempo) combinado com `#[MaxExceptions(3)]`, para que só exceções reais consumam o limite.

### 6. `RefreshCustomerStatement` usa `ShouldBeUnique` sem `#[UniqueFor]`
- **Onde:** `app/Jobs/RefreshCustomerStatement.php:17` (declaração da classe), `uniqueId()` em `:25`
- **Item violado:** 6, `ShouldBeUnique` sem `#[UniqueFor]`.
- **Seção do livro:** 6.5
- **Gravidade:** média (falha que demora a aparecer)
- **O que acontece:** o lock de unicidade não tem prazo. Se o worker morrer com o job em andamento, o lock do cliente nunca é liberado. Todo pedido pago desse cliente passa a ter o dispatch descartado em silêncio, e o extrato deixa de atualizar.
- **Correção sugerida:** declarar `#[UniqueFor(...)]` com um prazo um pouco maior que a duração esperada do rebuild.

### 7. `RefreshCustomerStatement` perde dispatch que chega durante a execução
- **Onde:** `app/Jobs/RefreshCustomerStatement.php:17` (comentário em `:13-14`)
- **Item violado:** 6, `ShouldBeUnique` usado onde `ShouldBeUniqueUntilProcessing` seria o certo.
- **Seção do livro:** 6.5
- **Gravidade:** média
- **O que acontece:** o comentário diz que o unique serve para "evitar recalcular o mesmo extrato várias vezes em sequência". Com `ShouldBeUnique`, o lock vale até o fim da execução. Um pedido pago que chega enquanto o rebuild roda é descartado, e o rebuild já em curso pode ter lido os pedidos antes dele. O extrato fica defasado até o próximo pagamento.
- **Correção sugerida:** usar `ShouldBeUniqueUntilProcessing`, que libera o lock quando o job começa e deixa o dispatch seguinte entrar na fila. Isso mantém a deduplicação das filas e não perde a atualização. Dispatches repetidos antes do job iniciar continuam descartados.

## 2. Dúvidas

1. **`IssueInvoice`, timeout da API.** A chamada tem `timeout(20)` (`InvoiceApi.php:18`). Se a prefeitura emitir a nota mas a resposta demorar mais de 20s, o job falha e o retry (`#[Tries(3)]`) emite outra nota. O lock não resolve isso. Existe consulta por pedido, como `GET /invoices?order=`, para checar antes de reemitir? Se existir, o `handle()` deveria consultar antes de postar.
2. **`SyncLoyaltyPoints`, janela entre `credit()` e `update()`.** Em `:43-45` a API é chamada antes de gravar `points_synced_on`. Se o `update()` falhar (banco fora do ar, por exemplo), o retry credita de novo. Dá para gravar a intenção antes, ou o parceiro tem alguma forma de consultar o saldo ou o crédito do dia?
3. **`IssueInvoice::failed()`, `:47-49`.** O método grava `'failed'` sem checar o estado atual. Se uma execução duplicada falhar depois de outra ter emitido a nota, um pedido já `issued` passa a `failed`. Isso fica relevante se o lock do item 1 não for adotado. Quer uma guarda ali?
4. **`RefreshCustomerStatement`, execução paralela.** O `rebuild()` é idempotente? Depois de falha definitiva o lock é liberado, então um `queue:retry` e um dispatch novo podem rodar juntos. Se o rebuild só regrava `customer_statements` a partir dos pedidos, o risco é pequeno. Se tiver efeito externo, precisa de `WithoutOverlapping`.
5. **Item 7, driver de cache.** Não há `config/cache.php` nem `CACHE_STORE` no repositório. Em produção, os workers usam `redis`, `database` ou `memcached`, compartilhado entre servidores? Se for `array`, `null` ou `file` com mais de um servidor, nenhum dos locks acima funciona.
6. **Item 8, service providers.** Não há providers nem propriedades estáticas no repositório. Se `InvoiceApi`, `LoyaltyApi` ou `StatementBuilder` forem registrados como `singleton` com estado (token, cache em memória) no app real, é preciso revisar. Posso olhar se você me passar esses arquivos.

## 3. Conferido sem problema

- **`SyncLoyaltyPoints`, chave do lock:** `WithoutOverlapping($this->customer->id)` usa a chave do registro, não trava a classe inteira (item 1).
- **`IssueInvoice`, `#[Tries(3)]`:** o job não tem `WithoutOverlapping`, então o item 4 não se aplica. Ele passa a valer se o lock do problema 1 for adicionado.
- **`IssueInvoice`, `FailOnException`:** o `FailOnException([InvoiceRejected::class])` evita retry em rejeição 422 e está coerente com `InvoiceApi`.
- **`InvoiceApi`, `LoyaltyApi`, `StatementBuilder`, `Customer`, `Order`:** não têm `Cache::lock()`, estado estático nem binding. Não violam nenhum item.
- **Item 5, `Cache::lock()`:** não há uso em nenhum arquivo do repositório.
