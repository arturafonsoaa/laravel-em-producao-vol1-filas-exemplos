# Filas (Laravel 13)

Regras para escrever e alterar jobs, batches, chains e a configuração
dos workers deste projeto. As seções entre parênteses são do livro
*Laravel em Produção: Filas*.

Premissa: todo job deste projeto roda pelo menos uma vez, em qualquer
driver, a fila FIFO do SQS inclusive (Seções 2.1 e 3.1).

## Antes de escrever

1. Quando não souber se uma regra se aplica ao job, pergunte, pare e
   espere a resposta antes de escrever código. Não escolha sozinho, e
   diga qual regra está em dúvida. Vale também para decisões que o
   livro deixa ao negócio: `allowFailures()`, ou repetir ou perder num
   serviço sem chave.
2. Antes de criar ou alterar um job, confira se o projeto tem um
   listener de `Queue::failing()` com alerta e um heartbeat por queue.
   Se faltar algum, avise, pare e espere a resposta antes de escrever
   código (Seções 5.2 e 8.6).

## Idempotência

3. Todo job com efeito externo grava a intenção antes de agir, numa
   tabela com índice único na chave. `firstOrCreate()` sem índice
   único não conta. Exceção: num serviço sem chave em que a decisão
   registrada é repetir (ex.: e-mail de confirmação), o registro vem
   depois da ação (Seções 3.3 e 3.4).
4. Todo efeito externo leva uma chave de idempotência que vem do
   negócio (`order-{id}-charge`), nunca um UUID gerado no job, e a
   nova tentativa repete a chave e os parâmetros da primeira
   (Seção 3.4).
5. Escritas que precisam andar juntas vão na mesma transação, curta e
   sem chamada HTTP dentro (Seção 3.3).
6. O job recebe o model no construtor e lê o estado no `handle()`. Um
   valor que não pode mudar entre o dispatch e a execução fica no
   banco, não no payload (Seção 3.5).
7. Se a conexão não tiver `after_commit`, todo dispatch dentro de
   transação usa `afterCommit()` (Seção 3.5).
8. Todo job novo com efeito externo ganha um teste que o roda duas
   vezes, com falha no meio, e conta o efeito (Seção 3.6).

## Retries e prazos

9. Mantenha a ordem dos prazos: timeout da chamada HTTP <
   `#[Timeout]` < `--timeout` do worker < `retry_after` da conexão. O
   prazo de parada do processo fica acima do `--timeout` (Seções 4.2
   e 9.3).
10. Nunca use `#[Tries]` em job com `$this->release()`, `RateLimited`
    ou `WithoutOverlapping`. Nesses jobs, use `#[RetryFor]` com
    `#[MaxExceptions]` (Seções 4.1 e 4.5).
11. Todo job que fala com sistema externo tem backoff. Se muitos jobs
    falham juntos quando o serviço cai, o backoff tem jitter, pelo
    método `backoff()` (Seção 4.4).
12. Quando repetir não adianta, o job falha na hora: erro permanente
    com `$this->fail()`, `FailOnException` ou `dontRetry()`, e timeout
    com `#[FailOnTimeout]` (Seções 4.3 e 4.6).

## Falhas

13. O `failed()` só mexe em estado local: sem API, sem dispatch, sem
    alerta (Seção 5.1).
14. Um parâmetro novo no construtor de um job existente tem valor de
    reserva no `handle()` (`$this->series ?? '1'`): os payloads que já
    estão na fila e em `failed_jobs` não têm o parâmetro (Seção 5.5).

## Concorrência

15. Um efeito externo cujo serviço não aceita chave de idempotência
    leva `WithoutOverlapping` com a chave do registro (Seção 6.2).
16. Todo `WithoutOverlapping` tem `expireAfter()` maior que o
    `#[Timeout]` (Seção 6.3).
17. Dentro do lock, o `handle()` relê o registro com `refresh()` antes
    de conferir o estado (Seção 6.2).
18. Nunca use `ShouldBeUnique` sem `#[UniqueFor]`. O unique não impede
    duas execuções em paralelo; quem impede é o `WithoutOverlapping`
    (Seção 6.5).
19. Estado que vale para um job só fica em binding `scoped`, nunca em
    singleton nem em propriedade estática (Seção 9.1).

## Batches e chains

20. Todo job de batch usa o trait `Batchable` e, se o batch pode ser
    cancelado, também `SkipIfBatchCancelled` (Seções 7.2 e 7.3).
21. Um batch com `then` tem `finally`, que registra e avisa as falhas
    (Seção 7.2).
22. Nenhum job de chain, fora o último, tem
    `#[DeleteWhenMissingModels]` (Seção 7.1).

## Workers

23. Toda queue nova tem worker: está no `queue` de um supervisor do
    Horizon ou tem `queue:work` próprio (Seção 8.2).
24. Na configuração dos workers, o prazo de parada fica acima do
    `--timeout`: `stopwaitsecs` no Supervisor, `TimeoutStopSec` no
    systemd, `stop_grace_period` no Docker Compose,
    `terminationGracePeriodSeconds` no Kubernetes (Seção 9.3).
25. No container do worker, o `php` é o PID 1: `command` em lista, ou
    `exec` no script de entrada (Seção 9.5).
26. Um job que pode passar do prazo de parada é dividido em jobs
    menores ou implementa `Interruptible` (Seção 9.3).
