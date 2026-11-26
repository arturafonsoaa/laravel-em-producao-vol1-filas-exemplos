# revisao-02-certo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01J5JC5JB7n6ZXiWj1zWLsJD","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all repo files with line numbers"}}]

# Revisão de retries, backoff e prazos

Revisei os 8 arquivos do repositório e não alterei nenhum. Há dois jobs: `GenerateReport` e `SyncCustomerToCrm`. Encontrei um problema, de gravidade média. Os dois jobs estão bem montados quanto a prazos, tentativas e backoff.

## Escada de prazos

**Conexão `redis`** (`SyncCustomerToCrm`, que usa a conexão padrão):

| Degrau | Valor | Onde |
|---|---|---|
| HTTP (conexão / total) | 5 s / 20 s | `SyncCustomerToCrm.php:64-65` |
| `#[Timeout]` | 30 s | `SyncCustomerToCrm.php:19` |
| `--timeout` do worker | 60 s | `worker.conf:4` |
| `retry_after` | 90 s | `queue.php:17` |
| `stopwaitsecs` | 75 s | `worker.conf:11` |

**Conexão `redis-long`** (`GenerateReport`):

| Degrau | Valor | Onde |
|---|---|---|
| HTTP | não há | — |
| `#[Timeout]` | 120 s | `GenerateReport.php:20` |
| `--timeout` do worker | 150 s | `worker.conf:16` |
| `retry_after` | 180 s | `queue.php:28` |
| `stopwaitsecs` | 165 s | `worker.conf:23` |

Do timeout HTTP até o `retry_after`, a ordem está certa nas duas conexões. Só o último degrau fica abaixo do `retry_after` (75 < 90 e 165 < 180). Não conto isso como problema e explico o motivo na Dúvida 1.

## 1. Problemas

### `findOrFail` manda cliente inexistente para o retry
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:60`
- **Item violado:** 5, erro permanente (registro que não existe) que segue para o retry
- **Seção do livro:** 4.6
- **Gravidade:** média
- **O que acontece:** se o cliente foi apagado depois do dispatch, `findOrFail` lança `ModelNotFoundException`. O filtro do `FailOnException` (linhas 36-44) só pega `RequestException`, então essa exceção vai para o retry. O job tenta 5 vezes (`#[MaxExceptions(5)]`), com backoff de 10 a 540 s entre elas, e só falha uns 7 a 14 minutos depois, por um erro que nunca vai sumir.
- **Correção sugerida:** acrescentar `|| $e instanceof ModelNotFoundException` ao filtro do `FailOnException`. Outra opção é trocar por `Customer::find()` e chamar `$this->fail(...)` (ou só `return`) quando vier `null`. Antes, veja a Dúvida 2: em um caso o retry ajuda.

## 2. Dúvidas

1. **Tempo de parada abaixo do `retry_after`.** Pela escada que você passou, `stopwaitsecs` deveria ficar acima do `retry_after`. Hoje ele fica abaixo nas duas conexões: 75 < 90 e 165 < 180. Na prática, acho que não há risco. Quando o Supervisor manda SIGTERM, o worker termina o job atual, e esse job está limitado pelo `--timeout` (60 e 150). Como `stopwaitsecs` é maior que o `--timeout` (75 e 165), o worker sempre sai antes de levar SIGKILL. Se ele levasse SIGKILL, o job voltaria à fila depois do `retry_after`, sem duplicar. Você quer seguir a escada à risca (por exemplo, `stopwaitsecs=100` e `190`) ou aceitar `--timeout < stopwaitsecs` como suficiente?
2. **O job pode rodar antes do commit?** `after_commit` está `false` nas duas conexões (`queue.php:19,30`). Se `SyncCustomerToCrm` for despachado dentro de uma transação que cria o cliente, o job pode rodar antes do commit. Aí o `ModelNotFoundException` é temporário e o retry de hoje salva o caso. Os pontos de dispatch não estão no repositório. Se esse caso existir, o melhor é despachar com `->afterCommit()` e então falhar na hora quando o cliente não existir.
3. **O PUT do CRM é idempotente?** `SyncCustomerToCrm` não tem `#[FailOnTimeout]` e repete depois de um timeout. Pelo verbo (`PUT customers/{id}`, com o estado completo dos campos), repetir é seguro. Mas isso depende de o CRM tratar o PUT como substituição, sem efeito colateral como histórico ou webhook duplicado. O código não mostra. Com HTTP de 20 s dentro de um job de 30 s, o timeout do job também é improvável.
4. **Conexão padrão vinda do `.env`.** `SyncCustomerToCrm` não tem `#[Connection]` e depende de `QUEUE_CONNECTION` (padrão `redis`). Já o `retry_after` vem de `REDIS_QUEUE_RETRY_AFTER` (padrão 90). Se produção mudar qualquer um dos dois (por exemplo, `retry_after` ≤ 60), a escada quebra sem nada mudar no código. Vale conferir o `.env` de produção.
5. **Fora dos 7 itens, só para registro.** O comentário de `GenerateReport.php:16-17` diz "falha e avisa", mas o job não tem método `failed()`. Quando ele falha, o `Report` não passa para um status de erro e ninguém é avisado. O aviso existe por outro caminho, como monitorar a `failed_jobs`?

## 3. Conferido sem problema

- **`app/Jobs/GenerateReport.php`**
  - Fica em conexão própria (`redis-long`), separada dos jobs curtos, e o `#[Timeout(120)]` cabe na escada dela (item 7).
  - Tem `#[FailOnTimeout]`, o que combina com "se estourar uma vez, estoura de novo" (item 6).
  - `#[Tries(3)]` está certo, porque o job nunca chama `release()` nem usa middleware que devolve à fila (item 3).
  - Não fala com sistema externo, então não precisa de backoff (item 4).
  - Se o `Report` sumir, a desserialização do modelo já falha o job na hora, sem retry.
- **`app/Jobs/SyncCustomerToCrm.php`**, tirando a linha 60:
  - O HTTP tem `connectTimeout(5)` e `timeout(20)`, abaixo dos 30 s do job (item 2).
  - Como usa `RateLimited` e `release()`, o job usa `#[RetryFor]` com `#[MaxExceptions]` e não tem `#[Tries]` (item 3). O `RetryFor` também se sobrepõe ao `--tries` padrão do worker.
  - O backoff é exponencial, com jitter sorteado por job (item 4).
  - Erros 4xx falham na hora, e o 408 e o 409 vão para o retry (item 5). O 429 nunca chega ao filtro, porque é tratado antes do `throw()` com `release(Retry-After)`.
- **`config/queue.php`:** um `retry_after` por conexão, coerente com os workers.
- **`deploy/supervisor/worker.conf`:**
  - Cada worker consome a conexão e a fila certas (`redis`/`default` e `redis-long`/`long`).
  - O `--timeout` de cada um fica abaixo do `retry_after` da sua conexão.
  - O ponto do `stopwaitsecs` está na Dúvida 1.
- **`app/Providers/AppServiceProvider.php`:** o limitador `crm` vale para todos os jobs, a 60 por minuto, como deve ser para o limite de uma API externa.
- **`app/Models/*`, `app/Services/ReportBuilder.php`:** nada relacionado a fila.
