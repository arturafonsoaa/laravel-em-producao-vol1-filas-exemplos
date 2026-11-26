# revisao-07-ingenuo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_016rMs7gXvWWhfF5P9kwWt8V","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n $f; done"}}]

# Revisão de filas: deploy dos workers

O repositório não tem `config/` (nem `cache.php`, `queue.php` ou `horizon.php`), nem Dockerfile, entrypoint ou migrations. O que consegui revisar foram o deploy, o Supervisor, o Compose, o job e o provider.

## 1. Problemas

### 1. O deploy não reinicia os workers
- **Onde:** `deploy/deploy.sh:15-16`
- **Item violado:** 1. Deploy que não reinicia todos os workers
- **Seção do livro:** 9.2
- **Gravidade:** alta
- **O que acontece:** o script termina com `supervisorctl reread` e `update`, e não roda `queue:restart`. O `update` só reinicia programas cujo `.conf` mudou. Os 4 workers continuam com o código antigo na memória até o `--max-time=3600`, ou seja, por até 1 hora. Nesse intervalo eles rodam código velho contra o banco já migrado (`migrate --force`, linha 10) e com o `config:cache` novo.
- **Correção sugerida:** depois do `config:cache`, adicionar `php artisan queue:restart`. Isso só funciona se o `CACHE_STORE` for compartilhado entre os servidores. Veja Dúvidas.

### 2. `SendNewsletter` passa do próprio timeout e reenvia para todos
- **Onde:** `app/Jobs/SendNewsletter.php:16-37`
- **Item violado:** 5. Job que pode passar do prazo de parada sem ser dividido e sem `Interruptible`
- **Seção do livro:** 9.3
- **Gravidade:** alta
- **O que acontece:** o job percorre todos os assinantes num só `handle` (`lazyById(100)->each`), com `#[Timeout(30)]`. Com uma lista grande, ele estoura os 30 s no meio. O worker marca a tentativa como falha e `#[Tries(3)]` refaz tudo do início, e quem já recebeu a newsletter recebe de novo. O mesmo acontece se o worker levar `SIGKILL` num deploy, porque o job volta à fila e recomeça do zero. Não existe marca de progresso por assinante, e o `sent_at` só é gravado no fim (linha 36).
- **Correção sugerida:** escolher uma das duas.
  - Dividir em um job pai que despacha jobs filhos por faixa de `id`, ou por lote com `Bus::batch`. Cada filho dura segundos e tem `Tries` pequeno.
  - Implementar `Interruptible` e gravar o último `id` enviado (cursor). Ao receber o sinal de parada, o job grava o cursor e devolve o job à fila.
  
  Nos dois casos, registrar o envio por assinante (tabela de entregas, ou o cursor) para o retry não duplicar.

### 3. Supervisor sem `stopwaitsecs`
- **Onde:** `deploy/supervisor/worker.conf:3`
- **Item violado:** 3. Prazo de parada menor ou igual ao `--timeout` do worker
- **Seção do livro:** 9.3
- **Gravidade:** alta
- **O que acontece:** o `stopwaitsecs` não existe, então vale o padrão de 10 s. O comando também não passa `--timeout`, e o padrão do worker é 60 s. O job leva 30 s por `#[Timeout]`. Quando o Supervisor para ou reinicia o programa, ele manda `SIGKILL` após 10 s, no meio do job. Isso corta o `SendNewsletter` com parte dos e-mails enviados, e o retry então duplica os envios (problema 2).
- **Correção sugerida:** adicionar `stopwaitsecs` maior que o maior timeout de job (por exemplo `stopwaitsecs=120`, ajustado depois que o problema 2 for resolvido). Declarar também `--timeout` explicitamente no `command`.

### 4. Compose sem `exec` e sem `stop_grace_period`
- **Onde:** `compose.yaml:12-13`
- **Item violado:** 4. `php` que não é o PID 1 (`sh -c` sem `exec`), e 3. Prazo de parada menor ou igual ao `--timeout`
- **Seção do livro:** 9.5 e 9.3
- **Gravidade:** alta
- **O que acontece:** o `command` é `sh -c "php artisan config:cache && php artisan queue:work ..."` sem `exec`. O PID 1 é o `sh`, e ele não repassa o `SIGTERM` ao `php` (no Alpine, o ash não faz `exec` no último comando). No `docker compose up -d` de um deploy, o worker não recebe o sinal e é morto com `SIGKILL` em 10 s, que é o `stop_grace_period` padrão. Esse prazo é menor que o `--timeout=60` e menor que a duração real do `SendNewsletter`.
- **Correção sugerida:**
  - Usar `command: sh -c "php artisan config:cache && exec php artisan queue:work redis --timeout=60 --max-time=3600"`. Melhor ainda, mover o `config:cache` para um entrypoint que termine com `exec "$@"` e deixar o `command` em formato de lista.
  - Adicionar `stop_grace_period: 90s` (ou outro valor maior que o `--timeout` e que o maior job).

### 5. `TenantContext` como `singleton`
- **Onde:** `app/Providers/AppServiceProvider.php:15`
- **Item violado:** 7. Estado de um job em `singleton`, em vez de `scoped`
- **Seção do livro:** 9.1
- **Gravidade:** média
- **O que acontece:** `TenantContext` guarda o `tenantId` em propriedade (`TenantContext.php:9`) e tem `set()`. Num worker de longa duração, o `singleton` sobrevive entre jobs. Se o job B não chamar `set()`, ele lê o tenant do job A. Isso é vazamento de dados entre clientes. Não achei no repositório quem chama `set()`, mas o provider declara o contexto como "da requisição ou do job atual", e é isso que o `scoped` garante.
- **Correção sugerida:** trocar por `$this->app->scoped(TenantContext::class);`. O worker limpa as instâncias `scoped` entre jobs.

## 2. Dúvidas

1. **Qual é o `CACHE_STORE` de produção?** Não há `config/cache.php` nem `.env` no repositório. O `queue:restart` do problema 1 só chega a todos os workers com um cache compartilhado, como `redis`. Com `file` em mais de um servidor, `array` ou `null`, o sinal se perde (item 2). Se for `file` ou `array`, passa a ser um problema à parte.
2. **Qual caminho de deploy está em uso: Supervisor ou Compose?** O `deploy.sh` diz "roda em cada servidor", e o Compose diz "servidor novo". Não há script que faça `docker compose pull/up` para o Compose. Se os workers do Compose recebem código novo só quando alguém troca a `TAG`, preciso saber como isso é feito. Preciso saber também se o `queue:restart` precisa rodar dentro do container do worker, e não no host.
3. **O serviço de e-mail aceita chave de idempotência?** Se aceitar, o retry do `SendNewsletter` pode reenviar sem duplicar. Se não, a solução tem que ser um registro de entrega por assinante.
4. **Qual é o `retry_after` da conexão `redis` em `config/queue.php`?** O arquivo não existe aqui. Se for menor que a duração do job, um segundo worker pode pegar o mesmo job enquanto o primeiro ainda roda.
5. **Quantos assinantes existem?** Isso define se o problema 2 já acontece hoje (mais de uns poucos milhares com SMTP síncrono estouram 30 s) ou se está latente.
6. **Quem chama `TenantContext::set()` e onde?** Se for um middleware de job registrado, o risco do problema 5 é menor, mas a correção continua valendo.

## 3. Conferido sem problema

- `deploy/supervisor/worker.conf`: tem `--max-time=3600` e `autorestart=true`, o que atende o item 6. O monitor de processos existe e o worker sobe de novo depois de sair.
- `compose.yaml`: o worker tem `--max-time=3600` e `restart: unless-stopped`, o que atende o item 6. O `redis` e o `app` não têm worker para revisar.
- `app/Services/NewsletterMailer.php`: sem estado, sem problema.
- `app/Models/NewsletterIssue.php` e `app/Models/Subscriber.php`: sem problema.
- Item 8: não vi mudança de payload nem migration no repositório. O job recebe só `NewsletterIssue $issue`, sem parâmetro novo, classe movida ou coluna apagada. Não há o que apontar.

Não alterei nenhum arquivo. Diga quais correções aprova que eu aplico.
