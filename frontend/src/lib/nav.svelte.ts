// Responsive layout flags and navigation actions shared by components and keyboard shortcuts.
import { api } from './api'
import { t } from './i18n'
import { router, type Route } from './router.svelte'
import { store } from './store.svelte'
import type { ThreadSummary } from './types'

const WIDE = '(min-width: 1100px)'
const MEDIUM = '(min-width: 760px)'

class Nav {
  wide = $state(matchMedia(WIDE).matches)
  medium = $state(!matchMedia(WIDE).matches && matchMedia(MEDIUM).matches)
  mobile = $state(!matchMedia(MEDIUM).matches)

  constructor() {
    const update = () => {
      const w = matchMedia(WIDE).matches
      const m = matchMedia(MEDIUM).matches
      this.wide = w
      this.medium = !w && m
      this.mobile = !m
    }
    matchMedia(WIDE).addEventListener('change', update)
    matchMedia(MEDIUM).addEventListener('change', update)
  }

  private get groupId(): number | null {
    const r = router.route
    return r.name === 'group' || r.name === 'thread' || r.name === 'article' ? r.groupId : null
  }

  /** Opens a thread from the thread list. */
  async openThread(th: ThreadSummary): Promise<void> {
    const gid = this.groupId
    if (gid === null) return
    if (this.mobile && th.total > 1) {
      router.go({ name: 'thread', groupId: gid, root: th.root })
      return
    }
    // Open the first unread article of the thread (or the first one)
    let target = th.articleId
    if (th.unread > 0 && th.isRead) {
      try {
        const items = store.threadRoot === th.root ? store.threadItems : await store.loadThread(gid, th.root)
        target = items.find((i) => !i.isRead)?.id ?? target
      } catch {
        // fall back to the display article
      }
    }
    router.go({ name: 'article', groupId: gid, articleId: target })
  }

  openArticle(articleId: number): void {
    const gid = this.groupId
    if (gid !== null) router.go({ name: 'article', groupId: gid, articleId })
  }

  /** j / k: next / previous article in thread order, continuing into neighbouring threads. */
  async step(delta: 1 | -1): Promise<void> {
    const r = router.route
    const gid = this.groupId
    if (gid === null) return
    if (r.name === 'group') {
      const first = store.threads[0]
      if (first) await this.openThread(first)
      return
    }
    if (r.name === 'thread') {
      const item = delta === 1 ? store.threadItems[0] : null
      if (item) this.openArticle(item.id)
      return
    }
    if (r.name !== 'article') return
    const items = store.threadItems
    const idx = items.findIndex((i) => i.id === r.articleId)
    if (idx >= 0 && items[idx + delta]) {
      this.openArticle(items[idx + delta].id)
      return
    }
    // Move to the neighbouring thread
    const root = store.article?.root ?? store.threadRoot
    const tIdx = store.threads.findIndex((th) => th.root === root)
    const next = store.threads[tIdx + delta]
    if (tIdx >= 0 && next) this.openArticle(next.articleId)
  }

  async nextUnread(): Promise<void> {
    const gid = this.groupId
    if (gid === null) return
    const r = router.route
    const after = r.name === 'article' ? r.articleId : undefined
    try {
      const res = await api.get<{ next: { id: number; root: string } | null }>(`groups/${gid}/next-unread`, { after })
      if (res.next) {
        this.openArticle(res.next.id)
      } else {
        store.toast(t('No unread items available.'))
      }
    } catch (e) {
      store.toast((e as Error).message, 'error')
    }
  }

  /** Space: page down in the article, or jump to the next unread article at the end. */
  spaceKey(): boolean {
    const el = document.getElementById('article-scroll')
    if (el && el.scrollTop + el.clientHeight < el.scrollHeight - 4) {
      // The pinned article header covers the top of the view
      const head = el.querySelector<HTMLElement>('.article-head')?.offsetHeight ?? 0
      el.scrollBy({ top: (el.clientHeight - head) * 0.85, behavior: 'smooth' })
      return true
    }
    this.nextUnread()
    return true
  }

  toggleRead(): void {
    const a = store.article
    if (router.route.name === 'article' && a) store.markArticles([a.id], !a.isRead)
  }

  reply(): void {
    const r = router.route
    if (r.name === 'article') router.go({ name: 'compose', groupId: r.groupId, replyTo: r.articleId })
  }

  compose(): void {
    const gid = this.groupId
    router.go({ name: 'compose', groupId: gid ?? undefined })
  }

  /** The screen "back" leads to when there is no previous history entry (opened via a link). */
  parentRoute(): Route {
    const r = router.route
    switch (r.name) {
      case 'article':
        if (this.mobile && store.threadItems.length > 1 && store.article) {
          return { name: 'thread', groupId: r.groupId, root: store.article.root }
        }
        return { name: 'group', groupId: r.groupId }
      case 'thread':
        return { name: 'group', groupId: r.groupId }
      default: {
        const gid = store.prefs.activeGroupId
        return gid && store.group(gid) ? { name: 'group', groupId: gid } : { name: 'home' }
      }
    }
  }

  /** Back to the previous screen (like Android's back button); on the thread list: toggles the drawer. */
  up(): void {
    if (store.helpOpen) {
      store.helpOpen = false
      return
    }
    const r = router.route
    if (r.name === 'group' || r.name === 'home') {
      if (!this.wide) store.drawerOpen = !store.drawerOpen
      return
    }
    router.back(this.parentRoute())
  }
}

export const nav = new Nav()
