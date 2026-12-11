// Init script: tracks intervals that are still running, so a test can prove
// that Turbo visits clear a page's pollers instead of stacking new ones on
// top (the window survives a Turbo visit; only a full load resets it).
declare global {
  interface Window {
    __smokeTimers: { live(): number };
  }
}

export function installTimerRegistry(): void {
  const live = new Set<unknown>();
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
    return clearI.call(this, id);
  } as typeof window.clearInterval;
  // clearTimeout clears an interval id too.
  window.clearTimeout = function (this: unknown, id?: number) {
    live.delete(id);
    return clearT.call(this, id);
  } as typeof window.clearTimeout;
  window.__smokeTimers = { live: () => live.size };
}
