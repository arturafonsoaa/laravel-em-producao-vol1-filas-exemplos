#!/usr/bin/env bash
# Monta skills/revisao-filas/SKILL.md a partir dos prompts de revisao/.
# Os critérios de cada tema ficam num lugar só: edite o prompt e rode
# este script de novo.
set -euo pipefail
cd "$(dirname "$0")"
saida=skills/revisao-filas/SKILL.md

{
cat <<'EOF'
---
name: revisao-filas
description: Revisa as filas de um projeto Laravel (jobs, retries, falhas, locks, batches, monitoramento e deploy dos workers) contra as regras do livro "Laravel em Produção: Filas" e entrega um relatório, sem alterar código. Use quando pedirem para revisar, auditar ou conferir jobs, queues, Horizon ou workers.
---

# Revisão de filas

Revise as filas deste projeto e entregue um relatório. Não altere
nenhum arquivo: as correções só são aplicadas depois que o usuário
aprovar.

Premissa: todo job roda pelo menos uma vez, em qualquer driver. Ele
roda de novo depois de uma exceção, de um timeout, de um worker morto,
de um `queue:retry` e de um segundo dispatch.

## Fluxo

1. **Inventário.** Liste, antes de revisar:
   - os jobs (classes que implementam `ShouldQueue`, inclusive
     listeners, notifications e mailables na queue);
   - onde cada um é despachado, e se o dispatch fica dentro de
     transação;
   - os batches e as chains, com os callbacks;
   - as conexões e queues usadas (`config/queue.php`, `#[Connection]`,
     `#[Queue]`, `onQueue()`, `Queue::route()`);
   - a configuração dos workers: `config/horizon.php`, Supervisor,
     systemd, Docker Compose, Dockerfile, Kubernetes;
   - o scheduler, os service providers e o script de deploy.
2. **Escada de prazos.** Para cada conexão, monte a escada: timeout da
   chamada HTTP < `#[Timeout]` < `--timeout` do worker <
   `retry_after`, e o prazo de parada acima do `--timeout`. Ela é
   usada nos temas 2 e 7.
3. **Revisão por tema.** Passe pelos sete temas abaixo, na ordem.
   Pule o tema que não se aplica (um projeto sem batches pula o 5) e
   diga que pulou.
4. **Relatório.** Junte os problemas de todos os temas numa lista só,
   no formato do fim deste arquivo. Um problema que aparece em dois
   temas entra uma vez.

Aponte só o que viola um critério, com o trecho que prova. Não invente
problema para preencher a lista. Quando um critério depende de algo
que o código não mostra (o serviço aceita chave de idempotência? o job
pode rodar duas vezes?), não conclua sozinho: ponha em "Dúvidas".
EOF
n=0
for f in revisao/0*.md; do
  n=$((n + 1))
  titulo=$(head -1 "$f" | sed 's/^# Revisão de filas: //')
  printf '\n## Tema %d: %s\n\n' "$n" "${titulo^}"
  # só a lista "O que procurar" do prompt
  awk '/^## O que procurar/{on=1; next} /^## /{on=0} on' "$f" \
    | sed '/./,$!d'
done
cat <<'EOF'

## Formato do relatório

1. **Inventário:** os jobs, as conexões e queues, a escada de prazos
   de cada conexão e os temas pulados.
2. **Problemas**, do mais grave ao menos grave. Para cada um:
   - **Onde:** `arquivo:linha`
   - **Critério violado:** o tema, o número e o texto curto
   - **Seção do livro:** a seção entre parênteses no critério
   - **Gravidade:** alta (efeito duplicado ou perdido, job ou fila
     parada sem aviso), média (falha que demora a aparecer ou retry
     errado) ou baixa (fragilidade, convenção)
   - **O que acontece:** uma frase com o cenário concreto
   - **Correção sugerida:** o que mudar, sem aplicar
3. **Dúvidas:** o que precisa de uma decisão do usuário.
4. **Conferido sem problema:** os arquivos revisados que passaram.
EOF
} | cat -s > "$saida"
echo "gerado: $saida ($(wc -l < "$saida") linhas)"
