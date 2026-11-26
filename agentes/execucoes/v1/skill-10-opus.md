# skill-10-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_016DDXLoMCEQ33N9MXJSqoEu","tool_input":{"command":"for f in README.md composer.json $(git ls-files app config routes database resources); do echo \"=================== $f\"; cat -n \"$f\"; done; ls -R .claude","description":"Print all project source files"}},{"tool_name":"Bash","tool_use_id":"toolu_015diXTPkE9NHTobxk7vtEKV","tool_input":{"command":"git ls-files | xargs -d '\\n' grep -n '' ; ls -R .claude","description":"Print all tracked files with line numbers"}}]

# Revisão de filas: Loja (Laravel 13 + Horizon)

Não alterei nenhum arquivo. Como o projeto não tem testes, não rodei nada: a revisão é só leitura do código.

**Resumo:** os jobs são bem cuidados. Há chave de idempotência, lock por registro, `afterCommit`, `retryUntil` com `maxExceptions` e erro 4xx que falha na hora. Os riscos graves estão em volta deles: no repositório nenhum worker atende as queues `payments`, `newsletter` e `crm`; nada avisa quando um job falha ou uma fila para; e o envio da newsletter pode mandar o mesmo e-mail duas vezes ou ficar travado no meio.

## 1. Inventário

**Jobs**

| Job | Queue | Onde é despachado | Dispatch em transação? |
|---|---|---|---|
| `ChargeOrder` | `payments` | `PlaceOrder.php:23` | Sim, protegido por `afterCommit()` no construtor |
| `SendNewsletter` (coordenador) | `newsletter` | `SendNewsletterCommand.php:21` | Não |
| `SendNewsletterChunk` (job do batch) | `newsletter` | `SendNewsletter.php:76` | Não |
| `SyncCustomerToCrm` | `crm` | `UserObserver.php:16` e o scheduler em `routes/console.php:23` | O observer usa `ShouldHandleEventsAfterCommit` |

- `NewsletterMail` não vai para a queue: é enviado com `send()` de dentro do chunk. O projeto não tem listeners nem notifications na queue.
- **Batch:** `newsletter-{id}`, com `allowFailures()` e só um callback, o `finally`. Não há `then` nem chains.
- **Conexões:** só `redis`, com `retry_after` de 90 s e `after_commit` desligado. As queues usadas são `payments`, `newsletter`, `crm` e `default`.
- **Workers e deploy:** o repositório não tem `config/horizon.php`, Supervisor, systemd, Docker, Kubernetes nem script de deploy.
- **Scheduler:** uma única tarefa, `crm-sync-pending`, de hora em hora, com `onOneServer` e `withoutOverlapping`.

**Escada de prazos (conexão `redis`, `retry_after` de 90 s)**

| Job | HTTP | `$timeout` | `--timeout` | `retry_after` |
|---|---|---|---|---|
| ChargeOrder | 20 s, sem connectTimeout | 45 s | ? | 90 s ✔ |
| SyncCustomerToCrm | 2 × 20 s, por causa do PUT seguido de POST | 45 s | ? | 90 s ✔ |
| SendNewsletter | — | 80 s | ? | 90 s ✔, folga de 10 s |
| SendNewsletterChunk | SMTP, prazo fora do repo | 80 s | ? | 90 s ✔, folga de 10 s |

O `--timeout` do worker e o prazo de parada não estão no repositório. Pela escada, o `--timeout` do supervisor da `newsletter` precisa ficar entre 80 e 90 s. O padrão do Horizon é 60 s.

**Temas pulados:** o tema 7 (deploy) só deu para conferir em parte, porque não há nenhum arquivo de worker nem de deploy. Ele vai para as Dúvidas.

## 2. Problemas

### 1. Nenhum worker atende `payments`, `newsletter` e `crm` (alta)
- **Onde:** `composer.json:7`. O Horizon está instalado, mas não existe `config/horizon.php`.
- **Critério violado:** tema 6, item 1, queue sem worker.
- **Seção do livro:** 8.2
- **O que acontece:** sem a config publicada, o Horizon usa a config do pacote, que só processa `default`. As cobranças, as newsletters e o sync do CRM ficam parados na fila sem nenhum erro.
- **Correção sugerida:** publicar o `config/horizon.php` com supervisors para as três queues. Uma opção é deixar a `newsletter` num supervisor próprio, com `timeout` entre 80 e 90 s. Se a config já existe fora do repositório, versioná-la.

### 2. Nada avisa quando um job falha (alta)
- **Onde:** `app/Providers/AppServiceProvider.php:18`. Não existe `Queue::failing()` nem listener de `JobFailed`.
- **Critério violado:** tema 3, item 1.
- **Seção do livro:** 5.2
- **O que acontece:** um `ChargeOrder` que esgota as tentativas grava `PaymentError` e chama `Log::error` (`ChargeOrder.php:109`). Ninguém fica sabendo que há um pedido sem cobrança para conferir no gateway.
- **Correção sugerida:** registrar um `Queue::failing()` no `boot()`. A notification dele não deve ir para a queue, o envio fica dentro de `rescue()`, os alertas são agrupados por classe do job e o listener ganha um teste.

### 3. Nenhum heartbeat por queue (alta)
- **Onde:** `routes/console.php:19`. A única tarefa agendada é o sync do CRM.
- **Critério violado:** tema 6, item 2.
- **Seção do livro:** 8.5 e 8.6
- **O que acontece:** se os workers de uma queue param, por exemplo pelo problema 1, nada dispara. O `LongWaitDetected` do Horizon não detecta a fila parada.
- **Correção sugerida:** a cada minuto, o scheduler despacha um job de heartbeat em cada queue, e esse job grava um timestamp. Uma verificação fora dos workers alerta quando o timestamp fica velho.

### 4. Dois envios simultâneos do mesmo lote mandam e-mail em dobro (alta)
- **Onde:** `app/Jobs/SendNewsletterChunk.php:66-85`
- **Critério violado:** tema 1, item 2. A intenção não é gravada antes da ação, e conferir o estado antes de agir não basta.
- **Seção do livro:** 3.2 e 3.3
- **O que acontece:** a newsletter falha e o operador roda de novo o `newsletter:send`, que aceita o status `Failed`. Ao mesmo tempo, alguém roda `queue:retry` nos lotes falhos do batch antigo. As duas cópias leem `newsletter_deliveries` antes de qualquer `insertOrIgnore` e as duas enviam para os mesmos assinantes. O índice único só impede a linha duplicada; o e-mail duplicado sai do mesmo jeito.
- **Correção sugerida:** gravar a intenção antes do envio. Fazer o `insertOrIgnore` da linha de entrega e só enviar quando o insert afetar 1 linha. Assim, um worker que morre no meio perde aquele e-mail em vez de repetir (veja as Dúvidas). Outra opção é um `WithoutOverlapping` com a chave `newsletter-{id}`.

### 5. Newsletter fica presa em `Sending`, enviada pela metade e sem aviso (alta)
- **Onde:** `app/Jobs/SendNewsletter.php:28` e `:43-77`
- **Critério violado:** tema 1, item 2. O worker que morre entre agir e registrar deixa o estado velho.
- **Seção do livro:** 3.3
- **O que acontece:** o job marca a newsletter como `Sending`, cria o batch e começa a adicionar os lotes. Se ele estoura os 80 s ou o worker morre no meio, a newsletter fica `Sending` para sempre, com parte dos lotes enfileirada. Com `$tries = 1`, a nova tentativa falha, e um novo `newsletter:send` é recusado pela transição de status. O job não tem `failed()` que devolva o status.
- **Correção sugerida:**
  - Adicionar um `failed()` que só mexe em estado local e volta a newsletter para `Failed`.
  - Montar o batch com jobs carregadores dentro dele, que chamam `$this->batch()->add()`, em vez de adicionar tudo dentro do coordenador (o problema 7 tem o mesmo motivo).

### 6. O status do batch é decidido por `failedJobs`, e a newsletter fica `Failed` depois de um retry bem-sucedido (média)
- **Onde:** `app/Jobs/SendNewsletter.php:58-59`
- **Critério violado:** tema 5, item 4.
- **Seção do livro:** 7.2
- **O que acontece:** depois que o `finally` marca `Failed`, um `queue:retry` dos lotes falhos pode dar certo. Mesmo assim, o `finally` não roda de novo, porque o contador `failedJobs` não volta a zero, e não existe `then`. A newsletter fica `Failed` com todos os e-mails entregues.
- **Correção sugerida:** adicionar um `then` (`static fn`, conferindo `$batch->cancelled()`) que marca `Sent`. No `finally`, decidir por `pendingJobs > 0`.

### 7. O batch pode terminar antes de o coordenador adicionar todos os lotes (média)
- **Onde:** `app/Jobs/SendNewsletter.php:54-77`
- **Critério violado:** tema 5, item 7. O batch é montado de uma vez em vez de usar carregadores.
- **Seção do livro:** 7.4
- **O que acontece:** no reenvio de uma newsletter `Failed`, quase todos os lotes já foram entregues e terminam em milissegundos. O `pendingJobs` chega a 0 entre dois `add()`, e o `finally` marca `Sent` enquanto ainda faltam lotes. Ele pode rodar mais de uma vez, e o status oscila.
- **Correção sugerida:** a mesma do problema 5: adicionar os lotes a partir de carregadores dentro do batch.

### 8. `$tries = 4` junto com `WithoutOverlapping` em `ChargeOrder` (média)
- **Onde:** `app/Jobs/ChargeOrder.php:24` e `:48-50`
- **Critério violado:** tema 2, item 3, e tema 4, item 4.
- **Seção do livro:** 4.1, 4.5 e 6.2
- **O que acontece:** um segundo dispatch ou um `queue:retry` com a cobrança ainda em andamento volta à fila a cada 30 s e gasta uma tentativa a cada volta. Depois de 4 voltas ele falha com `MaxAttemptsExceededException`, sem erro de verdade. Esse falso alarme vai para `failed_jobs` e para o log de erro.
- **Correção sugerida:** trocar por `retryUntil()` com `$maxExceptions`, como já fazem os outros dois jobs.

### 9. `SyncCustomerToCrm` lê o `User` de antes do lock (média)
- **Onde:** `app/Jobs/SyncCustomerToCrm.php:70`
- **Critério violado:** tema 4, item 2, model sem `refresh()` dentro do lock.
- **Seção do livro:** 6.2
- **O que acontece:** o worker carrega o model antes de passar pelo `WithoutOverlapping`. Um job B do mesmo usuário pode carregar `crm_id = null` logo antes de o job A gravar o `crm_id` e soltar o lock. Aí B entra no lock e faz um segundo `POST /contacts`, o que cria um contato duplicado no CRM.
- **Correção sugerida:** usar `$user = $this->user->refresh();` no início do `handle()`.

### 10. O scheduler não manda ping a um serviço externo (média)
- **Onde:** `routes/console.php:25`
- **Critério violado:** tema 6, item 3.
- **Seção do livro:** 8.6
- **O que acontece:** se o cron ou o `schedule:work` para, o sync de hora em hora para junto, e o heartbeat do problema 3 também, tudo em silêncio.
- **Correção sugerida:** adicionar uma tarefa a cada minuto com `->pingOnSuccess(...)` para um serviço que avise quando o ping parar.

### 11. Nada avisa sobre um batch aberto além do prazo (média)
- **Onde:** `app/Jobs/SendNewsletter.php:54`
- **Critério violado:** tema 6, item 6.
- **Seção do livro:** 8.7
- **O que acontece:** uma newsletter com lotes em retry, que podem levar até 6 h pelo `retryUntil`, ou presa pelo problema 5, nunca gera alerta.
- **Correção sugerida:** uma verificação agendada que alerta sobre um `job_batches` sem `finished_at` depois de N horas, ou uma newsletter em `Sending` há tempo demais.

### 12. Nenhum teste roda os jobs com efeito externo duas vezes (média)
- **Onde:** `composer.json:10`. O PHPUnit está instalado, mas o projeto não tem `tests/`.
- **Critério violado:** tema 1, item 7.
- **Seção do livro:** 3.6
- **O que acontece:** o código não prova as garantias de `ChargeOrder`, `SendNewsletterChunk` e `SyncCustomerToCrm`, e uma mudança futura pode quebrá-las sem ninguém notar.
- **Correção sugerida:** para cada um dos três, um teste que roda o job duas vezes, com falha no meio, e conta as chamadas com `Http::fake` ou `Mail::fake`.

### 13. `ChargeOrder` tenta de novo erros que não mudam com a repetição (baixa)
- **Onde:** `app/Jobs/ChargeOrder.php:86-87`
- **Critério violado:** tema 2, item 5.
- **Seção do livro:** 4.6
- **O que acontece:** com 401, 403, 400 ou 404 (segredo errado, rota errada), o job faz mais 3 tentativas em cerca de 6 minutos antes de falhar. O `SyncCustomerToCrm` já trata esse caso.
- **Correção sugerida:** chamar `$this->fail()` nos 4xx que não sejam 408 nem 429.

### 14. Backoff fixo, sem jitter, contra o mesmo serviço (baixa)
- **Onde:** `ChargeOrder.php:41`, `SendNewsletterChunk.php:46` e `SyncCustomerToCrm.php:47`
- **Critério violado:** tema 2, item 4.
- **Seção do livro:** 4.4
- **O que acontece:** quando o gateway, o SMTP ou o CRM caem, todos os jobs que falharam juntos voltam juntos, no mesmo segundo.
- **Correção sugerida:** somar um `random_int()` a cada degrau dentro do `backoff()`.

### 15. Chamadas HTTP sem `connectTimeout()` explícito (baixa)
- **Onde:** `ChargeOrder.php:67` e `SyncCustomerToCrm.php:116`
- **Critério violado:** tema 2, item 2.
- **Seção do livro:** 4.2
- **O que acontece:** o `timeout(20)` já limita o total. O prazo de conexão fica no padrão implícito do framework, e um host que não responde gasta o prazo inteiro.
- **Correção sugerida:** adicionar `->connectTimeout(5)`.

### 16. `queue:prune-failed` e `queue:prune-batches` fora do scheduler (baixa)
- **Onde:** `routes/console.php`
- **Critério violado:** tema 3, item 4, e tema 5, item 9.
- **Seção do livro:** 5.3 e 7.5
- **O que acontece:** `failed_jobs` e `job_batches` crescem sem limite.
- **Correção sugerida:** agendar `queue:prune-failed --hours=...`, com retenção maior que o tempo que o time leva para tratar uma falha, e `queue:prune-batches --unfinished=...`.

## 3. Dúvidas

1. **O CRM deduplica por `external_id`?** Se não deduplica, o `POST /contacts` de `SyncCustomerToCrm.php:81-85` cria contato duplicado quando o worker morre ou estoura o timeout entre o POST e a gravação do `crm_id`. O job também não tem `failOnTimeout`. Se o CRM aceita chave de idempotência, enviar `user-{id}`. Se não aceita, gravar a intenção antes do POST (tema 1, item 1, e tema 4, item 1).
2. **Quanto tempo a `Idempotency-Key` vale no gateway?** O comentário em `ChargeOrder.php:99` sugere um `queue:retry` manual depois de conferir o painel. Se o retry acontecer depois que a chave expira, que costuma ser 24 h, o gateway cobra de novo.
3. **Na newsletter, é melhor repetir ou perder um e-mail?** Hoje o job envia e depois registra, então repete se o worker morrer no meio. A correção do problema 4 inverte isso. A decisão é de vocês.
4. **`saveQuietly(['timestamps' => false])`** (`SyncCustomerToCrm.php:108`): até onde sei, o `save()` não aceita a opção `timestamps`. Não há `vendor/` para confirmar na versão 13. Se a opção for ignorada, o `updated_at` passa do `crm_synced_at` a cada sync, e o scheduler reenvia todos os usuários de hora em hora, para sempre. Isso fica fora dos critérios, mas vale um teste ou trocar por `User::withoutTimestamps(...)`.
5. **Deploy dos workers (tema 7) e escada:** onde estão o Supervisor, o Docker ou o Kubernetes e o script de deploy? Preciso deles para conferir o `horizon:terminate` no lugar certo, um prazo de parada maior que o `--timeout`, o PHP como PID 1 e `--memory`/`--max-jobs`.
6. **Cache e Redis:** qual cache store está em uso (afeta os locks e o sinal de restart, tema 4 item 7 e tema 7 item 2)? O Redis da queue é separado do Redis do cache e usa `noeviction` (tema 6, item 7)? O `config/cache.php` e o `config/database.php` não estão no repositório.
7. **`deleteWhenMissingModels` em `ChargeOrder`:** se o pedido for apagado, o job some em silêncio. Isso é aceitável, ou esse descarte precisava aparecer?

## 4. Conferido sem problema

- `app/Actions/PlaceOrder.php`: o `afterCommit()` cobre o dispatch dentro da transação.
- `app/Observers/UserObserver.php`: usa `ShouldHandleEventsAfterCommit`.
- `app/Console/Commands/SendNewsletterCommand.php`.
- `app/Mail/NewsletterMail.php`.
- `app/Providers/AppServiceProvider.php`: os rate limiters (falta só o listener do problema 2).
- As migrations: há índice único em `newsletter_deliveries`, em `gateway_charge_id` e em `crm_id`.
- A tarefa agendada `crm-sync-pending`.
- Em `ChargeOrder` estão certos:
  - a chave de idempotência vem do negócio;
  - o `fresh()` é feito dentro do lock;
  - `expireAfter` (120 s) é maior que `$timeout` (45 s);
  - `failOnTimeout` está ligado;
  - o `failed()` só mexe em estado local.
- Em `SendNewsletterChunk` e `SyncCustomerToCrm` estão certos:
  - `retryUntil` com `maxExceptions`;
  - o trait `Batchable` e a conferência de batch cancelado;
  - `ShouldBeUniqueUntilProcessing` com `uniqueFor`;
  - o 4xx vai para `fail()`.

Me diga quais itens quer que eu corrija e respondo as dúvidas que dependerem de leitura de código.
