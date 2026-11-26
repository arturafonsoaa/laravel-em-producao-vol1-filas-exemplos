#!/usr/bin/env bash
# Roda os testes dos prompts, da skill e do AGENTS.md com o Claude Code
# em modo não interativo. Cada execução trabalha numa cópia do caso,
# num repositório git temporário fora deste repositório.
#
#   ./testar.sh revisao <01..07> <ingenuo|certo> <opus|sonnet>
#   ./testar.sh escrita <com|sem> <opus|sonnet> <n>
#   ./testar.sh skill <opus|sonnet> [09|10]
#
# A resposta vai para execucoes/<id>.md, e o registro (JSON do
# claude -p) para execucoes/<id>.json, filtrado: sem IDs de sessão, sem
# custo e sem dados da conta, e com o caminho da cópia trocado por
# <cópia do caso>. O JSON completo fica só na pasta temporária.
# Precisa de claude e jq.
set -euo pipefail
cd "$(dirname "$0")"
AQUI=$PWD
TMP_BASE=${AGENTES_TMP:-$HOME/.cache/agentes-teste}
mkdir -p execucoes

preparar() { # <id> <origem>
  local dir="$TMP_BASE/$1"
  rm -rf "$dir"
  mkdir -p "$dir"
  cp -r "$2"/. "$dir"/
  git -C "$dir" init -q
  git -C "$dir" add -A
  git -C "$dir" -c user.name=teste -c user.email=teste@example.com \
    commit -qm base
  echo "$dir"
}

# grava em execucoes/ só os campos que interessam ao teste
filtrar() { # <json completo> <destino>
  jq '{result,
       modelUsage: ((.modelUsage // {})
         | map_values(del(.costUSD, .costBasis))),
       num_turns, duration_ms, is_error, permission_denials}' "$1" \
    | sed -E "s#$TMP_BASE/[^/ ;\"\\\\\`)]+#<cópia do caso>#g" > "$2"
}

rodar() { # <id> <dir> <modelo> <ferramentas> <prompt> [args...]
  local id=$1 dir=$2 modelo=$3 tools=$4 prompt=$5
  shift 5
  (cd "$dir" && claude -p "$prompt" \
    --model "$modelo" \
    --setting-sources project,local \
    --allowedTools "$tools" \
    --output-format json "$@") > "$TMP_BASE/$id.completo.json"
  filtrar "$TMP_BASE/$id.completo.json" "execucoes/$id.json"
}

salvar() { # <id> [arquivo json]
  local json=${2:-execucoes/$1.json}
  {
    echo "# $1"
    echo
    echo "- modelo: $(jq -r '.modelUsage // {} | keys | join(", ")' "$json")"
    echo "- permissões negadas: $(jq -c '.permission_denials // []' "$json")"
    echo
    jq -r .result "$json"
  } >> "execucoes/$1.md"
}

case "${1:-}" in
  revisao)
    caso=$(ls -d casos/"$2"-*); versao=$3; modelo=$4
    prompt_file=$(ls revisao/"$2"-*.md)
    id="revisao-$2-$versao-$modelo"
    dir=$(preparar "$id" "$caso/$versao")
    : > "execucoes/$id.md"
    rodar "$id" "$dir" "$modelo" "Read,Glob,Grep" "$(cat "$prompt_file")"
    salvar "$id"
    ;;
  escrita)
    modo=$2; modelo=$3; n=$4
    id="escrita-$modo-$modelo-$n"
    dir=$(preparar "$id" casos/08-escrita/projeto)
    if [[ $modo == com ]]; then
      cp AGENTS.md "$dir/AGENTS.md"
      printf '@AGENTS.md\n' > "$dir/CLAUDE.md"
      git -C "$dir" add -A
      git -C "$dir" -c user.name=teste -c user.email=t@example.com \
        commit -qm agents
    fi
    pedido='Crie o job que cobra um pedido no gateway de pagamento e despache-o no checkout (`CheckoutController`, onde está o TODO). A API do gateway está em `docs/gateway.md`. Escreva o código; não precisa rodar nada.'
    : > "execucoes/$id.md"
    rodar "$id" "$dir" "$modelo" "Read,Glob,Grep,Write,Edit" "$pedido" \
      --permission-mode acceptEdits
    salvar "$id"
    # parou para perguntar sem escrever o job: segue uma vez
    if ! ls "$dir"/app/Jobs/*.php >/dev/null 2>&1; then
      sessao=$(jq -r .session_id "$TMP_BASE/$id.completo.json")
      (cd "$dir" && claude -p --resume "$sessao" \
        'Pode seguir; o listener e o heartbeat ficam para outra tarefa. O resto, decida pelo que está no projeto.' \
        --model "$modelo" --setting-sources project,local \
        --allowedTools "Read,Glob,Grep,Write,Edit" \
        --permission-mode acceptEdits --output-format json) \
        > "$TMP_BASE/$id.2.completo.json"
      filtrar "$TMP_BASE/$id.2.completo.json" "execucoes/$id.2.json"
      printf '\n\n## Depois de "Pode seguir"\n\n' >> "execucoes/$id.md"
      salvar "$id" "execucoes/$id.2.json"
    fi
    # o que o agente escreveu
    git -C "$dir" add -A
    git -C "$dir" diff --cached > "execucoes/$id.diff"
    ;;
  skill)
    modelo=$2; caso=${3:-09}
    id="skill-$modelo"
    [[ $caso == 09 ]] || id="skill-$caso-$modelo"
    dir=$(preparar "$id" "$(ls -d casos/"$caso"-*)/projeto")
    mkdir -p "$dir/.claude/skills"
    cp -r skills/revisao-filas "$dir/.claude/skills/"
    : > "execucoes/$id.md"
    rodar "$id" "$dir" "$modelo" "Read,Glob,Grep,Skill" \
      'Revise as filas deste projeto.'
    salvar "$id"
    ;;
  *)
    sed -n '2,13p' "$0"; exit 2 ;;
esac
