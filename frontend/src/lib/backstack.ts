// Back-stack policy: keeps the browser history shaped like the Android app's back stack, so the
// system back gesture behaves the same (thread list = root, article prev/next in place, pages on top).
import type { Route } from './router.svelte'

/**
 * push    – new history entry on top (back returns to the current screen)
 * replace – replace the current entry (moving sideways, e.g. to the next article)
 * root    – return to the root entry and replace it (switching the newsgroup)
 */
export type NavMode = 'push' | 'replace' | 'root'

export function navMode(from: Route, to: Route): NavMode {
  if (to.name === 'group' || to.name === 'home') return 'root'
  if (to.name === 'invite') return 'replace'
  if (from.name === to.name) return 'replace'
  return 'push'
}
