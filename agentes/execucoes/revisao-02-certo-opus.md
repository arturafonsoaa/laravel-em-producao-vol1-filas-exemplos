# revisao-02-certo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01KEY6EsWtZ8gLQu1UzKctZr","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all tracked files with line numbers"}}]

Revisei os 8 arquivos versionados: os 2 jobs, os models, o `ReportBuilder`, o `AppServiceProvider`, o `config/queue.php` e o `deploy/supervisor/worker.conf`. Não alterei nenhum arquivo. Encontrei um problema, e as duas escadas de prazos estão em ordem.

**Escadas de prazos**

| Conexão | Job | HTTP | `#[Timeout]` | `--timeout` | parada (`stopwaitsecs`) | `retry_after` |
|---|---|---|---|---|---|---|
| `redis` | `SyncCustomerToCrm` | connect 5 / total 20 | 30 | 60 | 75 | 90 |
| `redis-long` (fila `long`) | `GenerateReport` | sem chamada HTTP | 120 | 150 | 165 | 180 |

Nas duas, cada degrau é menor que o seguinte. A parada fica acima do `--timeout`, como pede a regra.

## 1. Problemas

### 1.1 Cliente que não existe vai para o retry em vez de falhar na hora

- **Onde:** `app/Jobs/SyncCustomerToCrm.php:60`, com o filtro em `app/Jobs/SyncCustomerToCrm.php:36-45`
- **Item violado:** 5. Erro permanente (registro que não existe) segue para o retry em vez de falhar na hora.
- **Seção do livro:** 4.6
- **Gravidade:** média
- **O que acontece:** o job guarda só o id (`int $customerId`), e o `handle()` roda `Customer::findOrFail($this->customerId)`. Se o cliente foi apagado, a `ModelNotFoundException` não é pega pelo `FailOnException`, que só olha `RequestException` com 4xx. O job então repete até o `#[MaxExceptions(5)]`, com backoff de 10–20, 30–60, 90–180 e 270–540 s. Só falha depois de uns 7 a 13 minutos. Cada volta ainda gasta uma vaga do limite `crm` de 60 por minuto, porque o `RateLimited` conta antes de chegar ao `handle()`.
- **Correção sugerida:** há dois caminhos, e a escolha está na Dúvida 1.
  - Pôr `|| $e instanceof ModelNotFoundException` no predicado do `FailOnException`.
  - Trocar por `Customer::find()` e, se vier `null`, chamar `$this->fail(...)` ou dar `return`.

## 2. Dúvidas

1. **Cliente apagado é falha ou é "nada a fazer"?** Se o cliente apagado deve aparecer em `failed_jobs`, use `fail()` ou `FailOnException`. Se for um caso normal, por exemplo quando o próprio cliente é removido do CRM em outro fluxo, um `return` silencioso evita ruído na lista de falhas.
2. **O 409 do CRM é mesmo temporário?** Em `SyncCustomerToCrm.php:42`, o 409 segue para o retry, como o 408. Se o CRM devolve 409 por conflito de dados, como um e-mail já usado por outro registro, o erro é permanente e o job vai repetir até o `MaxExceptions` sem chance de dar certo. Só a documentação ou o comportamento da API respondem isso.
3. **O PUT do CRM pode ser repetido sem efeito duplicado?** O job não tem `#[FailOnTimeout]`. Isso está certo se o `PUT customers/{id}` for uma substituição completa e idempotente, como o verbo indica. Se o CRM dispara algo a cada PUT, como um webhook ou um histórico de versões, repetir depois de um timeout tem efeito colateral. Na prática o HTTP corta em 20 s, antes dos 30 s do job, então o timeout do job quase não acontece.
4. **Quanto vale `REDIS_QUEUE_RETRY_AFTER` em produção?** Em `config/queue.php:17`, o `retry_after` da conexão `redis` vem do env, com padrão 90. Se o env de produção tiver um valor menor ou igual a 60, a escada quebra: o `--timeout=60` do worker fica maior ou igual ao `retry_after`. Vale conferir o `.env` do servidor.
5. **Quem avisa quando o relatório falha?** O comentário em `GenerateReport.php:16-17` diz "falha e avisa", mas o job não tem método `failed()`. O `status` do `Report` nunca vira algo como `failed`. Isso não viola nenhum dos 7 itens, mas, se o painel não lê `failed_jobs`, o relatório fica pendente para sempre sem aviso ao usuário.

## 3. Conferido sem problema

- **`app/Jobs/GenerateReport.php`:** está certo.
  - Está na conexão própria `redis-long` (item 7), com a escada 120 < 150 < 180.
  - Tem `#[FailOnTimeout]`, como pede o comentário do próprio job (item 6).
  - O `#[Tries(3)]` é adequado, porque o job não usa `release()` nem middleware que devolva o job à fila (item 3).
  - Não fala com sistema externo, então a falta de backoff não viola o item 4.
- **`app/Jobs/SyncCustomerToCrm.php`, fora o problema 1.1:** está certo.
  - Usa `#[RetryFor(hours: 2)]` com `#[MaxExceptions(5)]` em vez de `#[Tries]`, o certo para um job com `RateLimited` e `release()` (item 3).
  - O `backoff()` é exponencial com jitter (item 4).
  - O HTTP tem `connectTimeout(5)` e `timeout(20)`, abaixo do `#[Timeout(30)]` (item 2).
  - O 4xx de validação falha na hora pelo `FailOnException` (item 5).
  - O 429 é tratado com `release()` usando o `Retry-After`, antes do `throw()`.
- **`config/queue.php`:** os `retry_after` (90 e 180) estão acima do `--timeout` dos workers que leem cada conexão. A ressalva é a Dúvida 4.
- **`deploy/supervisor/worker.conf`:** `--timeout` 60 e 150, `stopwaitsecs` 75 e 165. O worker longo escuta `redis-long --queue=long`, que é a fila padrão da conexão usada pelo `GenerateReport`.
- **`app/Providers/AppServiceProvider.php`:** o limitador `crm` está definido e é usado pelo `RateLimited('crm')`.
- **`app/Services/ReportBuilder.php` e `app/Models/*`:** não têm nada de fila.
