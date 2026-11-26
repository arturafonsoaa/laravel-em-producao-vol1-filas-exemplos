# Checklist de produção

Do livro *Laravel em Produção: Filas*, capítulo 10. Cada item aponta a
seção do livro que o justifica.

## Se só der para conferir dez

- [ ] HTTP < `#[Timeout]` < `--timeout` < `retry_after` (4.2)
- [ ] Redis da queue em `noeviction`, separado do cache (2.2)
- [ ] Intenção de agir gravada antes da ação, com índice único (3.3)
- [ ] Chave de idempotência em todo efeito externo (3.4)
- [ ] `after_commit` ligado na conexão (3.5)
- [ ] Listener de `Queue::failing()` com alerta (5.2)
- [ ] Heartbeat por queue, conferido fora dos workers (8.6)
- [ ] Prazo de parada acima do `--timeout` (9.3)
- [ ] Deploy que reinicia todos os workers (9.2)
- [ ] Teste que roda o job duas vezes, com falha no meio (3.6)

## Antes de ir para produção

### A ordem dos prazos

```text
timeout do cliente HTTP       20 s
#[Timeout] do job             30 s
--timeout do worker/Horizon   60 s
retry_after da conexão        90 s   (SQS: visibility timeout)

prazo de parada: acima do --timeout
```

- [ ] Timeout de conexão e total em toda chamada externa, abaixo do
  `#[Timeout]` (4.2)
- [ ] Extensão `pcntl` na imagem do worker (4.2)
- [ ] `retry_after` acima do `--timeout`; job longo em conexão própria
  (4.2)
- [ ] Prazo de parada acima do `--timeout`: `stopwaitsecs`,
  `TimeoutStopSec`, `stop_grace_period`,
  `terminationGracePeriodSeconds` (padrões 10, 90, 10 e 30 s) (9.3, 9.5)

### Configuração

- [ ] Checagens do driver feitas (A.4)
- [ ] Redis da queue em `noeviction`, separado do cache (2.2)
- [ ] AOF ligado, se um reinício não puder perder nem repetir jobs (2.2)
- [ ] `after_commit` ligado na conexão (3.5)
- [ ] Queues separadas por tipo e duração, com workers próprios (2.4)
- [ ] Toda queue e conexão usada tem worker; Horizon só processa Redis
  (8.2)
- [ ] Cache compartilhado para locks e `queue:restart`: nem `array`, nem
  `file` em vários servidores, nem `null` (6.6, 9.2)
- [ ] Worker sob monitor de processos, com `--memory`, `--max-jobs` ou
  `--max-time` (9.1)

### Código dos jobs

- [ ] Cada efeito fora do banco tem a intenção gravada antes da ação,
  com índice único, e chave de idempotência quando o serviço aceita.
  Num serviço sem chave, a decisão entre repetir e perder fica
  registrada: para perder, a intenção é gravada antes; para repetir, o
  registro vem depois da ação (3.3, 3.4)
- [ ] Nada de `firstOrCreate()` sem índice único (3.3)
- [ ] Escritas que andam juntas numa transação curta, sem HTTP (3.3)
- [ ] Chave de idempotência do negócio; retry com os parâmetros do
  registro gravado (3.4)
- [ ] Model no construtor, estado lido no `handle()` (3.5)
- [ ] Estado por job em binding `scoped`, nunca singleton nem estático
  (9.1)
- [ ] `#[Tries]` para exceção; `#[RetryFor]` para release, com
  `#[MaxExceptions]` (4.1)
- [ ] Backoff em todo job que fala com sistema externo; jitter nos que
  falham juntos (4.4)
- [ ] Erro permanente falha na hora: `fail()`, `FailOnException`,
  `dontRetry()` (4.6)
- [ ] `#[FailOnTimeout]` quando repetir não adianta ou não é seguro (4.3)
- [ ] Job maior que o prazo de parada: dividido ou `Interruptible` (9.3)
- [ ] Teste que roda o job duas vezes, com falha no meio (3.6)

### Falhas e alertas

- [ ] Listener de `Queue::failing()`: alerta síncrono, agrupado, em
  `rescue()`, testado (5.2)
- [ ] `failed()` só com estado local (5.1)
- [ ] `#[DeleteWhenMissingModels]` só onde o job não faz sentido sem o
  model (5.1)
- [ ] `queue:prune-failed` agendado (5.3)

### Concorrência

- [ ] Efeito externo sem chave: `WithoutOverlapping` com a chave do
  registro (6.2)
- [ ] Guarda de estado com `refresh()` dentro do lock (6.2)
- [ ] Com lock, `#[RetryFor]` e `#[MaxExceptions]` no lugar de
  `#[Tries]` (6.2)
- [ ] `expireAfter()` acima do `#[Timeout]` e abaixo do `retry_after`
  (6.3)
- [ ] `Cache::lock()` com prazo, e `block()` ou `get()` com closure (6.4)
- [ ] `ShouldBeUnique` com `#[UniqueFor]`; execução protegida por
  `WithoutOverlapping` (6.5)

### Batches e chains

- [ ] Nada de `#[DeleteWhenMissingModels]` em job de chain que não é o
  último (7.1)
- [ ] Trait `Batchable` em todo job de batch (7.2)
- [ ] Batch com `then` tem `finally` que registra e avisa (7.2)
- [ ] `then` confere `cancelled()` (7.2, 7.3)
- [ ] Sucesso do batch por `pendingJobs`, nunca `failedJobs` (7.2)
- [ ] `allowFailures()` só quando cada job vale sozinho (7.3)
- [ ] `SkipIfBatchCancelled` em job de batch cancelável (7.3)
- [ ] Callbacks `static fn`, curtos, chamando código de classe (7.2)
- [ ] Batch grande com loaders que chamam `add()` (7.4)
- [ ] `queue:prune-batches --unfinished` agendado (7.5)

### Monitoramento

- [ ] Heartbeat por queue, conferido pelo scheduler (8.6)
- [ ] Ping do scheduler a um serviço externo (8.6)
- [ ] Fila parada detectada pelo heartbeat, não pelo aviso de espera
  longa (8.5)
- [ ] Espera acompanhada ao vivo, não pelo gráfico por queue (8.3)
- [ ] `tags()` devolve a tag do model; tag monitorada antes do dispatch
  (8.4)
- [ ] Alerta de batch aberto além do prazo (8.7)
- [ ] Alerta de memória e de `evicted_keys` no Redis da queue (8.8)

## A cada deploy

- [ ] Workers reiniciados; `queue:restart` no mesmo cache dos workers
  (9.2)
- [ ] `horizon:terminate` em cada máquina ou no container do Horizon
  (9.2)
- [ ] Idade dos workers conferida no fim do deploy (9.2)
- [ ] Parâmetro novo com valor de reserva no `handle()` (5.5)
- [ ] Classe renomeada, movida ou apagada: dois deploys; o mesmo para
  migration que apaga coluna (9.4)
- [ ] No container, `php` como PID 1 (9.5)

## Durante um incidente

- [ ] Antes do `queue:retry`: causa fora do ar, job idempotente, estado
  conferido, payload compatível; primeiro um job, pelo `uuid` (5.4)
- [ ] Retry antigo: prazo da chave de idempotência conferido (3.4)
- [ ] `500` com chave: cobrança procurada no gateway antes do retry
  (3.4)
- [ ] Retry em chain: os jobs que faltam podem rodar (7.1)
- [ ] Lock de `WithoutOverlapping` preso: `forceRelease()` (6.3)
- [ ] Lock unique preso: `forceRelease()` na chave de
  `UniqueLock::getKey()` (6.5)

### Do sintoma à causa

| Sintoma | Seções | O que olhar primeiro |
|---|---|---|
| Efeito duplicado, sem erro | 3.1, 4.2, 9.3 | log do Supervisor: `SIGKILL` no meio do job |
| Mesmo registro em dois jobs | 6.1, 6.5 | log dos workers: os dois em `RUNNING` ao mesmo tempo |
| Tentativas esgotadas sem exceção do job | 4.1, 4.5, 6.3 | log dos workers: o job em `RUNNING` em dois workers |
| `ModelNotFoundException` com o registro no banco | 3.5 | `after_commit` em `config/queue.php` |
| `failed()` que não rodou | 5.1 | `exception` em `failed_jobs` |
| Job fora da fila e fora de `failed_jobs` | 5.2, 2.2 | `evicted_keys` no Redis; log do listener |
| Dispatch que não faz nada | 6.5 | `UniqueLock::getKey()` no cache |
| Worker vivo que não processa | 4.2 | `php -m` na imagem do worker: `pcntl` |
| Fila parada, sem alerta | 8.2, 8.6 | chave `queue-heartbeat:` no cache; `queue` dos supervisors |
| Retry que falha com erro novo | 5.5, 9.4 | consulta à `exception` de `failed_jobs` (5.3) |
| Chain que parou no meio | 7.1 | — |
| `then` que não roda | 7.2 | `pending_jobs` em `job_batches` |
| Bug corrigido que continua nos jobs | 9.2 | `supervisorctl status`: idade dos workers |
| Memória do worker crescendo | 9.1 | — |
