/**
 * Notices that the computer was asleep and tells the parts of the agent that
 * have work waiting: remote signing asks the server again at once, the SPV
 * monitor runs what came due, the certificate list is read again.
 *
 * There is no portable "woke up" event in Node. A timer that should fire
 * every few seconds and fires a minute late means the process was not
 * running in between, which on a desktop is sleep (or a suspended laptop
 * lid). The wall clock is compared, not the timer clock: on macOS the clock
 * behind timers stands still during sleep, so the timers themselves give no
 * sign of it and whatever was due waits out the rest of its interval.
 */

const CHECK_MS = 10_000;
/** A gap this long between two checks counts as sleep. Well above a busy event loop. */
const GAP_MS = 60_000;

type Listener = (sleptMs: number) => void;

const listeners: Listener[] = [];
let timer: NodeJS.Timeout | null = null;

/** How long the process stood still between two checks, or 0 when it did not. */
export function sleptFor(previousAt: number, now: number, gapMs: number = GAP_MS): number {
  const gap = now - previousAt;
  return previousAt > 0 && gap > gapMs ? gap : 0;
}

export function onWake(listener: Listener): void {
  listeners.push(listener);
}

export function startWakeWatch(): void {
  if (timer) return;
  let previousAt = Date.now();
  timer = setInterval(() => {
    const now = Date.now();
    const slept = sleptFor(previousAt, now);
    previousAt = now;
    if (!slept) return;
    console.log(`[wake] resumed after about ${Math.round(slept / 60_000)} min of sleep`);
    for (const listener of listeners) {
      try {
        listener(slept);
      } catch (err) {
        console.error('[wake] listener failed:', (err as Error).message);
      }
    }
  }, CHECK_MS);
  timer.unref();
}
