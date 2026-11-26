# revisao-02-certo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_014Tk4Fjw5MgpzUwLckHERyW","tool_input":{"command":"for f in app/Jobs/*.php config/queue.php deploy/supervisor/worker.conf app/Services/ReportBuilder.php app/Providers/AppServiceProvider.php; do echo \"=== $f\"; cat -n $f; done"}}]

## Problemas

### 1. `Customer::findOrFail` volta para o retry quando o cliente não existe
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:99`. O filtro do `FailOnException` está em `:75-84`.
- **Item violado:** 5. Erro permanente (registro que não existe) que segue para o retry em vez de falhar na hora.
- **Seção do livro:** 4.6
- **Gravidade:** média
- **O que acontece:** o job recebe só o `int $customerId`, então o Laravel não trata o registro apagado por conta própria. Se o cliente for removido entre o dispatch e a execução, o `findOrFail` lança `ModelNotFoundException`. O closure do `FailOnException` só reconhece `RequestException` com 4xx. Esse erro entra no retry, com backoff de 10 a 270 s mais jitter, até estourar `#[MaxExceptions(5)]` (ou 2 h de `#[RetryFor]`). O registro continua sem existir, então o job gasta cinco tentativas e só então vai para `failed_jobs`.
- **Correção sugerida:** acrescentar `|| $e instanceof ModelNotFoundException` ao closure do `FailOnException`. Se um cliente apagado não for erro para vocês, troque por `Customer::find()` e `return` quando vier `null`.

## Dúvidas

1. **Falha de `GenerateReport` sem aviso.**
   - O comentário em `GenerateReport.php:16-17` diz "falha e avisa em vez de repetir". A classe não tem `failed()` e nenhum outro arquivo atualiza o `status` do `Report`.
   - Depois do timeout, o relatório pode ficar parado em "pendente" no painel. Isso não é um dos sete itens, então não listei como problema.
   - Decisão sua: existe um `failed()` ou listener de `JobFailed` fora deste repositório? Se não, vale incluir esse tratamento?
2. **`#[Tries(3)]` do `GenerateReport` sem backoff.**
   - O `build()` pode falhar por outro motivo que não timeout, como disco ou banco. Nesse caso as três tentativas rodam em sequência, sem espera.
   - O `ReportBuilder` não fala com sistema externo, então o item 4 não se aplica. Um `#[Backoff]` curto é opcional.
3. **`REDIS_QUEUE_RETRY_AFTER` vem do `.env`.**
   - O padrão é 90, acima do `--timeout=60`, e a escada está certa nesse valor.
   - O `.env` de produção não está no repositório. Se ele definir um valor de 60 ou menos, a ordem quebra para a conexão `redis`.
   - Decisão sua: conferir o valor em produção.
4. **4xx de autenticação em `SyncCustomerToCrm`.**
   - 401 e 403 falham na hora, porque o closure só poupa 408 e 409.
   - Se o token do CRM expirar, todos os jobs vão para `failed_jobs` de uma vez, em vez de esperar a troca do token.
   - Isso pode ser o comportamento desejado, mas a decisão é sua.

## Conferido sem problema

**Escadas de prazos**

| Conexão | HTTP | `#[Timeout]` | `--timeout` | `retry_after` | `stopwaitsecs` |
|---|---|---|---|---|---|
| `redis` (`SyncCustomerToCrm`) | 20 s (connect 5 s) | 30 s | 60 s | 90 s | 75 s |
| `redis-long` (`GenerateReport`) | sem HTTP | 120 s | 150 s | 180 s | 165 s |

- Cada escada está em ordem crescente.
- Os dois `stopwaitsecs` ficam acima do `--timeout` do worker e abaixo do `retry_after`.

**`app/Jobs/SyncCustomerToCrm.php`** (fora o problema 1)
- `connectTimeout(5)` e `timeout(20)` estão presentes.
- O `release()` do 429 usa `#[RetryFor]` com `#[MaxExceptions]`, sem `#[Tries]`, então as voltas à fila não gastam tentativa.
- `RateLimited` está no mesmo regime de `#[RetryFor]`.
- O `backoff()` é exponencial e tem jitter.
- Não tem `#[FailOnTimeout]`, o que é aceitável: o `PUT` é idempotente e repetir é seguro.

**`app/Jobs/GenerateReport.php`**
- `#[Connection('redis-long')]` põe o job de 120 s na conexão certa, separado dos jobs curtos.
- `#[FailOnTimeout]` combina com o comentário e com o trabalho, que estoura de novo se for repetido.
- `#[Tries(3)]` não conflita com `release()` ou middleware de devolução, porque o job não usa nenhum.

**`config/queue.php` e `deploy/supervisor/worker.conf`**
- Os `--timeout` e `retry_after` batem com os comentários dos arquivos.
- Cada worker consome só a fila da sua conexão, sem mistura de jobs curtos e longos.

**Outros arquivos**
- `AppServiceProvider.php` só define o limiter `crm`, e `ReportBuilder.php` não tem chamada HTTP nem fila. Nenhum dos dois tem o que revisar.
- Não há `config/horizon.php` no projeto.

Não alterei nenhum arquivo.
