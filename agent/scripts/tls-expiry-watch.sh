#!/usr/bin/env bash
#
# Runs daily on the production host. Reads the certificate that every installed
# agent downloads (get.storno.ro/agent/tls.json) and sends a Telegram message
# when it has fewer than WARN_DAYS days left, or when the file cannot be read.
#
# The renewal itself runs on the maintainer's Mac (renew-tls.sh). This watch is
# on another machine on purpose: it is the one that speaks up when that job is
# silently broken. An expired certificate makes the browser refuse the agent
# for every user ("Agentul de semnare nu ruleaza").
#
# Install: copy to /usr/local/bin/storno-agent-tls-watch.sh, then in root's crontab:
#   30 8 * * * /usr/local/bin/storno-agent-tls-watch.sh >/dev/null 2>&1
#
set -uo pipefail

TLS_JSON="${TLS_JSON:-/storage/www/storno/deploy/download/tls.json}"
WARN_DAYS="${WARN_DAYS:-20}"
NOTIFY="${NOTIFY:-/usr/local/bin/notify-telegram.sh}"

days=$(python3 - "$TLS_JSON" <<'EOF'
import sys, json, subprocess, datetime
try:
    cert = json.load(open(sys.argv[1]))["cert"]
    end = subprocess.run(["openssl", "x509", "-noout", "-enddate"], input=cert, capture_output=True, text=True, check=True).stdout
    exp = datetime.datetime.strptime(end.strip().split("=", 1)[1], "%b %d %H:%M:%S %Y %Z")
    print((exp - datetime.datetime.utcnow()).days)
except Exception:
    print("unreadable")
EOF
)

if [ "$days" = "unreadable" ]; then
  msg="Storno Agent TLS: cannot read $TLS_JSON. Run agent/scripts/renew-tls.sh on the Mac."
elif [ "$days" -lt 0 ]; then
  msg="Storno Agent TLS: the agent.storno.ro certificate EXPIRED $(( -days )) days ago. The agent is unreachable from the browser for every user. Run agent/scripts/renew-tls.sh on the Mac now."
elif [ "$days" -lt "$WARN_DAYS" ]; then
  msg="Storno Agent TLS: the agent.storno.ro certificate expires in $days days and the weekly renewal has not replaced it. Check ~/.storno-agent/renew-tls.log on the Mac, then run agent/scripts/renew-tls.sh."
else
  echo "ok: $days days left"
  exit 0
fi

echo "$msg"
"$NOTIFY" "$msg"
