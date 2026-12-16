#!/usr/bin/env bash
# AI product pass on the SaaS host, with the Claude Code CLI logged in there (`claude -p`).
# The backend container has no API key and cannot run the CLI, so the host does the model call:
#
#   1. app:products:ai-export prints one batch of a company's products as JSON;
#   2. claude -p reads it with the prompt and answer schema taken out of the container
#      (backend/resources/ai/), and answers with JSON;
#   3. app:products:ai-apply checks that answer and applies it.
#
# Companies come from --company, or from app:products:ai-companies (products changed since the
# last AI run). They run in id order; --from=<id> starts at that company. The last batch of a
# company records its run time, so a finished company is not listed again until it changes.
#
# Usage: deploy/product-ai-group.sh [--dry-run] [--company=<uuid>]... [--from=<uuid>]
#                                   [--container=deploy-backend-1] [--model=haiku]
set -euo pipefail

container="deploy-backend-1"
model="${CLAUDE_MODEL:-haiku}"
dry_run=0
from=""
companies=()
batch_size=150
script="$0"
args=("$@")

usage() {
  sed -n '2,17p' "$script" | sed 's/^# \{0,1\}//'
}

die() {
  echo "product-ai-group: $*" >&2
  exit 1
}

for arg in "$@"; do
  case "$arg" in
    --dry-run) dry_run=1 ;;
    --company=*) companies+=("${arg#*=}") ;;
    --from=*) from="${arg#*=}" ;;
    --container=*) container="${arg#*=}" ;;
    --model=*) model="${arg#*=}" ;;
    -h | --help) usage; exit 0 ;;
    *) die "unknown option $arg (see --help)" ;;
  esac
done

for tool in docker claude jq; do
  command -v "$tool" > /dev/null 2>&1 || die "$tool is not installed or not on PATH."
done
[ "$(docker inspect -f '{{.State.Running}}' "$container" 2> /dev/null || true)" = "true" ] \
  || die "container $container is not running (docker ps lists the running ones; pick another with --container=)."

console() {
  docker exec -i "$container" php bin/console --env=prod --no-ansi "$@"
}

tmp="$(mktemp -d "${TMPDIR:-/tmp}/product-ai.XXXXXX")"
current=""
cleanup() { rm -rf "$tmp"; }
trap cleanup EXIT
on_interrupt() {
  echo >&2
  if [ -n "$current" ]; then
    echo "product-ai-group: stopped at company $current. Companies before it are done; to continue run:" >&2
    local rest=""
    [ "${#args[@]}" -gt 0 ] && rest="$(printf '%q ' "${args[@]}" | sed -E 's/--from=[^ ]+ ?//g')"
    echo "  $script --from=$current $rest" >&2
  fi
  exit 130
}
trap on_interrupt INT TERM

# The checkout this script sits in is newer than the image after a git pull, so its files win.
ai_dir="$(cd "$(dirname "$0")/.." && pwd)/backend/resources/ai"
if [ -f "$ai_dir/product-grouping-prompt.md" ] && [ -f "$ai_dir/product-grouping-answer.schema.json" ]; then
  prompt="$(cat "$ai_dir/product-grouping-prompt.md")"
  schema="$(jq -c . "$ai_dir/product-grouping-answer.schema.json")" || die "cannot read the answer schema from $ai_dir."
else
  prompt="$(docker exec "$container" cat resources/ai/product-grouping-prompt.md)" || die "cannot read the prompt from $container."
  schema="$(docker exec "$container" cat resources/ai/product-grouping-answer.schema.json | jq -c .)" || die "cannot read the answer schema from $container."
fi

if [ "${#companies[@]}" -eq 0 ]; then
  while IFS= read -r id; do
    [ -n "$id" ] && companies+=("$id")
  done < <(console app:products:ai-companies)
fi
# Stable order, then skip the companies before --from.
sorted=()
if [ "${#companies[@]}" -gt 0 ]; then
  while IFS= read -r id; do
    sorted+=("$id")
  done < <(printf '%s\n' "${companies[@]}" | LC_ALL=C sort -u | awk -v from="$from" 'NF && $0 >= from')
fi
companies=(${sorted[@]+"${sorted[@]}"})

total="${#companies[@]}"
tty=0
[ -t 2 ] && tty=1
echo "[product-ai-group] $([ "$dry_run" -eq 1 ] && echo 'Dry run, nothing is written. ')$total companies, container $container, model $model, $batch_size products per request${from:+, from $from}" >&2

merged=0 suggested=0 rejected=0 categorised=0 failed=0 done_count=0
start_s="$(date +%s)"

progress() {
  local label="$1"
  local elapsed eta width filled bar
  elapsed=$(($(date +%s) - start_s))
  eta="?"
  if [ "$done_count" -gt 0 ]; then
    eta="$((elapsed * (total - done_count) / done_count))s"
  fi
  local counters="merged=$merged suggested=$suggested rejected=$rejected categorised=$categorised failed=$failed"
  if [ "$tty" -eq 1 ]; then
    width=30
    filled=$((total > 0 ? done_count * width / total : width))
    bar="$(printf '%*s' "$filled" '' | tr ' ' '#')$(printf '%*s' $((width - filled)) '' | tr ' ' '.')"
    printf '\r\033[K %d/%d [%s] eta %s %s %s' "$done_count" "$total" "$bar" "$eta" "$counters" "$label" >&2
  else
    echo "[product-ai-group] $done_count/$total eta $eta $counters $label" >&2
  fi
}

# Adds the numbers of one ai-apply summary line to the counters.
count_summary() {
  local line="$1" n
  n="$(grep -oE '[0-9]+ groups merged' <<< "$line" | grep -oE '^[0-9]+' || echo 0)"; merged=$((merged + n))
  n="$(grep -oE '[0-9]+ stored as suggestions' <<< "$line" | grep -oE '^[0-9]+' || echo 0)"; suggested=$((suggested + n))
  n="$(grep -oE '[0-9]+ rejected' <<< "$line" | grep -oE '^[0-9]+' || echo 0)"; rejected=$((rejected + n))
  n="$(grep -oE '[0-9]+ products given a category' <<< "$line" | grep -oE '^[0-9]+' || echo 0)"; categorised=$((categorised + n))
}

run_company() {
  local id="$1" started batch=1 batches=1 count
  local apply_args=(app:products:ai-apply "--company=$id")
  if [ "$dry_run" -eq 1 ]; then
    apply_args+=(--dry-run)
  fi
  started="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

  while :; do
    progress "$id batch $batch/$batches"
    console app:products:ai-export "--company=$id" --since=last "--limit=$batch_size" "--batch=$batch" > "$tmp/export.json" 2> "$tmp/export.err" \
      || { echo "  $id: export failed: $(tail -n 3 "$tmp/export.err")" >&2; return 1; }
    batches="$(jq -r '.batches' "$tmp/export.json" 2> /dev/null || true)"
    count="$(jq -r '.products | length' "$tmp/export.json" 2> /dev/null || true)"
    case "$batches$count" in
      '' | *[!0-9]*) echo "  $id: the export is not the expected JSON" >&2; return 1 ;;
    esac

    local mark=()
    if [ "$dry_run" -eq 0 ] && [ "$batch" -ge "$batches" ]; then
      mark=("--mark-run=$started")
    fi

    if [ "$count" -eq 0 ]; then
      # Nothing to send: record the run so the company is not listed again until it changes.
      echo '{"groups":[],"categories":[]}' > "$tmp/answer.json"
    else
      # No tools, MCP servers, skills or user settings: the same lean call as landing/scripts/noutati-watcher.ts.
      (cd "$tmp" && CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1 claude -p --output-format json --model "$model" \
        --tools "" --no-session-persistence --strict-mcp-config --disable-slash-commands --setting-sources "" \
        --system-prompt "$prompt" --json-schema "$schema" < "$tmp/export.json" > "$tmp/claude.json" 2> "$tmp/claude.err") \
        || { echo "  $id batch $batch: claude failed: $(tail -n 3 "$tmp/claude.err") $(jq -r '.result? // empty' "$tmp/claude.json" 2> /dev/null | head -c 300)" >&2; return 1; }
      jq -er 'if .is_error then error(.result // "claude reported an error")
              elif .structured_output then (.structured_output | tojson)
              else .result end' "$tmp/claude.json" > "$tmp/answer.json" 2> "$tmp/jq.err" \
        || { echo "  $id batch $batch: no answer in the claude output: $(head -c 300 "$tmp/jq.err")" >&2; return 1; }
    fi

    console "${apply_args[@]}" ${mark[@]+"${mark[@]}"} < "$tmp/answer.json" > "$tmp/apply.out" 2> "$tmp/apply.err" \
      || { echo "  $id batch $batch: apply failed: $(tail -n 3 "$tmp/apply.err") $(tail -n 1 "$tmp/apply.out")" >&2; return 1; }
    count_summary "$(tail -n 1 "$tmp/apply.out")"
    if [ "$tty" -eq 0 ] || [ "$dry_run" -eq 1 ]; then
      sed 's/^/  /' "$tmp/apply.out" >&2
    fi

    batch=$((batch + 1))
    [ "$batch" -gt "$batches" ] && break
  done
}

for id in ${companies[@]+"${companies[@]}"}; do
  current="$id"
  if ! run_company "$id"; then
    failed=$((failed + 1))
  fi
  done_count=$((done_count + 1))
  progress "$id"
  if [ "$tty" -eq 1 ]; then
    echo >&2
  fi
done
current=""

echo "[product-ai-group] done: $done_count companies, $failed failed, merged=$merged suggested=$suggested rejected=$rejected categorised=$categorised" >&2
[ "$failed" -eq 0 ]
