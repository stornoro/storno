#!/bin/sh
# Runs one queue worker for supervisor. A worker that fails (Redis or the database is down, a
# fatal error in a handler) waits before it exits, so supervisor cannot start it again hundreds
# of times a minute and take the whole CPU. A clean exit (--time-limit, --memory-limit) does
# not wait.
"$@"
code=$?
if [ "$code" -ne 0 ]; then
    echo "worker exited with code $code, next start in 15 s: $*" >&2
    sleep 15
fi
exit "$code"
