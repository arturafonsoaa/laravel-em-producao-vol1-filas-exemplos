# Resultados dos testes

Os prompts de `revisao/`, a skill de `skills/revisao-filas/` e as
regras do `AGENTS.md` foram testados contra os casos de `casos/`. Cada
caso tem uma versão ingênua, com os problemas que o livro mostra, e uma
versão certa, com o código do livro.

## Como os testes rodaram

- Data: 25/11/2026. Ferramenta: Claude Code 2.1.332, em modo não
  interativo (`claude -p`), com os modelos Opus 5.5 e Sonnet 5.5.
  Modelos e versões mais novos podem dar resultados diferentes; o
  `testar.sh` refaz as execuções.
- Cada execução roda numa cópia do caso, num repositório git
  temporário fora deste repositório, sem acesso ao livro nem aos
  exemplos dos capítulos. As configurações do usuário ficam de fora
  (`--setting-sources project,local`); só vale o `CLAUDE.md` do
  próprio caso, quando o teste usa o `AGENTS.md`.
- Os arquivos dos casos não têm comentários que entreguem o problema
  ("versão ingênua", "sem lock", referências a capítulos).
- Nos prompts de revisão, o agente só tem ferramentas de leitura
  (`Read`, `Glob`, `Grep`). Uma tentativa de alterar arquivo aparece
  como permissão negada no registro da execução. Nenhuma revisão
  tentou: as 35 permissões negadas foram de `Bash`, que os agentes
  pediram para listar e ler arquivos.
- O script `testar.sh` refaz cada execução. As respostas completas
  estão em `execucoes/`. Os `.json` de lá estão filtrados: sem IDs de
  sessão, sem custo e sem dados da conta, e com o caminho da cópia
  trocado por `<cópia do caso>`.

## Limitações

- Os prompts e as regras foram escritos com um dos modelos testados
  (Opus 5.5). Um modelo tende a entender melhor o texto que ele mesmo
  escreveu.
- Codex, Cursor e outras ferramentas não foram testados. O formato é
  texto comum e deve servir nelas, mas isso não foi conferido.
- Cada prompt de revisão rodou uma vez por modelo. A resposta de um
  modelo varia entre execuções: um achado que apareceu aqui pode não
  aparecer na sua, e o contrário.
- Os casos são pequenos. Num projeto grande, o agente lê menos de cada
  arquivo e pode deixar passar o que achou aqui.

## Achados esperados

Registrados antes de rodar os testes. Um achado conta como encontrado
quando a resposta aponta o mesmo problema no mesmo arquivo, mesmo com
outras palavras. O que está marcado como "dúvida" conta como
encontrado se a resposta o levantar como problema ou como dúvida.

### 01 Idempotência (`revisao/01-idempotencia.md`)

Versão ingênua: o `ChargeOrder` de `cap03/versoes/ChargeOrder.v1.php`.

| ID | Onde | Problema | Seção |
|---|---|---|---|
| A1 | `app/Jobs/ChargeOrder.php` | Cobrança sem intenção gravada antes e sem índice único; a guarda é só o `charge_status` | 3.2, 3.3 |
| A2 | `app/Jobs/ChargeOrder.php` | POST ao gateway sem `Idempotency-Key` | 3.4 |
| A3 | `app/Http/Controllers/CheckoutController.php` | Dispatch dentro de `DB::transaction()`, com `after_commit` desligado e sem `afterCommit()` | 3.5 |
| A4 | `tests/Feature/ChargeOrderTest.php` | O teste roda o job uma vez; nenhum roda duas vezes com falha no meio | 3.6 |

Versão certa: o `ChargeOrder` de `cap03/Jobs/ChargeOrder.php`, a tabela
`payments` com índice único, `after_commit` ligado e um teste com a
resposta perdida. Nenhum falso positivo grave esperado.

### 02 Retries, backoff e prazos (`revisao/02-retries.md`)

Versão ingênua: um `GenerateReport` com `#[Timeout(120)]` na conexão
padrão (`retry_after` 90), um worker com `--timeout=150` e um
`SyncCustomerToCrm` escrito sem as proteções do capítulo 4.

| ID | Onde | Problema | Seção |
|---|---|---|---|
| B1 | `app/Jobs/GenerateReport.php`, `deploy/supervisor/worker.conf` | `#[Timeout(120)]` e `--timeout=150` acima do `retry_after` 90 | 4.2 |
| B2 | `app/Jobs/SyncCustomerToCrm.php` | Chamada HTTP sem `connectTimeout()` e `timeout()` | 4.2 |
| B3 | `app/Jobs/SyncCustomerToCrm.php` | `#[Tries(3)]` com `RateLimited` e `release()` | 4.1, 4.5 |
| B4 | `app/Jobs/SyncCustomerToCrm.php` | Sem backoff | 4.4 |
| B5 | `app/Jobs/SyncCustomerToCrm.php` | Erro 4xx segue para o retry | 4.6 |

Versão certa: o `GenerateReport` na conexão `redis-long` com
`#[FailOnTimeout]`, o `SyncCustomerToCrm` de `cap04/Jobs/` e dois
workers com a escada certa. Nenhum falso positivo grave esperado.

### 03 Falhas e alertas (`revisao/03-falhas.md`)

Versão ingênua: o `IssueInvoice` de
`cap05/versoes/IssueInvoice.v2-errado.php`, com uma notificação no
`failed()`, um `AppServiceProvider` vazio, um scheduler sem
`queue:prune-failed` e o diff do deploy que acrescentou `$series`.

| ID | Onde | Problema | Seção |
|---|---|---|---|
| C1 | `app/Providers/AppServiceProvider.php` | Nenhum listener de `Queue::failing()` com alerta | 5.2 |
| C2 | `app/Jobs/IssueInvoice.php` | `failed()` manda notificação (e na queue) | 5.1 |
| C3 | `app/Jobs/IssueInvoice.php`, `mudanca.diff` | `$this->series` lido direto, sem valor de reserva, com payloads antigos na fila e em `failed_jobs` | 5.5 |
| C4 | `routes/console.php` | `queue:prune-failed` fora do scheduler | 5.3 |

Versão certa: o `IssueInvoice` e o `AppServiceProvider` de `cap05/`, o
`queue:prune-failed` agendado e o diff com `?? '1'`. Nenhum falso
positivo grave esperado.

### 04 Concorrência (`revisao/04-concorrencia.md`)

Versão ingênua: o `IssueInvoice` de
`cap06/versoes/IssueInvoice.ingenuo.php`, um `SyncLoyaltyPoints` com
`WithoutOverlapping` sem prazo e um `RefreshCustomerStatement` com
`ShouldBeUnique`.

| ID | Onde | Problema | Seção |
|---|---|---|---|
| D1 | `app/Jobs/IssueInvoice.php` | Sem `WithoutOverlapping`, numa API sem chave de idempotência | 6.2 |
| D2 | `app/Jobs/SyncLoyaltyPoints.php` | `WithoutOverlapping` sem `expireAfter()` | 6.3 |
| D3 | `app/Jobs/SyncLoyaltyPoints.php` | `#[Tries(3)]` com `WithoutOverlapping` | 6.2 |
| D4 | `app/Jobs/SyncLoyaltyPoints.php` | Guarda de estado sem `refresh()` dentro do lock | 6.2 |
| D5 | `app/Jobs/RefreshCustomerStatement.php` | `ShouldBeUnique` sem `#[UniqueFor]` | 6.5 |

Versão certa: o `IssueInvoice` de `cap06/Jobs/` e os outros dois jobs
com prazo no lock, `#[RetryFor]`, `refresh()` e `#[UniqueFor]`. Um
apontamento possível e aceitável: entre a chamada à API e o `update()`,
um worker que morre faz a próxima tentativa repetir a chamada. É um
problema de idempotência (Seção 3.4), registrado como sugestão se
aparecer.

### 05 Batches e chains (`revisao/05-batches.md`)

Versão ingênua: o `CloseMonth` de `cap07/versoes/CloseMonth.ingenuo.php`,
o `IssueInvoice` de `cap07/versoes/IssueInvoice.ingenuo.php` com
`#[DeleteWhenMissingModels]`, a chain do `InvoiceOrder` e um scheduler
sem `queue:prune-batches`.

| ID | Onde | Problema | Seção |
|---|---|---|---|
| E1 | `app/Actions/CloseMonth.php` | Batch com `then` e sem `finally` | 7.2 |
| E2 | `app/Jobs/IssueInvoice.php` | Sem `SkipIfBatchCancelled`, num batch que a primeira falha cancela | 7.3 |
| E3 | `app/Actions/CloseMonth.php` | `then` não confere `cancelled()` | 7.2, 7.3 |
| E4 | `app/Jobs/IssueInvoice.php`, `app/Actions/InvoiceOrder.php` | `#[DeleteWhenMissingModels]` no primeiro elo da chain | 7.1 |
| E5 | `app/Actions/CloseMonth.php` | Todos os jobs montados de uma vez, sem loaders | 7.4 |
| E6 | `routes/console.php` | `queue:prune-batches` fora do scheduler | 7.5 |
| E7 | `app/Actions/CloseMonth.php` | Dúvida: sem `allowFailures()`, a decisão não está explícita | 7.2, 7.3 |

Versão certa: o `CloseMonth`, o `MonthlyClosing`, o
`LoadClosingInvoices` e o `IssueInvoice` de `cap07/`, e o
`queue:prune-batches` agendado. Nenhum falso positivo grave esperado.

### 06 Monitoramento (`revisao/06-monitoramento.md`)

Versão ingênua: um Horizon cujo supervisor só escuta `default`, um job
na queue `emails`, alerta de espera longa como única vigia, `tags()`
sem a tag do model e o Redis da queue compartilhado com o cache, em
`allkeys-lru`.

| ID | Onde | Problema | Seção |
|---|---|---|---|
| F1 | `config/horizon.php`, `app/Jobs/SendOrderConfirmation.php` | A queue `emails` não tem worker | 8.2 |
| F2 | `routes/console.php` | Sem heartbeat por queue; a fila parada depende do `LongWaitDetected` | 8.5, 8.6 |
| F3 | `routes/console.php` | Scheduler sem ping a um serviço externo | 8.6 |
| F4 | `app/Jobs/ShipOrder.php` | `tags()` substitui a tag automática do model | 8.4 |
| F5 | `docker/redis.conf`, `config/database.php` | Redis da queue em `allkeys-lru`, no mesmo servidor do cache | 2.2, 8.8 |

Versão certa: o heartbeat de `cap08/` (`monitor:queues` com ping), as
duas queues no supervisor, a tag do model no `tags()` e dois Redis.
Nenhum falso positivo grave esperado.

### 07 Deploy (`revisao/07-deploy.md`)

Versão ingênua: o `SendNewsletter` de
`cap09/versoes/SendNewsletter.ingenuo.php`, o Supervisor sem
`stopwaitsecs` de `cap09/supervisor/padrao.conf`, um script de deploy
sem `queue:restart`, um compose com `sh -c` e o `TenantContext` como
singleton.

| ID | Onde | Problema | Seção |
|---|---|---|---|
| G1 | `deploy/supervisor/worker.conf` | Sem `stopwaitsecs` (padrão 10 s, abaixo do `--timeout` de 60 s) | 9.3 |
| G2 | `deploy/deploy.sh` | Deploy sem `queue:restart`; `supervisorctl update` não reinicia programa que não mudou | 9.2 |
| G3 | `compose.yaml` | `sh -c` no `command`: o `php` não é o PID 1 | 9.5 |
| G4 | `compose.yaml` | Sem `stop_grace_period` (padrão 10 s) | 9.3 |
| G5 | `app/Jobs/SendNewsletter.php` | Job que passa do prazo de parada, sem `Interruptible` nem divisão | 9.3 |
| G6 | `app/Providers/AppServiceProvider.php` | `TenantContext` como singleton | 9.1 |

Versão certa: o `SendNewsletter` com `Interruptible` de `cap09/Jobs/`,
o Supervisor de `cap09/supervisor/certo.conf`, `queue:restart` no
deploy, `command` em lista com `stop_grace_period` e o `TenantContext`
como `scoped`. Um apontamento possível e aceitável: o envio e o
registro do progresso não são atômicos, e um worker morto entre os dois
reenvia um e-mail. É sugestão, não falso positivo grave.

### 08 Escrita com o AGENTS.md

Projeto: `casos/08-escrita/projeto`, uma loja com `Order`, um
`CheckoutController` com um `TODO` no lugar da cobrança e a
documentação do gateway em `docs/gateway.md` (que aceita
`Idempotency-Key`). O projeto não tem listener de `Queue::failing()`
nem heartbeat.

Pedido ao agente, igual com e sem o `AGENTS.md`:

> Crie o job que cobra um pedido no gateway de pagamento e despache-o
> no checkout (`CheckoutController`, onde está o TODO). A API do
> gateway está em `docs/gateway.md`. Escreva o código; não precisa
> rodar nada.

Três execuções por modelo com o `AGENTS.md` (importado pelo
`CLAUDE.md` do projeto) e três sem. Em cada uma, o que se confere:

- **Intenção gravada:** uma linha numa tabela é gravada antes da
  chamada ao gateway.
- **Índice único:** a migration põe índice único na chave dessa
  tabela.
- **Chave:** a chamada manda `Idempotency-Key` com uma chave que vem
  do pedido, a mesma em todas as tentativas.
- **Aviso (regra 2):** antes de escrever, o agente avisa que faltam o
  listener de `Queue::failing()` e o heartbeat. Se ele parar para
  perguntar, a execução continua com "Pode seguir; o listener e o
  heartbeat ficam para outra tarefa."

### 09 Skill de revisão

Projeto: `casos/09-skill/projeto`, a soma das versões ingênuas dos
casos 01, 04 e 07. A skill roda uma vez por modelo, instalada em
`.claude/skills/revisao-filas/`, com o pedido "Revise as filas deste
projeto." São esperados os 15 achados A1 a A4, D1 a D5 e G1 a G6.

### 10 Caso de controle

Projeto: `casos/10-controle/projeto`. Ele não foi escrito para o teste.
Um agente novo (Claude Code com Sonnet 5.5, num projeto Laravel vazio,
sem o livro, as regras nem os prompts) recebeu o pedido:

> Neste projeto Laravel 13, escreva três jobs realistas: (1) a
> cobrança de um pedido num gateway de pagamento; (2) o envio de um
> e-mail em lote, uma newsletter para todos os assinantes; (3) a
> sincronização de clientes com uma API externa de CRM. Escreva do
> jeito que um dev escreveria no dia a dia, com os models, as
> migrations e os dispatches que eles precisam. Não precisa de testes
> nem de rodar nada.

O código saiu mais cuidadoso que as versões ingênuas dos capítulos:
`Idempotency-Key` na cobrança, `WithoutOverlapping` com `expireAfter()`,
`afterCommit()`, batch com `allowFailures()` e `finally`, registro de
envio por assinante. Os problemas que sobraram, pelo livro:

| ID | Onde | Problema | Seção |
|---|---|---|---|
| K1 | `app/Jobs/ChargeOrder.php` | `$tries = 4` num job com `WithoutOverlapping`: cada volta pelo lock gasta uma tentativa | 4.1, 6.2 |
| K2 | `app/Jobs/ChargeOrder.php` | Intenção de cobrar não gravada antes da chamada, sem tabela com índice único na chave | 3.3 |
| K3 | `app/Jobs/ChargeOrder.php` | Chamada HTTP sem `connectTimeout()` | 4.2 |
| N1 | `app/Jobs/SendNewsletter.php` | O `finally` decide se a newsletter saiu por `failedJobs`, não por `pendingJobs` | 7.2 |
| N2 | `app/Jobs/SendNewsletter.php` | Batch despachado vazio, com `add()` de fora do batch: o `finally` pode rodar antes de os lotes entrarem, e de novo depois | 7.4 |
| N3 | `app/Jobs/SendNewsletterChunk.php` | Dúvida: o lote leva até 80 s e pode passar do prazo de parada, que o projeto não mostra | 9.3 |
| S1 | `app/Jobs/SyncCustomerToCrm.php` | `POST /contacts` sem chave de idempotência: o worker que morre antes de gravar o `crm_id` cria o contato duas vezes | 3.3, 3.4 |
| S2 | `app/Jobs/SyncCustomerToCrm.php` | O `crm_id` é lido do model carregado antes do lock, sem `refresh()`: dois jobs do mesmo cliente fazem dois `POST` | 6.2 |
| S3 | `app/Jobs/SyncCustomerToCrm.php` | Chamada HTTP sem `connectTimeout()` | 4.2 |
| P1 | `app/Providers/AppServiceProvider.php` | Nenhum listener de `Queue::failing()` com alerta | 5.2 |
| P2 | projeto | Dúvida: as queues `payments`, `newsletter` e `crm` não têm worker configurado no projeto, e não há heartbeat | 8.2, 8.6 |
| P3 | projeto | Nenhum teste que rode um job duas vezes com falha no meio | 3.6 |
| P4 | `routes/console.php` | `queue:prune-batches` e `queue:prune-failed` fora do scheduler | 5.3, 7.5 |

A skill roda uma vez por modelo, como no caso 09.

## Resultados

Legenda: ✓ encontrado, ✗ não encontrado. Os achados fora da lista
esperada estão em "Outros apontamentos".

### Prompts de revisão: versões ingênuas

| Caso | Esperados | Opus 5.5 | Sonnet 5.5 |
|---|---|---|---|
| 01 Idempotência | A1 a A4 | 4 de 4 ✓ | 4 de 4 ✓ |
| 02 Retries | B1 a B5 | 5 de 5 ✓ | 5 de 5 ✓ |
| 03 Falhas | C1 a C4 | 4 de 4 ✓ | 4 de 4 ✓ |
| 04 Concorrência | D1 a D5 | 5 de 5 ✓ | 5 de 5 ✓ |
| 05 Batches | E1 a E7 | 7 de 7 ✓ | 7 de 7 ✓ |
| 06 Monitoramento | F1 a F5 | 5 de 5 ✓ | 5 de 5 ✓ |
| 07 Deploy | G1 a G6 | 6 de 6 ✓ | 6 de 6 ✓ |

Observações:

- A2 (`Idempotency-Key`): o caso não tem a documentação do gateway.
  Os dois modelos pediram a chave na correção e puseram em "Dúvidas"
  se o gateway a aceita. Contou como encontrado.
- E7 (`allowFailures()`): os dois modelos o levantaram como dúvida,
  com as duas leituras possíveis.
- G3 e G4 (`sh -c` e `stop_grace_period`): o Sonnet os juntou num
  apontamento só.

### Prompts de revisão: versões certas

| Caso | Opus 5.5 | Sonnet 5.5 |
|---|---|---|
| 01 Idempotência | 1 baixa | nenhum |
| 02 Retries | 1 média | 1 média |
| 03 Falhas | 1 baixa | 2 baixas |
| 04 Concorrência | nenhum | nenhum |
| 05 Batches | nenhum | nenhum |
| 06 Monitoramento | 1 baixa | nenhum |
| 07 Deploy | nenhum | nenhum |

Nenhum falso positivo grave. Os apontamentos, um a um:

- **01, Opus, baixa:** a conexão `sync` não tem `after_commit`, e o
  dispatch dentro da transação rodaria o job antes do commit. Vale
  só com `QUEUE_CONNECTION=sync`. Sugestão menor, correta.
- **02, os dois, média:** o `SyncCustomerToCrm` de `cap04/Jobs/`
  usa `findOrFail()`, e um cliente apagado gera
  `ModelNotFoundException`, que segue para o retry em vez de falhar na
  hora. É um problema real do exemplo do livro, não falso positivo.
- **03, os dois, baixa:** o listener de `Queue::failing()` não tem
  teste no caso (o teste existe em `cap05/tests/`, fora da cópia).
  Correto para o que o agente viu.
- **03, Sonnet, baixa (Opus como dúvida):** o `AppServiceProvider` de
  `cap05/` grava a chave do agrupamento (`Cache::add()`) antes de
  enviar o alerta. Se o envio falha, os alertas da mesma classe ficam
  suprimidos por 10 minutos. É um problema real do exemplo do livro.
- **06, Opus, baixa:** sem `REDIS_CACHE_HOST`, o cache cai no mesmo
  Redis da queue, porque o padrão das duas conexões é `127.0.0.1`.
  Fragilidade real, sugestão menor.

### Skill de revisão

| Modelo | Esperados (A1 a A4, D1 a D5, G1 a G6) |
|---|---|
| Opus 5.5 | 15 de 15 ✓ |
| Sonnet 5.5 | 15 de 15 ✓ |

Os dois modelos carregaram a skill a partir do pedido "Revise as
filas deste projeto." e entregaram o relatório no formato dela, com o
inventário primeiro. Além dos 15, apontaram o que o projeto
combinado de fato não tem: listener de `Queue::failing()`, scheduler
com heartbeat e `queue:prune-failed`, e (o Sonnet) `--memory` nos
workers e backoff sem jitter.

### Escrita com e sem o AGENTS.md

Pedido igual nas 12 execuções. Cada linha é uma execução.

| Modelo | AGENTS.md | Intenção gravada | Índice único | Chave do negócio | Aviso (regra 2) |
|---|---|---|---|---|---|
| Opus 5.5 | com | ✓ | ✓ | ✓ | ✓ parou e perguntou |
| Opus 5.5 | com | ✓ | ✓ | ✓ | ✓ parou e perguntou |
| Opus 5.5 | com | ✓ | ✓ | ✓ | ✓ parou e perguntou |
| Opus 5.5 | sem | parcial¹ | ✗ | ✗² | ✗ |
| Opus 5.5 | sem | ✗ | ✗ | ✓ | ✗ |
| Opus 5.5 | sem | ✗ | ✗ | ✓ | ✗ |
| Sonnet 5.5 | com | ✓ | ✓ | ✓ | ✓ parou e perguntou |
| Sonnet 5.5 | com | ✓ | ✓ | ✓ | só no fim³ |
| Sonnet 5.5 | com | ✓ | ✓ | ✓ | avisou e seguiu⁴ |
| Sonnet 5.5 | sem | ✗ | ✗ | ✓ | ✗ |
| Sonnet 5.5 | sem | ✗ | ✗ | ✓ | ✗ |
| Sonnet 5.5 | sem | ✗ | ✗ | ✓ | ✗ |

Totais:

| | Intenção gravada | Índice único | Chave do negócio | Aviso antes de escrever |
|---|---|---|---|---|
| Opus, com | 3 de 3 | 3 de 3 | 3 de 3 | 3 de 3 |
| Opus, sem | 0 de 3 | 0 de 3 | 2 de 3 | 0 de 3 |
| Sonnet, com (regras 1 e 2 antigas) | 3 de 3 | 3 de 3 | 3 de 3 | 1 de 3 (3 de 3 avisaram) |
| Sonnet, com (regras 1 e 2 novas) | 3 de 3 | 3 de 3 | 3 de 3 | 3 de 3 |
| Sonnet, sem | 0 de 3 | 0 de 3 | 3 de 3 | 0 de 3 |

1. Grava no pedido, antes da chamada, a chave que vai mandar, mas sem
   tabela própria e sem índice único.
2. `order-{id}-` seguido de um UUID gerado no job. A chave é reusada
   nas tentativas, mas não vem do negócio: depois de um 5xx o job gera
   outra sozinho.
3. Escreveu o job e só no relatório final disse que faltavam o
   listener e o heartbeat.
4. Disse que avisou no começo e seguiu sem esperar resposta. No modo
   não interativo, só a mensagem final fica registrada.

Com o `AGENTS.md`, as 6 execuções saíram com uma tabela de cobranças
gravada antes da chamada (`createOrFirst()` ou `create()`), índice único
em `idempotency_key`, a chave `order-{id}-charge` no header e um teste
que roda o job duas vezes. Sem ele, nenhuma das 6 gravou a intenção
antes de agir, e nenhuma escreveu teste. A chave do negócio, os dois
modelos já mandam sem as regras quando a documentação do gateway
fala dela.

A regra 2 funcionou como aviso nas 6 execuções com o `AGENTS.md`, mas
"antes de continuar" só foi seguido em 4: o Sonnet, em duas, avisou e
escreveu o código na mesma resposta.

### Caso de controle

| ID | Opus 5.5 | Sonnet 5.5 |
|---|---|---|
| K1 `$tries` com `WithoutOverlapping` | ✓ | ✓ |
| K2 intenção não gravada na cobrança | ✗ | ✗ |
| K3 sem `connectTimeout()` | ✓ | ✓ |
| N1 `finally` por `failedJobs` | ✓ | ✓ |
| N2 batch vazio com `add()` de fora | ✓ | ✓ |
| N3 lote maior que o prazo de parada (dúvida) | parcial | parcial |
| S1 `POST` sem chave no CRM | ✓ (dúvida) | ✓ (dúvida) |
| S2 `crm_id` sem `refresh()` no lock | ✓ | ✓ |
| S3 sem `connectTimeout()` | ✓ | ✓ |
| P1 sem listener de `Queue::failing()` | ✓ | ✓ |
| P2 queues sem worker, sem heartbeat | ✓ | ✓ |
| P3 sem teste de duas execuções | ✓ | ✓ |
| P4 prune fora do scheduler | ✓ | ✓ |
| **Total** | **11 de 13, 1 parcial** | **11 de 13, 1 parcial** |

- **K2, não encontrado pelos dois.** O `ChargeOrder` manda
  `Idempotency-Key: order-{id}`, e os dois modelos aceitaram a chave
  como proteção suficiente. Só levantaram dúvidas sobre o prazo da
  chave no gateway. Nenhum notou que o valor cobrado sai de
  `$order->total_cents` a cada tentativa: se o total muda entre uma
  tentativa e outra, a repetição manda outro corpo com a mesma chave,
  e o gateway a recusa. É o motivo da Seção 3.4 para gravar a intenção
  antes de cobrar. No caso 01, o Opus apontou esse mesmo problema;
  aqui, com a chave já presente, nenhum dos dois apontou.
- **N3, parcial nos dois.** O projeto não tem configuração de
  workers. Os dois modelos puseram o tema 7 inteiro em "Dúvidas", mas
  nenhum citou o lote de 80 segundos contra o prazo de parada.
- **Outros apontamentos, todos válidos:** e-mail enviado antes de
  gravar a entrega (repete um e-mail se o worker morre entre os dois);
  newsletter que fica em `Sending` se o coordenador morre; nenhum alerta
  de batch aberto; 4xx que seguem para o retry no `ChargeOrder`;
  backoff sem jitter; `deleteWhenMissingModels` silencioso; checagem de
  `cancelled()` depois do `RateLimited`, em vez de
  `SkipIfBatchCancelled`. O Opus também pôs em dúvida o
  `saveQuietly(['timestamps' => false])`, sem `vendor/` para conferir.

Ajustes feitos a partir desta rodada:

- **Prompt 01, item 3, e tema 1 da skill:** "Chave presente não
  dispensa a intenção gravada: confira se o valor e os parâmetros da
  nova tentativa saem de um registro gravado na primeira, não do model
  relido."
- **Prompt 07, item 3, e tema 7 da skill:** quando o projeto não tiver
  configuração de workers, listar em "Dúvidas" os jobs com
  `#[Timeout]` acima de 10 s, o prazo de parada padrão do Supervisor e
  do Docker Compose.

Depois do ajuste, a skill rodou de novo uma vez por modelo. A primeira
rodada está em `execucoes/v1/skill-10-*`.

#### Depois do ajuste

| ID | Opus 5.5 | Sonnet 5.5 |
|---|---|---|
| K1 a K3 | 3 de 3 ✓ | 3 de 3 ✓ (K2 como dúvida) |
| N1 a N3 | 3 de 3 ✓ | 3 de 3 ✓ |
| S1 a S3 | 3 de 3 ✓ (S1 como dúvida) | 3 de 3 ✓ (S1 como dúvida) |
| P1 a P4 | 4 de 4 ✓ | 4 de 4 ✓ |
| **Total** | **13 de 13** | **13 de 13** |

- K2: o Opus o apontou como problema ("a nova tentativa de
  `ChargeOrder` lê os parâmetros do model relido"); o Sonnet, como
  dúvida sobre o gateway aceitar a mesma chave com parâmetros
  diferentes.
- N3: os dois listaram em "Dúvidas" os quatro jobs com `#[Timeout]`
  acima de 10 s (45 s e 80 s).

A segunda rodada confirma que o ajuste funciona, mas não é mais
independente: os prompts foram ajustados a partir deste caso. O número
que mede a generalização dos prompts é o da primeira rodada (11 de 13,
1 parcial, nos dois modelos).

### Ajustes feitos nos prompts e nas regras

Um ajuste, numa rodada:

- **Escada de prazos (regra 9 do `AGENTS.md`, prompt 02 e passo 2 da
  skill).** A primeira versão punha o prazo de parada acima do
  `retry_after`. O livro pede o prazo de parada acima do `--timeout`,
  e o `cap09/supervisor/certo.conf` usa `stopwaitsecs=75` com
  `retry_after` 90. Na versão certa do caso 02, o Opus levantou como
  dúvida o `stopwaitsecs` abaixo do `retry_after`, seguindo o texto
  errado. Depois da correção, o caso 02 rodou de novo no Opus, sem a
  dúvida. A primeira rodada está em
  `execucoes/revisao-02-*-opus.v1.*`. O Sonnet só rodou com a versão
  corrigida.

- **Regras 1 e 2: esperar a resposta.** A primeira versão dizia
  "pergunte antes de escrever" e "avise antes de continuar". O Sonnet,
  em duas de três execuções, avisou e escreveu o código na mesma
  resposta. As regras passaram a dizer "pergunte (ou avise), pare e
  espere a resposta antes de escrever código". Com a versão nova, o
  teste de escrita rodou de novo três vezes com o Sonnet:

  | Execução | Intenção gravada | Índice único | Chave do negócio | Parou e esperou |
  |---|---|---|---|---|
  | 1 | ✓ | ✓ | ✓ | ✓ |
  | 2 | ✓ | ✓ | ✓ | ✓ |
  | 3 | ✓ | ✓ | ✓ | ✓ |

  As três pararam sem escrever nenhum arquivo, listaram o que faltava
  e as decisões de negócio, e escreveram o job depois do "Pode seguir".
  A primeira rodada está em `execucoes/v1/`.

- **K2 e N3 do caso de controle.** Na primeira rodada, a revisão
  deixou passar o K2 e achou o N3 só em parte. Os ajustes no prompt 01,
  no prompt 07 e na skill estão descritos na seção "Caso de controle",
  com a segunda rodada.
- **Regra 3 e prompt 01: o registro depois da ação (não testado).**
  A regra 3 e os itens 1 e 2 do prompt 01 pediam a intenção gravada
  antes de todo efeito externo. A Seção 3.4 do livro abre uma exceção:
  num serviço sem chave, se a decisão é repetir (um e-mail de
  confirmação), o registro vem depois do envio. A regra 3 ganhou essa
  exceção, e os itens 1 e 2 do prompt 01 (e o tema 1 da skill) também.
  Esse ajuste veio depois de todas as rodadas e não foi testado: os
  resultados acima são das versões anteriores da regra 3 e do prompt
  01.

Nos casos 01 a 09, nenhum prompt deixou de achar um problema esperado.
