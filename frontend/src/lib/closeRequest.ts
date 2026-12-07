// System back gesture (Android) for drawers and overlays via the CloseWatcher API (Chromium 120+).
// Only on touch devices: on desktop, CloseWatcher also reacts to Esc, which has its own key handling.

interface CloseWatcherLike {
  onclose: (() => void) | null
  destroy(): void
}

type CloseWatcherCtor = new () => CloseWatcherLike

const Ctor = (globalThis as { CloseWatcher?: CloseWatcherCtor }).CloseWatcher
const touch = typeof matchMedia === 'function' && matchMedia('(pointer: coarse)').matches

export const closeRequestsSupported = !!Ctor && touch

/**
 * Calls `handler` when the user presses back (once; the watcher is used up by that).
 * Returns a function that removes the watcher. A no-op where unsupported.
 */
export function onCloseRequest(handler: () => void): () => void {
  if (!closeRequestsSupported || !Ctor) return () => {}
  let watcher: CloseWatcherLike | null
  try {
    watcher = new Ctor()
  } catch {
    return () => {}
  }
  watcher.onclose = () => {
    watcher = null
    handler()
  }
  return () => {
    watcher?.destroy()
    watcher = null
  }
}
