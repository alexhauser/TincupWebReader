// Hash based router (works on any static host without rewrite rules).
import { navMode } from './backstack'

export type Route =
  | { name: 'home' }
  | { name: 'group'; groupId: number }
  | { name: 'thread'; groupId: number; root: string }
  | { name: 'article'; groupId: number; articleId: number }
  | { name: 'compose'; groupId?: number; replyTo?: number; serverId?: number }
  | { name: 'subscribe'; serverId: number }
  | { name: 'servers' }
  | { name: 'server'; id: number | 'new' }
  | { name: 'settings' }
  | { name: 'search'; q: string; groupId?: number }
  | { name: 'invite'; token: string }

export function parse(hash: string): Route {
  const raw = hash.replace(/^#\/?/, '')
  const [path, qs] = raw.split('?', 2)
  const q = new URLSearchParams(qs ?? '')
  const p = path.split('/').filter(Boolean).map(decodeURIComponent)
  const num = (s: string | undefined) => (s && /^\d+$/.test(s) ? Number(s) : undefined)

  switch (p[0]) {
    case 'g': {
      const groupId = num(p[1])
      if (groupId === undefined) break
      if (p[2] === 't' && p[3]) return { name: 'thread', groupId, root: p[3] }
      if (p[2] === 'a' && num(p[3]) !== undefined) return { name: 'article', groupId, articleId: num(p[3])! }
      return { name: 'group', groupId }
    }
    case 'compose':
      return { name: 'compose', groupId: num(q.get('group') ?? undefined), replyTo: num(q.get('reply') ?? undefined), serverId: num(q.get('server') ?? undefined) }
    case 'subscribe':
      if (num(p[1]) !== undefined) return { name: 'subscribe', serverId: num(p[1])! }
      break
    case 'servers':
      if (p[1] === 'new') return { name: 'server', id: 'new' }
      if (num(p[1]) !== undefined) return { name: 'server', id: num(p[1])! }
      return { name: 'servers' }
    case 'settings':
      return { name: 'settings' }
    case 'search':
      return { name: 'search', q: q.get('q') ?? '', groupId: num(q.get('group') ?? undefined) }
    case 'invite':
      if (p[1]) return { name: 'invite', token: p[1] }
      break
  }
  return { name: 'home' }
}

export function href(route: Route): string {
  switch (route.name) {
    case 'home': return '#/'
    case 'group': return `#/g/${route.groupId}`
    case 'thread': return `#/g/${route.groupId}/t/${encodeURIComponent(route.root)}`
    case 'article': return `#/g/${route.groupId}/a/${route.articleId}`
    case 'compose': {
      const q = new URLSearchParams()
      if (route.groupId) q.set('group', String(route.groupId))
      if (route.replyTo) q.set('reply', String(route.replyTo))
      if (route.serverId) q.set('server', String(route.serverId))
      const s = q.toString()
      return '#/compose' + (s ? '?' + s : '')
    }
    case 'subscribe': return `#/subscribe/${route.serverId}`
    case 'servers': return '#/servers'
    case 'server': return `#/servers/${route.id}`
    case 'settings': return '#/settings'
    case 'search': {
      const q = new URLSearchParams()
      if (route.q) q.set('q', route.q)
      if (route.groupId) q.set('group', String(route.groupId))
      const s = q.toString()
      return '#/search' + (s ? '?' + s : '')
    }
    case 'invite': return `#/invite/${route.token}`
  }
}

interface HistoryState {
  /** Position in the app's back stack: 1 = root entry (the thread list). */
  depth: number
}

class Router {
  route = $state<Route>(parse(location.hash))
  /** Depth of the current history entry, see navMode() for how entries are pushed/replaced. */
  private depth = 1
  /** Route that replaces the root entry once history.go() has returned there. */
  private pendingRoot: Route | null = null

  constructor() {
    const state = history.state as Partial<HistoryState> | null
    if (typeof state?.depth === 'number') this.depth = state.depth
    else history.replaceState({ depth: 1 } satisfies HistoryState, '')
    window.addEventListener('popstate', () => this.onPopState())
    document.addEventListener('click', (e) => this.onClick(e))
  }

  private onPopState(): void {
    const state = history.state as Partial<HistoryState> | null
    if (typeof state?.depth === 'number') {
      this.depth = state.depth
    } else {
      // URL edited by hand: a new entry on top
      this.depth++
      history.replaceState({ depth: this.depth } satisfies HistoryState, '')
    }
    const pending = this.pendingRoot
    this.pendingRoot = null
    if (pending) {
      const h = href(pending)
      history.replaceState({ depth: this.depth } satisfies HistoryState, '', h)
      this.route = parse(h)
    } else {
      this.route = parse(location.hash)
    }
  }

  /** Routes clicks on internal links through go(), so they follow the back-stack policy. */
  private onClick(e: MouseEvent): void {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return
    const a = (e.target as Element | null)?.closest?.('a')
    if (!a || (a.target && a.target !== '_self') || a.hasAttribute('download')) return
    const h = a.getAttribute('href')
    if (!h?.startsWith('#/')) return
    e.preventDefault()
    this.go(parse(h))
  }

  go(route: Route, replace = false): void {
    const h = href(route)
    const mode = replace ? 'replace' : navMode(this.route, route)
    if (mode === 'root' && this.depth > 1) {
      // Back to the root entry, which onPopState() then replaces with the target
      this.pendingRoot = route
      history.go(1 - this.depth)
      return
    }
    if (mode === 'push' && location.hash !== h) {
      this.depth++
      history.pushState({ depth: this.depth } satisfies HistoryState, '', h)
    } else {
      history.replaceState({ depth: this.depth } satisfies HistoryState, '', h)
    }
    this.route = parse(h)
  }

  /** Goes back to the previous screen, or to `fallback` if there is none (e.g. opened via a link). */
  back(fallback: Route): void {
    if (this.depth > 1) history.back()
    else this.go(fallback, true)
  }
}

export const router = new Router()
