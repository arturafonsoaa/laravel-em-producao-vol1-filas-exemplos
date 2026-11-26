# Revisão de filas: batches e chains

Revise os batches e as chains deste projeto. Para cada um, pergunte o
que acontece quando um job do meio falha, quando o batch é cancelado e
quando um `queue:retry-batch` é feito dias depois.

## Onde olhar

- As chamadas a `Bus::batch()`, `Bus::chain()` e `->chain()`, e os
  callbacks `then`, `catch`, `finally` e `progress`.
- Os jobs que entram nelas.
- O scheduler (`routes/console.php`).

## O que procurar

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
