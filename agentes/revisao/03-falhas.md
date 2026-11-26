# Revisão de filas: falhas e alertas

Revise o que acontece quando um job falha de vez: quem fica sabendo,
o que o `failed()` faz e se um `queue:retry` vai funcionar. Uma falha
gravada em `failed_jobs` sem alerta é uma falha que ninguém vê.

## Onde olhar

- Os service providers (`Queue::failing()`, listeners de `JobFailed`).
- O método `failed()` de cada job e o atributo
  `#[DeleteWhenMissingModels]`.
- O scheduler (`routes/console.php`).
- Se houver um diff, um PR ou um histórico da mudança, os parâmetros
  novos dos construtores dos jobs.

## O que procurar

1. Nenhum listener de `Queue::failing()` (ou de `JobFailed`) que mande
   alerta. Se existir, confira: o envio é síncrono (a notification
   não implementa `ShouldQueue`), fica dentro de `rescue()`, é
   agrupado por classe do job para não inundar o canal, e tem teste
   (Seção 5.2).
2. `failed()` que chama API, despacha job ou manda alerta. Ele só deve
   mexer em estado local; o alerta é do listener (Seção 5.1).
3. `#[DeleteWhenMissingModels]` em job que faz sentido mesmo sem o
   model, ou cujo descarte precisava ser visto: o descarte é
   silencioso, sem `failed()`, evento, registro nem alerta
   (Seção 5.1).
4. `queue:prune-failed` fora do scheduler, ou com retenção menor que o
   tempo que o time leva para tratar uma falha (Seção 5.3).
5. Parâmetro novo no construtor de um job existente lido direto da
   propriedade no `handle()`, sem valor de reserva
   (`$this->series ?? '1'`). Os payloads que já estão na fila e em
   `failed_jobs` não têm o parâmetro, e o `queue:retry` deles quebra
   (Seção 5.5).
6. Classe de job renomeada, movida ou apagada num deploy só, com
   payloads dela ainda na fila ou em `failed_jobs` (Seção 9.4).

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
