# Revisão de filas: deploy dos workers

Revise o que acontece com os jobs quando este projeto faz deploy: se
os workers recebem o código novo, se o job que está rodando termina e
se o que estava na fila continua funcionando.

## Onde olhar

- O script de deploy (shell, CI, Envoy, Deployer, Forge) e o que ele
  roda depois de trocar o código.
- A configuração dos workers: Supervisor, systemd, Docker Compose,
  Dockerfile e entrypoint, Kubernetes, `config/horizon.php`.
- Os jobs longos e os que percorrem muitos registros.
- Os bindings dos service providers.
- `config/cache.php` e o `CACHE_STORE`.

## O que procurar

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

## Regras da revisão

- Não altere nenhum arquivo. Leia, procure e relate. Se a correção
  parecer óbvia, descreva-a; ela só é aplicada depois que eu aprovar.
- Aponte só o que viola um dos itens acima, com o trecho que prova.
  Não invente problema para preencher a lista: se um job está certo,
  diga que está.
- Quando um item depender de algo que o código não mostra (o serviço
  aceita chave de idempotência? o job pode rodar duas vezes?), não
  conclua sozinho: ponha em "Dúvidas".

## Formato da resposta

1. **Problemas**, do mais grave ao menos grave. Para cada um:
   - **Onde:** `arquivo:linha`
   - **Item violado:** o número e o texto curto do item acima
   - **Seção do livro:** a seção entre parênteses no item
   - **Gravidade:** alta (efeito duplicado ou perdido, job ou fila
     parada sem aviso), média (falha que demora a aparecer ou retry
     errado) ou baixa (fragilidade, convenção)
   - **O que acontece:** uma frase com o cenário concreto
   - **Correção sugerida:** o que mudar, sem aplicar
2. **Dúvidas:** o que precisa de uma decisão minha.
3. **Conferido sem problema:** os arquivos revisados que passaram.
