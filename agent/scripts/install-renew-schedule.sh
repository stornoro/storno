#!/usr/bin/env bash
#
# Install (or refresh) the weekly renewal of the agent.storno.ro certificate on
# the maintainer's Mac.
#
# A copy of renew-tls.sh goes to ~/.storno-agent/bin and a LaunchAgent runs it
# every Monday at 04:15 with --if-due --publish-only. The copy matters: launchd
# and cron are not allowed to read a checkout under ~/Desktop, so a job that
# points at the repo dies with "Operation not permitted" before it starts.
#
# Re-run this script after every change to renew-tls.sh.
#
# Usage:
#   install-renew-schedule.sh             install and run once (a dry check when not due)
#   install-renew-schedule.sh --uninstall remove the LaunchAgent and the copy
#
set -euo pipefail

LABEL="ro.carcabot.storno-renew-tls"
SRC="$(cd "$(dirname "$0")" && pwd)/renew-tls.sh"
BIN_DIR="$HOME/.storno-agent/bin"
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
LOG="$HOME/.storno-agent/renew-tls.log"
DOMAIN_TARGET="gui/$(id -u)"

launchctl bootout "$DOMAIN_TARGET/$LABEL" 2>/dev/null || true

if [ "${1:-}" = "--uninstall" ]; then
  rm -f "$PLIST" "$BIN_DIR/renew-tls.sh"
  echo "removed $LABEL"
  exit 0
fi

mkdir -p "$BIN_DIR"
install -m 755 "$SRC" "$BIN_DIR/renew-tls.sh"

cat > "$PLIST" <<EOF
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>$LABEL</string>
  <key>ProgramArguments</key>
  <array>
    <string>/bin/bash</string>
    <string>$BIN_DIR/renew-tls.sh</string>
    <string>--if-due</string>
    <string>--publish-only</string>
  </array>
  <key>StartCalendarInterval</key>
  <dict><key>Weekday</key><integer>1</integer><key>Hour</key><integer>4</integer><key>Minute</key><integer>15</integer></dict>
  <key>StandardOutPath</key><string>$LOG</string>
  <key>StandardErrorPath</key><string>$LOG</string>
  <key>EnvironmentVariables</key>
  <dict>
    <key>HOME</key><string>$HOME</string>
    <key>PATH</key><string>/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin</string>
  </dict>
</dict>
</plist>
EOF

launchctl bootstrap "$DOMAIN_TARGET" "$PLIST"
echo "installed $LABEL (Mondays 04:15), log: $LOG"

echo "running it once through launchd..."
launchctl kickstart "$DOMAIN_TARGET/$LABEL"
for _ in $(seq 1 30); do
  sleep 2
  launchctl print "$DOMAIN_TARGET/$LABEL" 2>/dev/null | grep -q "state = running" || break
done
tail -n 3 "$LOG"
