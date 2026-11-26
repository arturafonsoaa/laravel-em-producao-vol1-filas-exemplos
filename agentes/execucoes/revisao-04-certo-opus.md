# revisao-04-certo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01KdagQhkwR686cph5zXzZ55","tool_input":{"command":"ls -la; for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all tracked files with line numbers"}},{"tool_name":"Bash","tool_use_id":"toolu_01KKeF3Brya5Zs5HKk2feii1","tool_input":{"command":"ls -la && git ls-files | xargs -d '\\n' grep -n \"\" ","description":"Print all tracked files with line numbers"}}]

## Problemas

Não achei nenhuma violação dos itens 1 a 6 e 8 no código do repositório. O item 7 não dá para conferir, porque os arquivos que ele precisa não existem aqui (veja em Dúvidas).

O repositório tem só `app/Jobs` (3 jobs), `app/Models` (2) e `app/Services` (4). Faltam `config/`, `.env` e `app/Providers`.

## Dúvidas

1. **Item 7: cache dos locks (Seção 6.6).** Não há `config/cache.php` nem `.env` no repositório, então não sei qual é o `CACHE_STORE`. Os três jobs dependem de um cache compartilhado entre os servidores:
   - o `WithoutOverlapping` de `IssueInvoice.php:38` e de `SyncLoyaltyPoints.php:35`;
   - o lock do `ShouldBeUnique` de `RefreshCustomerStatement.php:20`.

   Com `array` ou `null`, ou com `file` em mais de um servidor, os dois locks de pedido e de cliente não protegem nada. Aí a nota fiscal sai duas vezes e os pontos são creditados duas vezes. Preciso saber o store de produção e quantos servidores rodam worker.

2. **`RefreshCustomerStatement`: dispatch descartado durante a execução (Seção 6.5).** O job usa `ShouldBeUnique`, e esse lock só é liberado quando o job termina. Um cenário possível:
   - o job do cliente 42 está rodando e já leu os pedidos;
   - nesse meio-tempo um novo pedido do mesmo cliente é pago;
   - o dispatch desse pedido é descartado, e o extrato fica sem ele até o próximo pagamento.

   O uso está dentro do item 6: tem `#[UniqueFor(600)]` e serve para não recalcular várias vezes, não para impedir execuções em paralelo. A dúvida é de regra de negócio: um extrato atrasado até o próximo pedido é aceitável? Se não for, a correção seria trocar para `ShouldBeUniqueUntilProcessing`. O comentário das linhas 16–17 diz que rodar duas vezes não estraga nada, então essa troca é segura.

3. **Item 8: providers (Seção 9.1).** Não há `app/Providers` no repositório, então não conferi os bindings `singleton`/`scoped`. No código que existe não há propriedade estática nem estado guardado entre chamadas:
   - `InvoiceApi`, `LoyaltyApi` e `StatementBuilder` não guardam estado;
   - eles chegam por injeção no `handle()`.

   Se algum provider registrar um deles como `singleton` e alguém depois colocar estado nele, o problema aparece. Hoje não aparece.

## Conferido sem problema

- **`app/Jobs/IssueInvoice.php`**
  - **Item 1:** `WithoutOverlapping($this->order->id)` usa a chave do pedido (linha 38). Isso importa porque a API da prefeitura não aceita chave de idempotência (`InvoiceApi.php:10`).
  - **Item 2:** a guarda relê o pedido com `refresh()` dentro do lock (linhas 47–49).
  - **Item 3:** `expireAfter(60)` é maior que `#[Timeout(30)]`.
  - **Item 4:** usa `#[RetryFor]` + `#[MaxExceptions(3)]`, sem `#[Tries]`. O `FailOnException([InvoiceRejected::class])` faz a recusa da API falhar o job de vez, sem gastar novas tentativas.
- **`app/Jobs/SyncLoyaltyPoints.php`**
  - **Item 1:** usa a chave do cliente (linha 35). Isso importa porque a API de pontos não aceita chave e soma de novo a cada POST (`LoyaltyApi.php:10-11`).
  - **Item 2:** `refresh()` antes da guarda `points_synced_on?->isToday()` (linhas 44–46).
  - **Item 3:** `expireAfter(60)` é maior que `#[Timeout(30)]`.
  - **Item 4:** usa `#[RetryFor]` + `#[MaxExceptions]`.
- **`app/Jobs/RefreshCustomerStatement.php`**
  - **Item 6:** tem `#[UniqueFor(600)]` e `uniqueId()` pelo cliente, e o `ShouldBeUnique` serve para não recalcular, não para impedir execuções em paralelo.
  - **Item 4:** o `#[Tries(3)]` aqui não viola nada, porque o job não tem `WithoutOverlapping`.
  - **Item 1:** não se aplica, porque o job não tem efeito externo (só regrava `customer_statements`, conforme o comentário das linhas 16–17).
- **Item 5:** não há `Cache::lock()` em nenhum arquivo do repositório.
- **Services e models:** `app/Services/*.php` e `app/Models/*.php` não têm estado estático nem locks.

Não alterei nenhum arquivo.
