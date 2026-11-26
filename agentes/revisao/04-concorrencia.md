# Revisão de filas: concorrência e locks

Revise o que acontece quando dois jobs do mesmo registro rodam ao
mesmo tempo, em dois workers: um `queue:retry` e um dispatch novo, um
retry e um job que ainda roda, dois dispatches do mesmo evento.

## Onde olhar

- O `middleware()` de cada job (`WithoutOverlapping`) e os jobs que
  implementam `ShouldBeUnique` ou `ShouldBeUniqueUntilProcessing`.
- As guardas de estado no começo do `handle()`.
- Os usos de `Cache::lock()`.
- `config/cache.php` e o `CACHE_STORE` do ambiente.
- Os bindings dos service providers (`singleton`, `scoped`) e as
  propriedades estáticas.

## O que procurar

1. Job com efeito externo num serviço que não aceita chave de
   idempotência, sem `WithoutOverlapping` com a chave do registro.
   `WithoutOverlapping` sem chave trava a classe inteira. Se não der
   para saber se o serviço aceita chave, ponha em "Dúvidas"
   (Seção 6.2).
2. Guarda de estado que lê o model sem `refresh()` dentro do lock: o
   worker carrega o model antes de rodar os middlewares, e a guarda
   lê o estado de antes do lock (Seção 6.2).
3. `WithoutOverlapping` sem `expireAfter()`, ou com prazo menor que o
   `#[Timeout]`: um worker morto deixa o lock preso sem prazo
   (Seção 6.3).
4. `#[Tries]` em job com `WithoutOverlapping`: cada volta pelo lock
   gasta uma tentativa. O certo é `#[RetryFor]` com
   `#[MaxExceptions]` (Seção 6.2).
5. `Cache::lock()` sem prazo, ou com `get()` sem closure e sem
   `release()` garantido num `finally` (Seção 6.4).
6. `ShouldBeUnique` sem `#[UniqueFor]`, ou usado para impedir duas
   execuções em paralelo: ele descarta o dispatch repetido, não
   protege a execução (Seção 6.5).
7. Locks num cache que não é compartilhado entre os servidores:
   `array`, `null`, ou `file` com mais de um servidor (Seção 6.6).
8. Estado de um job só em `singleton` ou propriedade estática: o
   worker é um processo longo, e o estado passa ao job seguinte. O
   certo é `scoped` (Seção 9.1).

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
