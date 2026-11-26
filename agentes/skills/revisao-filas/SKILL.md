---
name: revisao-filas
description: Revisa as filas de um projeto Laravel (jobs, retries, falhas, locks, batches, monitoramento e deploy dos workers) contra as regras do livro "Laravel em Produção: Filas" e entrega um relatório, sem alterar código. Use quando pedirem para revisar, auditar ou conferir jobs, queues, Horizon ou workers.
---

# Revisão de filas

Revise as filas deste projeto e entregue um relatório. Não altere
nenhum arquivo: as correções só são aplicadas depois que o usuário
aprovar.

Premissa: todo job roda pelo menos uma vez, em qualquer driver. Ele
roda de novo depois de uma exceção, de um timeout, de um worker morto,
de um `queue:retry` e de um segundo dispatch.

## Fluxo

1. **Inventário.** Liste, antes de revisar:
   - os jobs (classes que implementam `ShouldQueue`, inclusive
     listeners, notifications e mailables na queue);
   - onde cada um é despachado, e se o dispatch fica dentro de
     transação;
   - os batches e as chains, com os callbacks;
   - as conexões e queues usadas (`config/queue.php`, `#[Connection]`,
     `#[Queue]`, `onQueue()`, `Queue::route()`);
   - a configuração dos workers: `config/horizon.php`, Supervisor,
     systemd, Docker Compose, Dockerfile, Kubernetes;
   - o scheduler, os service providers e o script de deploy.
2. **Escada de prazos.** Para cada conexão, monte a escada: timeout da
   chamada HTTP < `#[Timeout]` < `--timeout` do worker <
   `retry_after`, e o prazo de parada acima do `--timeout`. Ela é
   usada nos temas 2 e 7.
3. **Revisão por tema.** Passe pelos sete temas abaixo, na ordem.
   Pule o tema que não se aplica (um projeto sem batches pula o 5) e
   diga que pulou.
4. **Relatório.** Junte os problemas de todos os temas numa lista só,
   no formato do fim deste arquivo. Um problema que aparece em dois
   temas entra uma vez.

Aponte só o que viola um critério, com o trecho que prova. Não invente
problema para preencher a lista. Quando um critério depende de algo
que o código não mostra (o serviço aceita chave de idempotência? o job
pode rodar duas vezes?), não conclua sozinho: ponha em "Dúvidas".

## Tema 1: Idempotência

1. Efeito externo (cobrança, e-mail, nota, chamada a API) sem
   proteção contra a segunda execução: sem chave de idempotência num
   serviço que aceita chave, ou, num serviço sem chave, sem decisão
   registrada entre repetir e perder (Seções 3.1 e 3.4).
2. Intenção de agir que não é gravada antes da ação, ou gravada sem
   índice único na chave. Exceção: num serviço sem chave em que a
   decisão registrada é repetir (um e-mail de confirmação, por
   exemplo), o registro vem depois da ação; aí confira só se a
   decisão está registrada. Conferir o estado antes de agir
   (`if ($order->status === 'charged') return;`) não basta: dois
   workers passam pela conferência juntos, e o worker que morre entre
   agir e registrar deixa o estado velho. `firstOrCreate()` sem índice
   único não protege (Seções 3.2 e 3.3).
3. Chave de idempotência que não vem do negócio (UUID gerado no
   `handle()`, `$this->job->uuid()`, timestamp), ou nova tentativa que
   não repete a chave e os parâmetros da primeira (Seção 3.4). Chave
   presente não dispensa a intenção gravada: confira se o valor e os
   parâmetros da nova tentativa saem de um registro gravado na
   primeira, não do model relido.
4. Escritas que precisam andar juntas fora da mesma transação, ou
   transação com chamada HTTP dentro (Seção 3.3).
5. Valor lido no dispatch e passado no payload quando devia ser lido
   no `handle()`, ou valor que não pode mudar guardado só no payload
   (Seção 3.5).
6. Dispatch dentro de transação numa conexão sem `after_commit`, sem
   `afterCommit()` (Seção 3.5).
7. Job com efeito externo sem um teste que o rode duas vezes, com
   falha no meio, e conte o efeito (Seção 3.6).

## Tema 2: Retries, backoff e prazos

1. Degrau fora de ordem na escada de prazos, em especial `#[Timeout]`
   ou `--timeout` maior ou igual ao `retry_after` da conexão que o job
   usa: a queue entrega o mesmo job a outro worker enquanto o primeiro
   ainda roda (Seção 4.2).
2. Chamada HTTP sem timeout de conexão e timeout total
   (`connectTimeout()`, `timeout()`), ou com timeout acima do
   `#[Timeout]` do job (Seção 4.2).
3. `#[Tries]` (ou `--tries`) em job que volta à fila sem exceção:
   `$this->release()`, `RateLimited`, `WithoutOverlapping`,
   `ThrottlesExceptions`. Cada volta gasta uma tentativa, e o job
   falha com `MaxAttemptsExceededException` sem erro de verdade. O
   certo é `#[RetryFor]` com `#[MaxExceptions]` (Seções 4.1 e 4.5).
4. Job que fala com sistema externo sem backoff, ou com backoff fixo
   num job que muitos workers rodam ao mesmo tempo contra o mesmo
   serviço (falta jitter, pelo método `backoff()`) (Seção 4.4).
5. Erro permanente (4xx de validação, recurso recusado, registro que
   não existe) que segue para o retry em vez de falhar na hora com
   `$this->fail()`, `FailOnException` ou `dontRetry()` (Seção 4.6).
6. Job que não adianta ou não é seguro repetir depois de um timeout
   sem `#[FailOnTimeout]`. Ponha em "Dúvidas" se não der para saber
   pelo código (Seção 4.3).
7. Job longo na mesma conexão dos jobs curtos, quando o `#[Timeout]`
   dele não cabe no `retry_after` dela (Seção 4.2).

## Tema 3: Falhas e alertas

1. Nenhum listener de `Queue::failing()` (ou de `JobFailed`) que mande
   alerta. Se existir, confira: o envio é síncrono (a notification
   não implementa `ShouldQueue`), fica dentro de `rescue()`, é
   agrupado por classe do job para não inundar o canal, e tem teste
   (Seção 5.2).
2. `failed()` que chama API, despacha job ou manda alerta. Ele só deve
   mexer em estado local; o alerta é do listener (Seção 5.1).
3. `#[DeleteWhenMissingModels]` em job que faz sentido mesmo sem o
   model, ou cujo descarte precisava ser visto: o descarte é
   silencioso, sem `failed()`, evento, registro nem alerta
   (Seção 5.1).
4. `queue:prune-failed` fora do scheduler, ou com retenção menor que o
   tempo que o time leva para tratar uma falha (Seção 5.3).
5. Parâmetro novo no construtor de um job existente lido direto da
   propriedade no `handle()`, sem valor de reserva
   (`$this->series ?? '1'`). Os payloads que já estão na fila e em
   `failed_jobs` não têm o parâmetro, e o `queue:retry` deles quebra
   (Seção 5.5).
6. Classe de job renomeada, movida ou apagada num deploy só, com
   payloads dela ainda na fila ou em `failed_jobs` (Seção 9.4).

## Tema 4: Concorrência e locks

1. Job com efeito externo num serviço que não aceita chave de
   idempotência, sem `WithoutOverlapping` com a chave do registro.
   `WithoutOverlapping` sem chave trava a classe inteira. Se não der
   para saber se o serviço aceita chave, ponha em "Dúvidas"
   (Seção 6.2).
2. Guarda de estado que lê o model sem `refresh()` dentro do lock: o
   worker carrega o model antes de rodar os middlewares, e a guarda
   lê o estado de antes do lock (Seção 6.2).
3. `WithoutOverlapping` sem `expireAfter()`, ou com prazo menor que o
   `#[Timeout]`: um worker morto deixa o lock preso sem prazo
   (Seção 6.3).
4. `#[Tries]` em job com `WithoutOverlapping`: cada volta pelo lock
   gasta uma tentativa. O certo é `#[RetryFor]` com
   `#[MaxExceptions]` (Seção 6.2).
5. `Cache::lock()` sem prazo, ou com `get()` sem closure e sem
   `release()` garantido num `finally` (Seção 6.4).
6. `ShouldBeUnique` sem `#[UniqueFor]`, ou usado para impedir duas
   execuções em paralelo: ele descarta o dispatch repetido, não
   protege a execução (Seção 6.5).
7. Locks num cache que não é compartilhado entre os servidores:
   `array`, `null`, ou `file` com mais de um servidor (Seção 6.6).
8. Estado de um job só em `singleton` ou propriedade estática: o
   worker é um processo longo, e o estado passa ao job seguinte. O
   certo é `scoped` (Seção 9.1).

## Tema 5: Batches e chains

1. Batch com `then` e sem `finally`: com uma falha, o `then` não roda
   e nada registra nem avisa que o processo ficou pela metade
   (Seção 7.2).
2. Batch sem decisão clara sobre `allowFailures()`: sem ele, a
   primeira falha cancela o batch; com ele, o batch segue e o `then`
   só roda depois de um retry. Se o código não deixa claro qual era a
   intenção, ponha em "Dúvidas" (Seções 7.2 e 7.3).
3. `then` que não confere `$batch->cancelled()`: ele pode rodar dias
   depois, depois do `finally`, num batch cancelado (Seções 7.2 e
   7.3).
4. Código que decide se o batch terminou bem por `failedJobs` em vez
   de `pendingJobs` (Seção 7.2).
5. Job de batch sem o trait `Batchable`, ou, num batch que pode ser
   cancelado, sem `SkipIfBatchCancelled`: os jobs do batch cancelado
   continuam rodando (Seções 7.2 e 7.3).
6. Callback que não é `static fn`, que leva `$this`, ou que faz
   trabalho pesado em vez de chamar um método curto e despachar um
   job: ele vai serializado para o banco e roda dentro do tempo do
   último job (Seção 7.2).
7. Batch grande montado de uma vez no request, em vez de começar com
   loaders que chamam `$this->batch()->add()` (Seção 7.4).
8. Job de chain, fora o último, com `#[DeleteWhenMissingModels]`: sem
   o model, a chain para em silêncio, sem `catch` nem `failed_jobs`
   (Seção 7.1).
9. `queue:prune-batches` fora do scheduler, ou sem `--unfinished`
   (Seção 7.5).

## Tema 6: Monitoramento

1. Queue ou conexão usada no código sem worker: fora do `queue` de
   todos os supervisors do Horizon, ou numa conexão que não é Redis
   sem `queue:work` próprio. Os jobs ficam parados sem erro
   (Seção 8.2).
2. Nenhum heartbeat por queue, conferido pelo scheduler fora dos
   workers. O aviso de espera longa do Horizon (`LongWaitDetected`)
   não detecta a fila parada (Seções 8.5 e 8.6).
3. Scheduler sem ping a um serviço externo que avise quando o ping
   para: se o scheduler para, o heartbeat para junto (Seção 8.6).
4. Painel ou alerta de espera montado sobre o gráfico por queue do
   Horizon, que fica em zero, em vez da espera ao vivo (Seção 8.3).
5. `tags()` que devolve só tags próprias: ele substitui a tag
   automática do model. Tag que precisa achar jobs concluídos e não é
   monitorada antes do dispatch (Seção 8.4).
6. Batches sem alerta para o batch aberto além do prazo (Seção 8.7).
7. Redis da queue com política de eviction diferente de `noeviction`,
   ou o mesmo servidor para a queue e o cache. Sem alerta de memória e
   de `evicted_keys` (Seções 2.2 e 8.8).

## Tema 7: Deploy dos workers

1. Deploy que não reinicia todos os workers: sem `queue:restart` ou
   `horizon:terminate`, ou com o comando rodado numa máquina ou num
   container diferente dos workers. Worker que não reinicia roda o
   código antigo (Seção 9.2).
2. `queue:restart` num cache que os workers não compartilham
   (`array`, `null`, `file` com mais de um servidor): o sinal não
   chega (Seção 9.2).
3. Prazo de parada menor ou igual ao `--timeout` do worker:
   `stopwaitsecs` ausente no Supervisor (padrão 10 s),
   `TimeoutStopSec` no systemd (padrão 90 s), `stop_grace_period` no
   Docker Compose (padrão 10 s), `terminationGracePeriodSeconds` no
   Kubernetes (padrão 30 s). O processo leva `SIGKILL` no meio do job
   (Seção 9.3). Se o projeto não tiver configuração de workers, liste
   em "Dúvidas" os jobs com `#[Timeout]` acima de 10 s: 10 s é o prazo
   de parada padrão do Supervisor e do Docker Compose, e um job mais
   longo que isso morre no meio de um deploy com esse padrão.
4. Container em que o `php` não é o PID 1 (`command` em string ou
   `sh -c` sem `exec`): o `SIGTERM` não chega ao worker, que morre no
   meio do job (Seção 9.5).
5. Job que pode passar do prazo de parada sem ser dividido e sem
   `Interruptible` que grave o progresso e devolva o job à fila
   (Seção 9.3).
6. Worker sem `--memory`, `--max-jobs` ou `--max-time`, ou sem um
   monitor de processos que o suba de novo (Seção 9.1).
7. Estado de um job em `singleton` ou propriedade estática, em vez de
   `scoped` (Seção 9.1).
8. Mudança de job com payloads na fila: parâmetro novo sem valor de
   reserva; classe renomeada, movida ou apagada num deploy só;
   migration que apaga coluna que os jobs da fila ainda leem
   (Seções 5.5 e 9.4).

## Formato do relatório

1. **Inventário:** os jobs, as conexões e queues, a escada de prazos
   de cada conexão e os temas pulados.
2. **Problemas**, do mais grave ao menos grave. Para cada um:
   - **Onde:** `arquivo:linha`
   - **Critério violado:** o tema, o número e o texto curto
   - **Seção do livro:** a seção entre parênteses no critério
   - **Gravidade:** alta (efeito duplicado ou perdido, job ou fila
     parada sem aviso), média (falha que demora a aparecer ou retry
     errado) ou baixa (fragilidade, convenção)
   - **O que acontece:** uma frase com o cenário concreto
   - **Correção sugerida:** o que mudar, sem aplicar
3. **Dúvidas:** o que precisa de uma decisão do usuário.
4. **Conferido sem problema:** os arquivos revisados que passaram.
