// Init script: tracks intervals that are still running and timeouts that have
// not fired, so a test can prove that Turbo visits clear a page's pollers
// instead of stacking new ones on top (the window survives a Turbo visit; only
// a full load resets it). Timeouts matter because the sidebar badges and the
// Usenet page poll with a timeout that re-arms itself, not an interval.
declare global {
  interface Window {
    /** `chains`: callback names of the pending timeouts of a second or more. */
    __smokeTimers: { live(): number; chains(): string[] };
  }
}

export function installTimerRegistry(): void {
  const live = new Set<unknown>();
  const pending = new Map<unknown, { name: string; delay: number }>();
  const setT = window.setTimeout;
  const setI = window.setInterval;
  const clearI = window.clearInterval;
  const clearT = window.clearTimeout;
  window.setInterval = function (this: unknown, ...args: Parameters<typeof setInterval>) {
    const id = setI.apply(this, args);
    live.add(id);
    return id;
  } as typeof window.setInterval;
  window.clearInterval = function (this: unknown, id?: number) {
    live.delete(id);
    pending.delete(id);
    return clearI.call(this, id);
  } as typeof window.clearInterval;
  window.setTimeout = function (this: unknown, handler: TimerHandler, delay?: number, ...args: unknown[]) {
    if (typeof handler !== 'function') return setT.call(this, handler, delay, ...args);
    const id: number = setT.call(this, function (this: unknown, ...a: unknown[]) {
      pending.delete(id);
      return handler.apply(this, a);
    }, delay, ...args);
    pending.set(id, { name: handler.name || '(anonymous)', delay: delay ?? 0 });
    return id;
  } as typeof window.setTimeout;
  // clearTimeout clears an interval id too, and the other way round.
  window.clearTimeout = function (this: unknown, id?: number) {
    live.delete(id);
    pending.delete(id);
    return clearT.call(this, id);
  } as typeof window.clearTimeout;
  window.__smokeTimers = {
    live: () => live.size,
    chains: () => [...pending.values()].filter((t) => t.delay >= 1000).map((t) => t.name).sort(),
  };
}
