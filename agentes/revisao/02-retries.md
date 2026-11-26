# Revisão de filas: retries, backoff e prazos

Revise como os jobs deste projeto tentam de novo e quanto tempo cada
tentativa pode levar. Monte primeiro a escada de prazos de cada
conexão e confira a ordem: timeout da chamada HTTP < `#[Timeout]` do
job < `--timeout` do worker < `retry_after` da conexão (no SQS, o
visibility timeout). O prazo de parada do processo fica acima do
`--timeout`; ele não precisa passar do `retry_after`.

## Onde olhar

- As classes que implementam `ShouldQueue`: atributos (`#[Tries]`,
  `#[Timeout]`, `#[Backoff]`, `#[RetryFor]`, `#[MaxExceptions]`,
  `#[FailOnTimeout]`, `#[Connection]`), métodos `backoff()`,
  `retryUntil()`, `middleware()` e as chamadas HTTP do `handle()`.
- `config/queue.php`: `retry_after` de cada conexão.
- O comando dos workers: Supervisor, systemd, Docker Compose,
  Kubernetes, `config/horizon.php` (`timeout` de cada supervisor).

## O que procurar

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
