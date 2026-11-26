# Revisão de filas: idempotência

Revise a idempotência dos jobs deste projeto. Parta de uma premissa:
todo job roda pelo menos uma vez, em qualquer driver. Ele roda de novo
depois de uma exceção, de um timeout, de um worker morto, de um
`queue:retry` e de um segundo dispatch. Para cada job, pergunte o que
acontece se o worker morrer logo depois de cada efeito externo.

## Onde olhar

- As classes que implementam `ShouldQueue` (em geral `app/Jobs/`,
  mas também listeners, notifications e mailables na queue).
- Os lugares que despacham esses jobs, em especial os de dentro de
  `DB::transaction()`.
- As migrations das tabelas que os jobs usam como guarda.
- `config/queue.php` (`after_commit` de cada conexão).
- Os testes dos jobs.

## O que procurar

1. Efeito externo (cobrança, e-mail, nota, chamada a API) sem
   proteção contra a segunda execução: sem chave de idempotência num
   serviço que aceita chave, ou, num serviço sem chave, sem decisão
   registrada entre repetir e perder (Seções 3.1 e 3.4).
2. Intenção de agir que não é gravada antes da ação, ou gravada sem
   índice único na chave. Exceção: num serviço sem chave em que a
   decisão registrada é repetir (um e-mail de confirmação, por
   exemplo), o registro vem depois da ação; aí confira só se a
   decisão está registrada. Conferir o estado antes de agir
   (`if ($order->status === 'charged') return;`) não basta: dois
   workers passam pela conferência juntos, e o worker que morre entre
   agir e registrar deixa o estado velho. `firstOrCreate()` sem índice
   único não protege (Seções 3.2 e 3.3).
3. Chave de idempotência que não vem do negócio (UUID gerado no
   `handle()`, `$this->job->uuid()`, timestamp), ou nova tentativa que
   não repete a chave e os parâmetros da primeira (Seção 3.4). Chave
   presente não dispensa a intenção gravada: confira se o valor e os
   parâmetros da nova tentativa saem de um registro gravado na
   primeira, não do model relido.
4. Escritas que precisam andar juntas fora da mesma transação, ou
   transação com chamada HTTP dentro (Seção 3.3).
5. Valor lido no dispatch e passado no payload quando devia ser lido
   no `handle()`, ou valor que não pode mudar guardado só no payload
   (Seção 3.5).
6. Dispatch dentro de transação numa conexão sem `after_commit`, sem
   `afterCommit()` (Seção 3.5).
7. Job com efeito externo sem um teste que o rode duas vezes, com
   falha no meio, e conte o efeito (Seção 3.6).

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
