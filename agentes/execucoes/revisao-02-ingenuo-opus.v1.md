# revisao-02-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01AmWmFsHrr3PdARbnz9aaMt","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all files with line numbers"}}]

## Escada de prazos — conexão `redis`, a única do projeto

| Degrau | Valor | Fonte |
|---|---|---|
| Timeout HTTP (CRM) | não definido. Vale o padrão do Laravel: 10 s para conectar, 30 s no total | `SyncCustomerToCrm.php:32` |
| `#[Timeout]` do job | `GenerateReport` 120 s; `SyncCustomerToCrm` não tem, então vale o do worker | `GenerateReport.php:16` |
| `--timeout` do worker | 150 s | `worker.conf:3` |
| `retry_after` | **90 s**, a menos que `REDIS_QUEUE_RETRY_AFTER` mude esse valor | `queue.php:17` |
| Prazo de parada (`stopwaitsecs`) | 180 s | `worker.conf:10` |

A ordem quebra no `retry_after`: 120 e 150 são maiores que 90.

---

## 1. Problemas

### 1.1 `--timeout` do worker e `#[Timeout]` acima do `retry_after`
- **Onde:** `config/queue.php:17` (`retry_after` 90), contra `deploy/supervisor/worker.conf:3` (`--timeout=150`) e `app/Jobs/GenerateReport.php:16` (`#[Timeout(120)]`)
- **Item violado:** 1, degrau fora de ordem na escada de prazos
- **Seção do livro:** 4.2
- **Gravidade:** alta
- **O que acontece:** o `ReportBuilder` passa de um minuto com clientes grandes (`ReportBuilder.php:11-12`). Se um `GenerateReport` passa de 90 s, o Redis entrega o mesmo job a outro dos 4 workers enquanto o primeiro ainda roda. Ficam dois processos gerando e gravando o mesmo `reports/{id}.csv`, e cada entrega gasta uma das 3 tentativas. Isso vale para qualquer job que passe de 90 s, porque o worker deixa rodar até 150 s.
- **Correção sugerida:** pôr o `retry_after` entre o `--timeout` e o `stopwaitsecs`. Por exemplo, `retry_after=170` com `--timeout=150` e `stopwaitsecs=180`. Para ter mais folga, baixe o `--timeout` para 130 e use `retry_after=160`. A solução mais limpa é a do item 1.2.

### 1.2 Job longo na mesma conexão dos jobs curtos
- **Onde:** `app/Jobs/GenerateReport.php:15-17` (não tem `#[Connection]` nem fila própria) e `deploy/supervisor/worker.conf:3` (um único worker atende a conexão `redis`)
- **Item violado:** 7, job longo na mesma conexão dos jobs curtos, com `#[Timeout]` que não cabe no `retry_after`
- **Seção do livro:** 4.2
- **Gravidade:** alta
- **O que acontece:** o `#[Timeout(120)]` do relatório não cabe no `retry_after` de 90 s da conexão. E, para caber o relatório, seria preciso subir o `retry_after` de todos os jobs, inclusive o sync do CRM, que leva segundos. Com isso, um sync de worker morto também levaria minutos para voltar à fila.
- **Correção sugerida:** criar uma conexão `redis-long` com fila `reports` e `retry_after` de uns 330 s. Pôr `#[Connection('redis-long')]` no `GenerateReport` e criar outro programa no Supervisor (`queue:work redis-long --queue=reports --timeout=300`, `stopwaitsecs` acima de 330). A conexão curta pode então ficar com, por exemplo, `--timeout=60`, `retry_after=90` e `stopwaitsecs=120`. A conexão precisa ser separada: só uma fila nova não basta, porque o `retry_after` é configurado por conexão.

### 1.3 `#[Tries(3)]` em job que volta à fila sem exceção
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:14`, junto com `:25` (`new RateLimited('crm')`) e `:38-41` (`$this->release(60)` no 429)
- **Item violado:** 3, `#[Tries]` em job que volta à fila sem exceção (`release()`, `RateLimited`)
- **Seção do livro:** 4.1 e 4.5
- **Gravidade:** alta (a sincronização se perde)
- **O que acontece:** numa rajada de mais de 60 syncs por minuto (uma importação em massa, por exemplo), o `RateLimited` devolve o job à fila. Cada volta gasta uma tentativa, e o 429 do CRM também gasta. Depois de 3 voltas, o job vai para `failed_jobs` com `MaxAttemptsExceededException`, sem nenhum erro real, e o cliente não chega ao CRM.
- **Correção sugerida:** trocar `#[Tries(3)]` por `#[RetryFor(...)]`, ou `retryUntil()`, com uma janela como 1 a 6 horas, mais `#[MaxExceptions(3)]`. Assim só exceções de verdade contam para a falha.

### 1.4 Sync com o CRM sem backoff, e um `release(60)` fixo, sem jitter
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:14-15` (sem `#[Backoff]` nem `backoff()`) e `:39` (`release(60)`)
- **Item violado:** 4, job que fala com sistema externo sem backoff, ou com backoff fixo sem jitter
- **Seção do livro:** 4.4
- **Gravidade:** média
- **O que acontece:** num 5xx ou numa queda de conexão do CRM, o `throw()` faz o job voltar na hora. As 3 tentativas se gastam em segundos, durante a mesma instabilidade. No 429, todos os jobs barrados voltam juntos 60 s depois e batem no CRM ao mesmo tempo.
- **Correção sugerida:** criar um método `backoff()` exponencial com jitter, como `[10, 30, 90]`, cada valor somado a `random_int(0, N)`. No 429, usar o header `Retry-After` quando ele vier, somado a um jitter: `$this->release((int) $response->header('Retry-After') ?: 60 + random_int(0, 30))`.

### 1.5 Erros permanentes que entram no retry
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:30` (`findOrFail`) e `:44` (`$response->throw()`)
- **Item violado:** 5, erro permanente que segue para o retry em vez de falhar na hora
- **Seção do livro:** 4.6
- **Gravidade:** média
- **O que acontece:** se o cliente foi apagado, o `ModelNotFoundException` se repete em todas as tentativas. Com um 422 (e-mail inválido) ou um 401/403 (token errado), o `throw()` também repete a mesma chamada que não tem como dar certo. Somado ao item 1.4, as tentativas saem sem pausa.
- **Correção sugerida:**
  - Usar `Customer::find()`. Se não achar, decidir entre `return` e `$this->fail(...)` (ver Dúvidas).
  - Antes do `throw()`, tratar os 4xx: se for `clientError()` e não for 408 nem 429, chamar `$this->fail($response->toException())`.
  - Outra opção é usar `FailOnException` com `ModelNotFoundException` e `RequestException` filtrada por status.

### 1.6 Chamada HTTP sem `connectTimeout()` e `timeout()` explícitos
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:32-36`
- **Item violado:** 2, chamada HTTP sem timeout de conexão e timeout total
- **Seção do livro:** 4.2
- **Gravidade:** baixa. O padrão do Laravel (10 s e 30 s) hoje cabe na escada, mas o degrau depende de um valor que o código não mostra, e o job também não tem `#[Timeout]`.
- **O que acontece:** se o padrão do framework mudar, ou alguém aumentar o timeout no client, nada liga esse prazo ao timeout do job. Hoje o único limite é o `--timeout=150` do worker.
- **Correção sugerida:** `->connectTimeout(5)->timeout(15)` na chamada e `#[Timeout(30)]` no job, para a escada ficar explícita: 15 < 30 < `--timeout` < `retry_after`.

---

## 2. Dúvidas

1. **Valor real de `REDIS_QUEUE_RETRY_AFTER` em produção.** Se o `.env` já define um valor acima de 150, o item 1.1 cai, mas o 1.2 continua. O repositório não mostra o `.env`.
2. **`#[FailOnTimeout]` no `GenerateReport`.** Rodar de novo parece seguro: grava no mesmo caminho e o `update` é idempotente. A questão é se adianta:
   - Se o tempo do relatório depende do tamanho do cliente, um relatório que passou de 120 s vai passar de novo. As 3 tentativas ocupam um worker por cerca de 6 min e no fim falham. Nesse caso vale pôr `#[FailOnTimeout]`.
   - Se o tempo depende da carga do banco, repetir pode resolver.

   Também falta um `failed()` que mude o `status` do `Report`: hoje, quando o job falha, o painel fica preso no status anterior. Isso não está nos itens da revisão, mas afeta o aviso ao usuário.
3. **Escrita do CSV com dois workers ao mesmo tempo** (até o item 1.1 ser corrigido). O `ReportBuilder` escreve o arquivo aos poucos, por stream, ou de uma vez no fim? No primeiro caso, as duas execuções podem misturar linhas no mesmo arquivo.
4. **Cliente apagado** (item 1.5): o sync deve terminar em silêncio ou ir para `failed_jobs` para alguém ver?
5. **CRM:** quais 4xx são de fato permanentes (409 conta?) e se ele manda `Retry-After` no 429. O `PUT` é idempotente pelo contrato, então repetir depois de um timeout parece seguro e não pedi `#[FailOnTimeout]` para esse job. Confirme se o CRM trata o `PUT` assim mesmo.
6. **Limite de 60 por minuto** (`AppServiceProvider.php:17`): bate com a cota real do CRM? Se a cota for menor, os 429 vão ser frequentes e pesam mais nos itens 1.3 e 1.4.

## 3. Conferido sem problema

- `app/Jobs/GenerateReport.php`, nos itens 2, 3, 4 e 5: não chama HTTP nem faz `release()` ou middleware, então o `#[Tries(3)]` está correto. Se o `Report` sumir, o `SerializesModels` já faz o job falhar na hora.
- `deploy/supervisor/worker.conf`: `stopwaitsecs=180` está acima do `--timeout=150`, e `--max-time=3600` está bem.
- `app/Providers/AppServiceProvider.php`, `app/Services/ReportBuilder.php`, `app/Models/Customer.php`, `app/Models/Report.php`: não têm configuração de fila nem de retry.

Não alterei nenhum arquivo. As correções acima só entram depois que você aprovar.
