# revisao-02-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01WfcgYs8XjBhXUaEe893Uwg","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all files with line numbers"}}]

Não alterei nenhum arquivo. Revisei os 8 arquivos do repositório: 2 jobs, os models, o service, o provider, `config/queue.php` e o Supervisor.

**Escada de prazos da conexão `redis`, a única que existe:**

| Degrau | `SyncCustomerToCrm` | `GenerateReport` |
|---|---|---|
| Timeout HTTP | não declarado; o Laravel usa 10s de conexão e 30s no total | não há chamada HTTP |
| `#[Timeout]` do job | não tem; vale o do worker (150s) | 120s |
| `--timeout` do worker | 150s | 150s |
| `retry_after` | 90s ❌ | 90s ❌ |
| `stopwaitsecs` | 180s, acima de 150s ✅ | 180s ✅ |

Os dois jobs quebram a ordem no último degrau.

---

## 1. Problemas

### P1. O `--timeout` do worker é maior que o `retry_after`
- **Onde:** `deploy/supervisor/worker.conf:3` (`--timeout=150`) e `config/queue.php:17` (`retry_after` 90)
- **Item violado:** 1, degrau fora de ordem (`--timeout` ≥ `retry_after`)
- **Seção do livro:** 4.2
- **Gravidade:** alta
- **O que acontece:** qualquer job sem `#[Timeout]` próprio pode rodar até 150s. Aos 90s o Redis devolve esse job à fila e outro dos 4 workers o pega enquanto o primeiro ainda roda. Hoje é o caso do `SyncCustomerToCrm`.
- **Correção sugerida:** deixar o worker da conexão curta abaixo do `retry_after`, por exemplo `--timeout=60` com `retry_after` 90. Os jobs curtos ganham um `#[Timeout]` menor que isso, por exemplo 45s. Ver P2 para o job longo.

### P2. O `GenerateReport` tem `#[Timeout(120)]` numa conexão com `retry_after` 90, e divide a fila com os jobs curtos
- **Onde:** `app/Jobs/GenerateReport.php:16`, junto com `config/queue.php:17`
- **Itens violados:** 1 (`#[Timeout]` ≥ `retry_after`) e 7 (job longo na conexão dos curtos, com um timeout que não cabe no `retry_after` dela)
- **Seção do livro:** 4.2
- **Gravidade:** alta
- **O que acontece:** o comentário em `app/Services/ReportBuilder.php:11-12` diz que, com clientes grandes, o relatório passa de um minuto. Se passar de 90s, um segundo worker começa o mesmo relatório. Os dois escrevem no mesmo `reports/{id}.csv` ao mesmo tempo, e cada nova entrega gasta uma das 3 tentativas.
- **Correção sugerida:**
  - Criar uma conexão `redis-long` com, por exemplo, `retry_after` 180.
  - Pôr `#[Connection('redis-long')]` no job.
  - Criar um programa próprio no Supervisor para essa conexão: `queue:work redis-long --timeout=150` e `stopwaitsecs` acima de 150.
  - A escada fica 120 < 150 < 180. A conexão `redis` fica só com os jobs curtos, como em P1.

### P3. `#[Tries(3)]` num job que volta à fila sem exceção
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:14` (`#[Tries(3)]`), `:25` (`RateLimited('crm')`) e `:39` (`$this->release(60)`)
- **Item violado:** 3, `#[Tries]` em job que usa `release()` ou `RateLimited`
- **Seção do livro:** 4.1 e 4.5
- **Gravidade:** alta
- **O que acontece:** o limite é de 60 por minuto (`AppServiceProvider.php:17`). Numa sincronização em massa, o `RateLimited` devolve o job à fila e cada 429 do CRM faz `release(60)`. Cada volta gasta uma tentativa, e o cliente acaba em `failed_jobs` com `MaxAttemptsExceededException` sem ter tido erro de verdade. A sincronização se perde.
- **Correção sugerida:** trocar `#[Tries(3)]` por `#[RetryFor(...)]`, um prazo total como 1 a 2 horas, junto com `#[MaxExceptions(3)]`. Assim as voltas por limite não contam e só os erros reais esgotam o job.

### P4. Sem backoff, e com um `release(60)` fixo, sem jitter
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:14-15` (não tem `#[Backoff]` nem `backoff()`) e `:39`
- **Item violado:** 4, job que fala com sistema externo sem backoff, ou com backoff fixo sem jitter
- **Seção do livro:** 4.4
- **Gravidade:** média
- **O que acontece:**
  - Se o CRM der 5xx ou recusar a conexão, a nova tentativa sai na hora (backoff 0) e as 3 se gastam em segundos, contra um serviço que está fora.
  - Nos 429, todos os jobs devolvidos voltam juntos 60s depois, em rajada, e recebem 429 de novo.
- **Correção sugerida:**
  - Criar um método `backoff()` exponencial com jitter, por exemplo base `[10, 30, 90]` somada a `random_int(0, n)`.
  - No 429, usar o header `Retry-After` quando ele vier, mais um jitter, em vez de 60 fixo.

### P5. Erro permanente vai para o retry
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:30` (`findOrFail`) e `:44` (`$response->throw()`)
- **Item violado:** 5, erro permanente que segue para o retry em vez de falhar na hora
- **Seção do livro:** 4.6
- **Gravidade:** média
- **O que acontece:**
  - Se o cliente foi apagado, o `ModelNotFoundException` se repete em todas as tentativas.
  - Respostas 400, 401, 403, 404 e 422 do CRM também lançam exceção pelo `throw()` e são tentadas de novo. Nenhuma delas muda entre uma tentativa e outra.
- **Correção sugerida:**
  - Trocar o `findOrFail` por um `find` e, sem registro, chamar `$this->fail(...)` (ou só `return`, ver Dúvidas).
  - Depois da checagem do 429, se `$response->clientError()` for verdadeiro, chamar `$this->fail($response->toException())`.
  - Deixar `throw()` só para 5xx e erros de conexão.

### P6. Timeout HTTP implícito
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:32-36`
- **Item violado:** 2, chamada HTTP sem `connectTimeout()` e `timeout()`
- **Seção do livro:** 4.2
- **Gravidade:** baixa
- **O que acontece:** hoje o padrão do Laravel (10s de conexão, 30s no total) ainda cabe na escada. Mas ele não aparece no código, e o job não tem `#[Timeout]` para servir de degrau acima dele (ver P1).
- **Correção sugerida:** escrever `->connectTimeout(5)->timeout(20)` e pôr `#[Timeout(45)]` no job.

---

## 2. Dúvidas

1. **`REDIS_QUEUE_RETRY_AFTER` em produção:** montei a escada com o padrão de 90s. Se o `.env` de produção define outro valor, P1 e P2 mudam. Qual é o valor lá?
2. **`#[FailOnTimeout]` no `GenerateReport` (item 6):** se o timeout vem do tamanho do cliente, a nova tentativa vai estourar de novo e gastar 3 × 120s de worker. Nesse caso cabe `#[FailOnTimeout]`. Se pode vir de carga momentânea, a nova tentativa faz sentido. Pelo código não dá para saber.
3. **Duração máxima do relatório:** o comentário diz só que passa de um minuto. Sem saber o pior caso, não sei se 120s bastam para definir a escada da `redis-long`.
4. **Cliente apagado antes da sincronização:** deve ir para `failed_jobs` (`fail()`) ou ser descartado em silêncio (`return`)?
5. **4xx do CRM:** existe algum que seja passageiro e deva ser tentado de novo, como 409 ou 408? E ele manda `Retry-After` no 429?

---

## 3. Conferido sem problema

- `deploy/supervisor/worker.conf`: `stopwaitsecs=180` fica acima de `--timeout=150`, como deve. `--max-time` e `numprocs` não pedem nada nesta revisão. O único problema do arquivo é o P1.
- `app/Jobs/GenerateReport.php`: o `Tries(3)` cabe, porque o job não volta à fila sem exceção. Backoff não se aplica, porque o job não fala com sistema externo. Os problemas são só P2 e a dúvida 2.
- `app/Jobs/SyncCustomerToCrm.php`, item 6: dispensa `#[FailOnTimeout]`, porque um `PUT` com o estado completo pode ser repetido sem efeito duplicado.
- `app/Providers/AppServiceProvider.php`: o limiter `crm` está certo.
- `app/Services/ReportBuilder.php`, `app/Models/Customer.php` e `app/Models/Report.php`: nada relativo aos 7 itens.

Não rodei testes nem comandos além da leitura dos arquivos.
