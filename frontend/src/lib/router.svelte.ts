// Hash based router (works on any static host without rewrite rules).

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

class Router {
  route = $state<Route>(parse(location.hash))

  constructor() {
    window.addEventListener('hashchange', () => {
      this.route = parse(location.hash)
    })
  }

  go(route: Route, replace = false): void {
    const h = href(route)
    if (replace) {
      history.replaceState(history.state, '', h)
      this.route = parse(h)
    } else if (location.hash !== h) {
      location.hash = h
    } else {
      this.route = parse(h)
    }
  }
}

export const router = new Router()
