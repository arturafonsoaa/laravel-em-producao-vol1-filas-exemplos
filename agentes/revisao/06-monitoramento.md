# Revisão de filas: monitoramento

Revise como este projeto descobre que uma fila parou. A fila que
quebra com erro aparece em `failed_jobs`; a que para sem erro (worker
morto, queue sem worker, Horizon parado) só aparece para quem a vigia
de fora.

## Onde olhar

- `config/horizon.php` (supervisors, `queue` de cada um, `waits`).
- As queues e conexões que o código usa: `#[Queue]`, `#[Connection]`,
  `onQueue()`, `onConnection()`, `Queue::route()`.
- O scheduler (`routes/console.php`) e os comandos de monitoramento.
- Os métodos `tags()` dos jobs.
- A configuração do Redis (`config/database.php`, `redis.conf`,
  compose) e o `CACHE_STORE`.

## O que procurar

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
