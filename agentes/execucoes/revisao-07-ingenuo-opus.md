# revisao-07-ingenuo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01JHnQwmHsWDkdJixSWbXivF","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all tracked files with line numbers"}},{"tool_name":"Bash","tool_use_id":"toolu_016WMmHQPgMU8HxsApd6SVs3","tool_input":{"command":"git ls-files | xargs -I{} sh -c 'echo \"=== {}\"; cat -n \"{}\"'","description":"Print all tracked files with line numbers"}}]

## Problemas

### 1. O deploy não reinicia os workers
- **Onde:** `deploy/deploy.sh:15-16`
- **Item violado:** 1. Deploy que não reinicia todos os workers (sem `queue:restart` ou `horizon:terminate`)
- **Seção do livro:** 9.2
- **Gravidade:** alta
- **O que acontece:** `supervisorctl reread` e `update` só reiniciam um programa quando o `worker.conf` mudou. Num deploy comum, os 4 workers continuam com o código antigo carregado na memória por até 1 h, até o `--max-time=3600` (`worker.conf:3`). Nesse tempo eles rodam contra o schema novo, porque o `migrate --force` roda na linha 10, e nada avisa.
- **Correção sugerida:** acrescentar `php artisan queue:restart` no fim do script, depois do `migrate` e dos caches. Ele roda em cada servidor, a mesma máquina dos workers. O pré-requisito é um cache compartilhado (ver Dúvidas).

### 2. `SendNewsletter` percorre todos os assinantes num job só, sem divisão e sem `Interruptible`
- **Onde:** `app/Jobs/SendNewsletter.php:16-36`
- **Item violado:** 5. Job que pode passar do prazo de parada sem ser dividido e sem `Interruptible`
- **Seção do livro:** 9.3
- **Gravidade:** alta
- **O que acontece:** o job envia um e-mail por assinante com `lazyById(100)` e tem `#[Timeout(30)]`. Se a base tem mais assinantes do que cabem em 30 s, o job morre no timeout. O mesmo acontece se ele for parado no deploy, já que o prazo é de 10 s (itens 3 e 4). Como `sent_at` só é gravado no fim (linha 36) e nada guarda o progresso, cada uma das 3 tentativas (`#[Tries(3)]`) recomeça do primeiro assinante. Os primeiros recebem a newsletter até 3 vezes e os últimos podem nunca receber.
- **Correção sugerida:** dividir o trabalho. Um job "pai" percorre os IDs em blocos e despacha um job por assinante (ou por bloco) com `Bus::batch`, e grava `sent_at` no `then()` do batch. Também dá para registrar o envio por assinante, numa tabela ou coluna `newsletter_sends(issue_id, subscriber_id)` com unique, e pular quem já recebeu. A alternativa é implementar `Interruptible`, salvar o último ID processado e devolver o job à fila com `release()`, mas dividir é mais simples aqui.

### 3. Worker do Compose com `sh -c` sem `exec`: o `php` não é o PID 1
- **Onde:** `compose.yaml:12`
- **Item violado:** 4. Container em que o `php` não é o PID 1 (`command` em string ou `sh -c` sem `exec`)
- **Seção do livro:** 9.5
- **Gravidade:** alta
- **O que acontece:** a cada deploy, com `TAG` nova e o container recriado, o `SIGTERM` vai para o `sh`, que não o repassa ao `php artisan queue:work`. Depois de 10 s o Docker manda `SIGKILL`, e o job em andamento morre no meio, sem terminar e sem liberar a reserva.
- **Correção sugerida:** tirar o `config:cache` do `command`, de preferência para o build da imagem ou para um entrypoint, e usar a forma de lista: `command: ["php", "artisan", "queue:work", "redis", "--timeout=60", "--max-time=3600"]`. Se precisar manter o `sh -c`, use `sh -c "php artisan config:cache && exec php artisan queue:work ..."`.

### 4. Compose sem `stop_grace_period`: o padrão de 10 s é menor que `--timeout=60`
- **Onde:** `compose.yaml:9-13` (serviço `worker`)
- **Item violado:** 3. Prazo de parada menor ou igual ao `--timeout` do worker (`stop_grace_period` padrão 10 s)
- **Seção do livro:** 9.3
- **Gravidade:** alta
- **O que acontece:** mesmo com o item 3 corrigido, um job que leve mais de 10 s leva `SIGKILL` quando o container é parado no deploy.
- **Correção sugerida:** `stop_grace_period: 70s`, maior que o `--timeout=60` com folga.

### 5. Supervisor sem `stopwaitsecs`: o padrão de 10 s é menor que o timeout do worker
- **Onde:** `deploy/supervisor/worker.conf:1-9` (falta `stopwaitsecs`; o `command` da linha 3 não tem `--timeout`, então vale o padrão de 60 s)
- **Item violado:** 3. Prazo de parada menor ou igual ao `--timeout` do worker (`stopwaitsecs` ausente, padrão 10 s)
- **Seção do livro:** 9.3
- **Gravidade:** média
- **O que acontece:** quando o `worker.conf` muda e o `supervisorctl update` reinicia o grupo, e também num `supervisorctl restart` ou num reboot, o worker recebe `SIGTERM` e, 10 s depois, `SIGKILL` no meio do job. Fica como média porque, com o `queue:restart` do problema 1, o deploy comum passa a sair pelo caminho gracioso, e o kill só acontece nesses casos.
- **Correção sugerida:** deixar o `--timeout=60` explícito no `command` e acrescentar `stopwaitsecs=70`.

### 6. `TenantContext` com estado registrado como `singleton`
- **Onde:** `app/Providers/AppServiceProvider.php:15` (estado em `app/Services/TenantContext.php:9`)
- **Item violado:** 7. Estado de um job em `singleton` em vez de `scoped`
- **Seção do livro:** 9.1
- **Gravidade:** média
- **O que acontece:** o comentário diz que o objeto guarda "o cliente da requisição ou do job atual", mas no worker um singleton vive o processo inteiro. Se o job A chama `set(5)` e o job B, de outro cliente, não chama `set()`, o B lê o tenant 5. Hoje nenhum código do repositório chama `set()` ou `id()`, então o efeito depende de quem passar a usar a classe.
- **Correção sugerida:** trocar por `$this->app->scoped(TenantContext::class);`. O Laravel descarta instâncias `scoped` a cada job e a cada requisição.

## Dúvidas

1. **`CACHE_STORE` (item 2):** o repositório não tem `config/cache.php` nem `.env`, então não dá para saber se o `queue:restart` chegaria aos workers.
   - Nos servidores com Supervisor, o script roda em cada servidor, e `file` funcionaria porque os workers são locais. Já `array` ou `null` não funcionariam.
   - No Compose, `app` e `worker` são containers separados. Se o `queue:restart` rodar no `app` com `CACHE_STORE=file`, o sinal não chega ao `worker`. O `redis` já existe no Compose, e eu usaria `CACHE_STORE=redis`. Qual é o valor em produção?
2. **Como é o deploy do Compose?** Não há script para ele. Se for `docker compose up -d` com `TAG` nova, os containers são recriados e o código novo entra, valendo então os problemas 3 e 4. Se o processo for outro, me diga qual.
3. **O envio de e-mail pode rodar duas vezes?** O `NewsletterMailer` (`app/Services/NewsletterMailer.php:18-19`) não usa chave de idempotência. É aceitável o assinante receber a mesma edição duas vezes num retry, ou o provedor de e-mail tem deduplicação? Isso decide entre só dividir o job e também gravar o envio por assinante (problema 2).
4. **Ordem entre migration e workers (item 8):** o `migrate --force` (`deploy.sh:10`) roda enquanto os workers antigos ainda processam a fila. Não há migrations no repositório para conferir. Vocês seguem a regra de apagar coluna só no deploy seguinte ao que deixou de lê-la?

## Conferido sem problema

- **Item 6:** os dois workers têm `--max-time=3600` (`worker.conf:3`, `compose.yaml:12`) e um monitor que os sobe de novo (`autorestart=true` no Supervisor, `restart: unless-stopped` no Compose). Sem `--memory` explícito, vale o padrão de 128 MB.
- **Item 8, payload do `SendNewsletter`:** o construtor recebe só um model (`NewsletterIssue`), que o `Queueable` serializa por ID. O histórico tem um commit só, então não há renomeação, mudança de parâmetro ou classe apagada com payloads antigos na fila.
- **`app/Models/Subscriber.php`, `app/Models/NewsletterIssue.php`, `app/Services/NewsletterMailer.php`:** nada que viole os itens. A dúvida 3 é sobre o comportamento do provedor de e-mail, não sobre um defeito do código.
- **Horizon e Kubernetes:** não existem neste projeto (não há `config/horizon.php` nem manifests).

Não alterei nenhum arquivo. Aplico as correções só depois que você aprovar.
