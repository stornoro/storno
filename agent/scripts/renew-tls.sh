#!/usr/bin/env bash
#
# Renew the Let's Encrypt certificate for agent.storno.ro (DNS A → 127.0.0.1)
# and publish it so every installed agent picks it up automatically.
#
# Flow:
#   1. acme.sh in manual-DNS mode asks for the TXT challenge value
#   2. we create _acme-challenge.agent.storno.ro via the Cloudflare API
#      (acme.sh's own dns_cf module fails with "Authentication error" on this
#      account, the raw API works — hence the manual mode)
#   3. acme.sh finishes the order, the TXT record is deleted
#   4. src/certs.ts (embedded boot fallback) is regenerated
#   5. tls.json {cert,key} is uploaded to get.storno.ro/agent/tls.json —
#      running agents refresh from it twice a day (src/tls.ts)
#
# Credentials: Cloudflare Global API Key + email, read from acme.sh's
# account.conf (SAVED_CF_Key / SAVED_CF_Email) or from CF_Key / CF_Email env.
# A scoped token (Zone:DNS:Edit on storno.ro) works too: set CF_Token.
#
# Usage:
#   renew-tls.sh                 renew unconditionally
#   renew-tls.sh --if-due        renew only when the current cert has < 30 days left;
#                                otherwise check that Cloudflare and ssh still work
#   renew-tls.sh --publish-only  skip src/certs.ts (for the scheduled run: launchd and
#                                cron may not read the checkout under ~/Desktop)
#   renew-tls.sh --embed-only    only regenerate src/certs.ts from the current cert
#
# Schedule: scripts/install-renew-schedule.sh installs a weekly LaunchAgent that runs
# a copy of this script from ~/.storno-agent/bin with --if-due --publish-only.
#
set -euo pipefail

DOMAIN="agent.storno.ro"
ZONE="storno.ro"
ACME="${ACME:-$HOME/.acme.sh/acme.sh}"
ACME_DIR="$HOME/.acme.sh/${DOMAIN}_ecc"
SERVER="${SERVER:-server}"                       # ssh alias of the production host
REMOTE_JSON="/storage/www/storno/deploy/download/tls.json"
AGENT_DIR="${AGENT_DIR:-$(cd "$(dirname "$0")/.." && pwd)}"
RENEW_BEFORE_DAYS=30
CERT="$ACME_DIR/fullchain.cer"
KEY="$ACME_DIR/$DOMAIN.key"

IF_DUE=0; PUBLISH_ONLY=0; EMBED_ONLY=0
for arg in "$@"; do
  case "$arg" in
    --if-due) IF_DUE=1 ;;
    --publish-only) PUBLISH_ONLY=1 ;;
    --embed-only) EMBED_ONLY=1 ;;
    *) echo "unknown option: $arg"; exit 2 ;;
  esac
done

echo "[$(date '+%Y-%m-%d %H:%M:%S')] renew-tls $*"

# Writes src/certs.ts (unless --publish-only) and tls.json from the current acme.sh cert.
generate() { # out_json
  NOT_AFTER=$(openssl x509 -in "$CERT" -noout -enddate | cut -d= -f2)
  local ts="$AGENT_DIR/src/certs.ts"
  [ "$PUBLISH_ONLY" = 1 ] && ts=""
  python3 - "$CERT" "$KEY" "$ts" "$1" "$NOT_AFTER" <<'EOF'
import sys, json, os, datetime
cert, key, ts, out_json, not_after = sys.argv[1:6]
c = open(cert).read().strip() + "\n"; k = open(key).read().strip() + "\n"
exp = datetime.datetime.strptime(not_after.strip(), "%b %d %H:%M:%S %Y %Z").strftime("%Y-%m-%d")
hdr = f"""// Let's Encrypt TLS certificate for agent.storno.ro (DNS A → 127.0.0.1)
// This allows HTTPS from any browser without mixed-content issues.
// The private key is bundled intentionally — it only serves 127.0.0.1 traffic.
// Embedded copy is the boot fallback; the agent refreshes it from
// https://get.storno.ro/agent/tls.json (see tls.ts). Regenerate with
// scripts/renew-tls.sh, which also publishes tls.json.
// Expires: {exp}

"""
if ts:
    open(ts, "w").write(hdr + "export const CERT = `" + c + "`;\n\nexport const KEY = `" + k + "`;\n")
os.makedirs(os.path.dirname(out_json), exist_ok=True)
fd = os.open(out_json, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
json.dump({"hostname": "agent.storno.ro", "cert": c, "key": k, "notAfter": exp,
           "publishedAt": datetime.datetime.now(datetime.timezone.utc).isoformat()}, os.fdopen(fd, "w"))
EOF
}

if [ "$EMBED_ONLY" = 1 ]; then
  PUBLISH_ONLY=0
  generate "$AGENT_DIR/build/tls.json"
  echo "src/certs.ts regenerated, certificate valid until: $NOT_AFTER"
  exit 0
fi

conf() { grep -E "^SAVED_$1=" "$HOME/.acme.sh/account.conf" 2>/dev/null | cut -d= -f2- | tr -d "'\"" || true; }
CF_Token="${CF_Token:-$(conf CF_Token)}"
CF_Key="${CF_Key:-$(conf CF_Key)}"
CF_Email="${CF_Email:-$(conf CF_Email)}"

cf() { # method path [json]
  if [ -n "$CF_Token" ]; then
    curl -sS -m 30 -X "$1" -H "Authorization: Bearer $CF_Token" -H "Content-Type: application/json" \
      "https://api.cloudflare.com/client/v4$2" ${3:+--data "$3"}
  else
    curl -sS -m 30 -X "$1" -H "X-Auth-Email: $CF_Email" -H "X-Auth-Key: $CF_Key" -H "Content-Type: application/json" \
      "https://api.cloudflare.com/client/v4$2" ${3:+--data "$3"}
  fi
}
jq_() { python3 -c "import json,sys; d=json.load(sys.stdin); print($1)"; }

[ -n "$CF_Token$CF_Key" ] || { echo "no Cloudflare credentials (CF_Token, or CF_Key + CF_Email)"; exit 1; }

ZONE_ID=$(cf GET "/zones?name=$ZONE" | jq_ "d['result'][0]['id']")

if [ "$IF_DUE" = 1 ] && [ -f "$CERT" ] \
  && openssl x509 -in "$CERT" -noout -checkend $((RENEW_BEFORE_DAYS * 86400)) >/dev/null; then
  # Not due. The Cloudflare call above worked; check the upload path too, so a
  # broken ssh key shows up in the log weeks before the renewal needs it.
  ssh -o BatchMode=yes -o ConnectTimeout=15 "$SERVER" "test -w $REMOTE_JSON" \
    || { echo "PREFLIGHT FAILED: cannot write $SERVER:$REMOTE_JSON over ssh"; exit 1; }
  echo "certificate still has more than $RENEW_BEFORE_DAYS days (until $(openssl x509 -in "$CERT" -noout -enddate | cut -d= -f2)), nothing to do; Cloudflare and ssh ok"
  exit 0
fi

echo "== requesting challenge"
# acme.sh exits 3 here by design ("add the TXT record and re-run with --renew"),
# so its status must not reach `set -e` / pipefail: only the TXT value counts.
ISSUE_OUT=$("$ACME" --issue -d "$DOMAIN" --ecc --force --dns --yes-I-know-dns-manual-mode-enough-go-ahead-please 2>&1 || true)
TXT=$(printf '%s\n' "$ISSUE_OUT" | sed -n "s/.*TXT value: '\([^']*\)'.*/\1/p" | head -1)
[ -n "$TXT" ] || { echo "acme.sh did not return a TXT value:"; printf '%s\n' "$ISSUE_OUT" | tail -15; exit 1; }

echo "== publishing TXT record"
REC_ID=$(cf POST "/zones/$ZONE_ID/dns_records" \
  "{\"type\":\"TXT\",\"name\":\"_acme-challenge.$DOMAIN\",\"content\":\"$TXT\",\"ttl\":120}" \
  | jq_ "d['result']['id'] if d['success'] else exit('cloudflare: '+str(d['errors']))")
cleanup() { cf DELETE "/zones/$ZONE_ID/dns_records/$REC_ID" >/dev/null || true; }
trap cleanup EXIT

for _ in $(seq 1 30); do
  dig +short TXT "_acme-challenge.$DOMAIN" @adrian.ns.cloudflare.com | grep -q "$TXT" && break
  sleep 3
done

echo "== finishing order"
"$ACME" --renew -d "$DOMAIN" --ecc --yes-I-know-dns-manual-mode-enough-go-ahead-please >/dev/null

if [ "$PUBLISH_ONLY" = 1 ]; then
  OUT_JSON="$HOME/.storno-agent/tls/tls.json"
  echo "== generating tls.json (src/certs.ts skipped: --publish-only)"
else
  OUT_JSON="$AGENT_DIR/build/tls.json"
  echo "== regenerating src/certs.ts and tls.json"
fi
generate "$OUT_JSON"
echo "new certificate valid until: $NOT_AFTER"

echo "== uploading tls.json to $SERVER:$REMOTE_JSON"
scp -q -o BatchMode=yes "$OUT_JSON" "$SERVER:$REMOTE_JSON"
ssh -o BatchMode=yes "$SERVER" "chmod 644 $REMOTE_JSON"
curl -sS -m 15 https://get.storno.ro/agent/tls.json | jq_ "'published: ' + d['notAfter']"
if [ "$PUBLISH_ONLY" = 1 ]; then rm -f "$OUT_JSON"; fi

# local cache for the agent on this machine
mkdir -p "$HOME/.storno-agent/tls"
cp "$CERT" "$HOME/.storno-agent/tls/agent.crt"
cp "$KEY" "$HOME/.storno-agent/tls/agent.key"; chmod 600 "$HOME/.storno-agent/tls/agent.key"

if [ "$PUBLISH_ONLY" = 1 ]; then
  echo "done. Before the next agent release run: scripts/renew-tls.sh --embed-only, then commit agent/src/certs.ts."
else
  echo "done. Commit agent/src/certs.ts and cut a new agent release when convenient."
fi
