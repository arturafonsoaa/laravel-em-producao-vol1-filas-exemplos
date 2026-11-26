# revisao-07-certo-opus

- modelo: claude-opus-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01PHVFE1gDiezyvL92TtV68c","tool_input":{"command":"for f in $(git ls-files); do echo \"=== $f\"; cat -n \"$f\"; done","description":"Print all files with line numbers"}},{"tool_name":"Bash","tool_use_id":"toolu_01RxLt2WygnzwDoVP4uzyAor","tool_input":{"command":"git ls-files | xargs -d '\\n' grep -n '' ","description":"Print all files with line numbers"}}]

Revisei os 9 arquivos do repositório e não alterei nenhum. Nenhum dos 8 itens tem violação comprovada no código. Os pontos que dependem de algo fora do repositório estão em "Dúvidas".

## 1. Problemas

Nenhum confirmado. Cada item, com o trecho que mostra que está atendido:

| Item | Onde | Evidência |
|---|---|---|
| 1. Reinício dos workers | `deploy/deploy.sh:17` | `php artisan queue:restart` roda em cada servidor (linha 2: "roda em cada servidor"), depois do `config:cache`. No container, os workers sobem de novo quando são recriados com o `TAG` novo (`compose.yaml:10`). |
| 3. Prazo de parada > `--timeout` | `deploy/supervisor/worker.conf:12` e `compose.yaml:15` | `stopwaitsecs=75` contra `--timeout=60`, e `stop_grace_period: 75s` contra `--timeout=60`. O job ainda limita a 30 s (`SendNewsletter.php:19`). `stopasgroup` e `killasgroup` estão ligados. |
| 4. PID 1 no container | `compose.yaml:13` | O `command` está em forma de lista (exec), sem `sh -c`, então o `php` é o PID 1 e recebe o `SIGTERM`. |
| 5. Job longo | `app/Jobs/SendNewsletter.php:22,32-51` | Implementa `Interruptible`, grava `last_subscriber_id` a cada envio (linha 54), dá `release()` e recomeça do ponto gravado (linha 39). Como o modelo é serializado, cada tentativa relê a linha do banco e vê o progresso atualizado. |
| 6. Limites e monitor | `worker.conf:5,7` e `compose.yaml:13,16` | `--max-time=3600` nos dois. O Supervisor tem `autorestart=true` e o Compose tem `restart: unless-stopped`. |
| 7. Estado entre jobs | `app/Providers/AppServiceProvider.php:16` | `TenantContext` está registrado com `scoped`. Não há propriedade estática. O `$stopping` do job é da instância. |
| 8. Payload compatível | `SendNewsletter.php:28-30` | O construtor tem um único parâmetro. Há um só commit (`base`) e nenhuma migration no repositório, então não existe mudança de assinatura nem coluna apagada para comparar. |

## 2. Dúvidas

1. **Item 2, cache do `queue:restart`:** não há `config/cache.php` nem `.env` no repositório. Só o comentário em `deploy.sh:16` afirma que o cache é um Redis compartilhado pelos quatro servidores. Se o `CACHE_STORE` de produção for `file`, `array` ou um Redis local de cada máquina, o sinal não chega aos outros servidores e os workers deles continuam com o código antigo. Confirme o `CACHE_STORE` e o `REDIS_HOST` do cache em produção.
2. **Deploy do servidor em container:** nenhum script do repositório faz o deploy do `compose.yaml`. O `deploy.sh` não serve para ele, porque faz `cd /var/www/app` e `git reset`. Preciso saber três coisas:
   - Quem troca o `TAG` e roda `docker compose up -d`?
   - O `TAG` é imutável (o SHA do commit), ou é algo como `latest`? Se for `latest`, o Compose pode não recriar o container.
   - Esses workers consomem a mesma fila dos quatro servidores? Se consumirem, ficam com o código antigo até o container ser recriado.
3. **Redis do Compose sem volume (`compose.yaml:18-19`):** se a fila do servidor novo fica nesse Redis, recriar o container (por um `down` ou por uma imagem nova do Redis) apaga os jobs pendentes. Isso não está entre os 8 itens, mas toca no "o que estava na fila continua funcionando". Qual Redis a fila usa ali?
4. **Migrations contra jobs na fila (item 8):** `deploy.sh:10` roda o `migrate` antes do `queue:restart`. Enquanto a migration roda, os workers antigos já leem o schema novo. Hoje nada quebra, porque não há migration no repositório. Mas `SendNewsletter` depende de `last_subscriber_id` e `sent_at`, e qualquer migration futura que apague ou renomeie essas colunas precisa ir em dois deploys. Essa é a regra da equipe?
5. **Envio duplicado no `#[Timeout(30)]`:** não é um dos 8 itens, porque o deploy usa o `SIGTERM` e o job trata esse sinal. Mas o envio de um boletim inteiro passa dos 30 s. Quando o tempo estoura, o worker morre por `SIGALRM`. Se isso cair entre o `send` (linha 53) e o `update` (linha 54), aquele assinante recebe o e-mail duas vezes. O e-mail duplicado é aceitável, ou o mailer tem chave de idempotência? Os 30 s foram escolhidos de propósito?

## 3. Conferido sem problema

- `deploy/deploy.sh`
- `deploy/supervisor/worker.conf`
- `compose.yaml`
- `app/Jobs/SendNewsletter.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/TenantContext.php`
- `app/Services/NewsletterMailer.php`
- `app/Models/NewsletterIssue.php`
- `app/Models/Subscriber.php`

Não existem no repositório: `config/cache.php`, `config/horizon.php`, `.env`, `Dockerfile` e migrations.
