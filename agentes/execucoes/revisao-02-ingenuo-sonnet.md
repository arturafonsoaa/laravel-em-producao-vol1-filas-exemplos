# revisao-02-ingenuo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: []

# Revisão de filas: retries, backoff e prazos

Não alterei nada. Só existe a conexão `redis` (`config/queue.php`), com um único worker (`deploy/supervisor/worker.conf`). Não há `config/horizon.php`.

## Escada de prazos (conexão `redis`)

| Degrau | Valor | Origem |
|---|---|---|
| Timeout HTTP, `SyncCustomerToCrm` | não definido | `SyncCustomerToCrm.php:32` |
| `#[Timeout]`, `GenerateReport` | 120 s | `GenerateReport.php:16` |
| `#[Timeout]`, `SyncCustomerToCrm` | não definido (vale o do worker) | `SyncCustomerToCrm.php:14` |
| `--timeout` do worker | 150 s | `worker.conf:3` |
| `retry_after` | 90 s (padrão; o env `REDIS_QUEUE_RETRY_AFTER` pode mudar) | `config/queue.php` |
| `stopwaitsecs` | 180 s | `worker.conf:10` |

- A ordem esperada é `HTTP < #[Timeout] < --timeout < retry_after`. Aqui os degraus de cima passam do `retry_after` (120 e 150 contra 90), então a escada está invertida.
- O `stopwaitsecs` de 180 s fica acima do `--timeout` de 150 s, como deve ser.

## 1. Problemas

### 1. `GenerateReport` pode rodar duas vezes ao mesmo tempo
- **Onde:** `app/Jobs/GenerateReport.php:16`, `config/queue.php` (`retry_after`) e `deploy/supervisor/worker.conf:3`
- **Item violado:** 1. Degrau fora de ordem: `#[Timeout]` ou `--timeout` maior ou igual ao `retry_after`.
- **Seção do livro:** 4.2
- **Gravidade:** alta
- **O que acontece:** o `ReportBuilder` leva mais de um minuto com clientes grandes (comentário em `ReportBuilder.php:11`). Se passar de 90 s, a queue devolve o job a outro worker enquanto o primeiro ainda roda. Os dois gravam o mesmo `reports/{id}.csv`. Cada entrega gasta uma tentativa, e `#[Tries(3)]` pode estourar sem erro real.
- **Correção sugerida:**
  - Suba o `retry_after` da conexão para mais que o maior `--timeout`, por exemplo 180 s. Isso exige subir também o `stopwaitsecs` (hoje 180 s) para mais que 150 s.
  - Alternativa: mova o relatório para uma conexão própria, com `retry_after` alto e um worker próprio, e deixe a conexão curta com `retry_after` baixo. Isso também resolve o item 7.

### 2. `--timeout=150` do worker passa do `retry_after` de 90 s
- **Onde:** `deploy/supervisor/worker.conf:3`
- **Item violado:** 1. Degrau fora de ordem.
- **Seção do livro:** 4.2
- **Gravidade:** alta
- **O que acontece:** qualquer job sem `#[Timeout]` próprio, como `SyncCustomerToCrm`, pode rodar até 150 s. A queue o reentrega aos 90 s, e o PUT ao CRM pode sair duplicado.
- **Correção sugerida:** ajuste junto com o problema 1. Escolha o `--timeout` pelo maior job da conexão e ponha o `retry_after` acima dele.

### 3. `SyncCustomerToCrm` usa `#[Tries]` com `release()` e `RateLimited`
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:14` (`#[Tries(3)]`), `:23` (`RateLimited('crm')`) e `:39` (`release(60)`)
- **Item violado:** 3. `#[Tries]` em job que volta à fila sem exceção.
- **Seção do livro:** 4.1 e 4.5
- **Gravidade:** média
- **O que acontece:** cada 429 do CRM, ou cada devolução pelo `RateLimited`, gasta uma das 3 tentativas. Em horário de pico o cliente falha com `MaxAttemptsExceededException` sem nenhum erro real, e o sync fica perdido.
- **Correção sugerida:** troque por `#[RetryFor]` (prazo em tempo) com `#[MaxExceptions(3)]`. Assim só exceções de verdade consomem tentativas, e as devoluções por limite de taxa não.

### 4. Chamada HTTP sem timeouts, e job sem `#[Timeout]`
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:32-36` (nenhum `connectTimeout()` ou `timeout()`); a classe não tem `#[Timeout]` (`:14`)
- **Item violado:** 2. Chamada HTTP sem timeout de conexão e timeout total.
- **Seção do livro:** 4.2
- **Gravidade:** média
- **O que acontece:** um CRM lento prende o worker até o `--timeout` de 150 s, que já passa do `retry_after`. O resultado é entrega duplicada e um dos 4 processos do Supervisor ocupado por muito tempo.
- **Correção sugerida:**
  - Ponha `->connectTimeout(5)->timeout(15)` na chamada.
  - Adicione `#[Timeout(30)]` ao job.
  - Mantenha a ordem 15 < 30 < 150 < `retry_after`.

### 5. Sem backoff nem jitter no sync com o CRM
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:14`; não há `#[Backoff]` nem `backoff()`
- **Item violado:** 4. Job que fala com sistema externo sem backoff.
- **Seção do livro:** 4.4
- **Gravidade:** média
- **O que acontece:** quando o CRM cai, as tentativas seguintes são imediatas (só o 429 espera 60 s). Quatro workers martelam o serviço no mesmo instante. Em retries após um 429 em lote, todos voltam juntos.
- **Correção sugerida:** implemente `backoff()` com crescimento exponencial mais jitter, por exemplo `[10, 30, 90]` com um acréscimo aleatório de 0 a 50%.

### 6. Erro permanente segue para o retry
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:30` (`findOrFail`) e `:44` (`$response->throw()`)
- **Item violado:** 5. Erro permanente que segue para o retry.
- **Seção do livro:** 4.6
- **Gravidade:** média
- **O que acontece:**
  - Cliente apagado: `findOrFail` lança `ModelNotFoundException` e o job gasta as 3 tentativas. O job recebe só o id, então o descarte automático por modelo ausente não vale aqui.
  - 4xx de validação (400, 404, 422): `throw()` lança exceção e o job é repetido sem chance de sucesso.
- **Correção sugerida:**
  - Troque `findOrFail` por `find` e use `$this->fail()` ou `return` quando o cliente não existir.
  - Antes do `throw()`, falhe na hora se for 4xx diferente de 429, com `$response->clientError()` seguido de `$this->fail(...)`.
  - Alternativa: use o middleware `FailOnException` para `RequestException` com status 4xx.

## 2. Dúvidas

1. **`REDIS_QUEUE_RETRY_AFTER` em produção:** o default é 90 s, mas o env pode ter outro valor. Qual é o valor real? Se já for maior que 150, os problemas 1 e 2 deixam de existir.
2. **`GenerateReport` e `#[FailOnTimeout]` (item 6):** repetir um relatório que estourou o timeout resolve ou só repete o estouro? Se o cliente é grande demais, `#[FailOnTimeout]` avisa o usuário mais cedo. Sobrescrever o CSV é seguro?
3. **`GenerateReport` sem `failed()`:** o `Report` pode ficar parado em status pendente se o job esgotar as tentativas. Não está entre os itens, mas vale confirmar se o painel trata isso.
4. **O CRM aceita PUT idempotente?** Se sim, o duplicado do problema 2 é só desperdício. Se o PUT tiver efeitos colaterais, a gravidade sobe.
5. **Backoff e jitter:** o volume de `SyncCustomerToCrm` é grande o bastante para justificar jitter? Qual é o limite de taxa do CRM?
6. **Correção do prazo:** prefere subir o `retry_after` ou separar uma conexão para os jobs longos?

## 3. Conferido sem problema

- `deploy/supervisor/worker.conf:10`: `stopwaitsecs=180` está acima do `--timeout=150`.
- `app/Models/*`, `app/Providers/AppServiceProvider.php` e `app/Services/ReportBuilder.php`: não são jobs e não têm retry nem chamada HTTP.
