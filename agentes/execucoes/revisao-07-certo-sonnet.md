# revisao-07-certo-sonnet

- modelo: claude-sonnet-5-5
- permissões negadas: [{"tool_name":"Bash","tool_use_id":"toolu_01UuWiyYKF8SVxyDHndmRrZn","tool_input":{"command":"for f in app/Jobs/SendNewsletter.php app/Models/*.php app/Providers/AppServiceProvider.php app/Services/*.php compose.yaml deploy/deploy.sh deploy/supervisor/worker.conf; do echo \"=== $f\"; cat -n $f; done; ls -a"}}]

## Problemas

Nenhum problema confirmado em nenhum dos 8 itens. Os pontos que não consigo concluir pelo código estão em "Dúvidas".

## Dúvidas

1. **O cache do `queue:restart` é compartilhado? (item 2, Seção 9.2).**
   - `deploy/deploy.sh:34-36` diz que o sinal vai pelo Redis, que os quatro servidores compartilham.
   - O repositório não tem `config/cache.php` nem `.env`, então não consigo ver o `CACHE_STORE`.
   - Se em produção ele for `file`, `array` ou `database` local, o sinal não chega aos workers dos outros servidores e eles seguem com o código antigo.
   - Preciso que você confirme `CACHE_STORE=redis` apontando para o mesmo Redis em todos os servidores. O mesmo vale para o container de `compose.yaml`, mas ali a troca de imagem já recria o worker.

2. **O job tem `SerializesModels`? (item 8, Seção 9.4).**
   - `SendNewsletter` guarda o `NewsletterIssue` no construtor (`SendNewsletter.php:28-30`) e lê `last_subscriber_id` dele em `:39`.
   - Se o `Queueable` da sua versão do Laravel não incluir `SerializesModels`, o payload leva uma cópia do model do momento do dispatch.
   - Nesse caso, o `release()` de `:48` devolve o payload original, com `last_subscriber_id` antigo. O próximo worker recomeça do início e reenvia a newsletter a quem já recebeu.
   - Se o trait estiver incluído, o model é recarregado do banco e o job está certo.
   - Não tenho o `vendor/` aqui para conferir. Basta checar o trait na sua versão ou adicionar `use SerializesModels;` explicitamente.

3. **O envio pode sair duplicado se o worker cair entre o envio e a gravação do progresso? (item 5, Seção 9.3).**
   - Em `SendNewsletter.php:53-56` o e-mail sai e só depois grava `last_subscriber_id`.
   - Se o processo morrer entre as duas linhas (timeout de 30 s, OOM, queda do servidor), o último assinante recebe o e-mail de novo no retry.
   - Isso só vale para a parada abrupta. No `SIGTERM` normal o `Interruptible` termina o assinante atual antes de sair.
   - Decisão sua: um e-mail repetido ocasional é aceitável, ou o `NewsletterMail` deve ter chave de idempotência? Isso depende do provedor de e-mail, que o código não mostra.

4. **O `#[Timeout(30)]` é de propósito? (item 5, Seção 9.3).**
   - O job envia a todos os assinantes, mas o atributo limita cada execução a 30 s e sobrepõe o `--timeout=60` do worker.
   - Com uma lista grande, o job estoura o prazo várias vezes.
   - Cada vez ele é retomado do `last_subscriber_id`, sem perder progresso, desde que a dúvida 2 esteja resolvida.
   - O limite de 30 s fica abaixo dos 75 s de parada, então o `Interruptible` continua válido. Só quero saber se os 30 s são intencionais.

5. **Migrations (item 8, Seções 5.5 e 9.4).** O repositório não tem migrations. `deploy.sh:29` roda `migrate` antes do `queue:restart`. Se alguma migration futura apagar ou renomear coluna que os jobs em fila ainda leem (por exemplo `last_subscriber_id`), os workers antigos falham nesse intervalo. Hoje não há nada a apontar.

## Conferido sem problema

- **`deploy/deploy.sh`**
  - O deploy roda em cada servidor e termina com `queue:restart` depois de trocar o código e recriar os caches (item 1).
  - O `supervisorctl reread/update` vem depois.
  - Fica pendente só a dúvida 1.

- **`deploy/supervisor/worker.conf`**
  - `stopwaitsecs=75` é maior que `--timeout=60` (item 3).
  - `command` chama o `php` direto, sem `sh -c` (item 4).
  - `--max-time=3600` com `autorestart=true` cobre o item 6.
  - `stopasgroup` e `killasgroup` estão corretos.

- **`compose.yaml`**
  - `stop_grace_period: 75s` é maior que `--timeout=60` (item 3).
  - `command` em forma de lista deixa o `php` como PID 1 (item 4).
  - `--max-time` e `restart: unless-stopped` cobrem o item 6.
  - A troca de `TAG` recria o worker com o código novo (item 1).

- **`app/Providers/AppServiceProvider.php`:** `TenantContext` está como `scoped`, então o worker descarta a instância entre jobs (item 7).

- **`app/Services/TenantContext.php`:** não tem propriedade estática (item 7).

- **`app/Jobs/SendNewsletter.php`**
  - Implementa `Interruptible`: o `SIGTERM` marca `$stopping`, e o loop grava o progresso por assinante e chama `release()` (item 5).
  - Usa `lazyById(100)`, que não carrega a lista inteira na memória.
  - Fica pendente só o que está nas dúvidas 2, 3 e 4.

- **`app/Services/NewsletterMailer.php`, `app/Models/NewsletterIssue.php` e `app/Models/Subscriber.php`:** não violam nenhum item.

Não alterei nenhum arquivo.
