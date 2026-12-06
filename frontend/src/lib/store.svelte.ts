// Central application state (Svelte 5 runes).
import { api, ApiError, setCsrfToken, setUnauthenticatedHandler } from './api'
import { setLanguage, t, tServer } from './i18n'
import type { Article, BodiesResult, Group, Prefs, Server, SessionInfo, SyncResult, ThreadItem, ThreadSummary, User } from './types'

export interface Toast {
  id: number
  text: string
  kind: 'info' | 'error'
  action?: { label: string; run: () => void }
}

export interface ConfirmRequest {
  message: string
  buttons: { label: string; value: string; primary?: boolean; danger?: boolean }[]
  resolve: (value: string | null) => void
}

const PAGE = 100
/** Desktop: how long a thread the user left keeps its place (row and tree) before it collapses. */
export const LEAVE_DELAY_MS = 800

class Store {
  // session
  ready = $state(false)
  authenticated = $state(false)
  mfaPending = $state(false)
  setupRequired = $state(false)
  setupEnabled = $state(false)
  user = $state<User | null>(null)
  prefs = $state<Prefs>({
    theme: 'system', language: 'auto', hideRead: false, threadSort: 'date', textSize: 15, reflow: true,
    preferHtml: false, showImages: true, monoFont: false, navBarExpanded: false, activeServerId: null,
    activeGroupId: null, collapsedServers: [],
  })
  version = $state('')

  // data
  servers = $state<Server[]>([])
  groups = $state<Group[]>([])
  groupsLoaded = $state(false)

  threadsGroupId = $state<number | null>(null)
  threads = $state<ThreadSummary[]>([])
  threadsTotal = $state(0)
  threadsLoading = $state(false)
  threadsError = $state<string | null>(null)
  /** "Hide read" and the group has exactly one unread thread with replies: the desktop thread list
   * shows its tree right away, without opening (and so marking read) an article. Decided when the
   * list is loaded, not on every list change, so a second thread arriving later doesn't collapse it. */
  autoExpandRoot = $state<string | null>(null)

  threadRoot = $state<string | null>(null)
  threadItems = $state<ThreadItem[]>([])
  /** Articles of the loaded thread that were unread when it was loaded (or marked unread since). With
   * "hide read", these stay visible in the thread tree so entries don't vanish while reading the thread. */
  threadUnreadIds = $state.raw(new Set<number>())
  threadLoading = $state(false)

  article = $state<Article | null>(null)
  articleLoading = $state(false)
  articleError = $state<ApiError | null>(null)

  // ui
  syncing = $state(false)
  syncStatus = $state<string | null>(null)
  syncError = $state<string | null>(null)
  downloadingBodies = $state(false)
  private bodiesCancelled = false
  drawerOpen = $state(false)
  toasts = $state<Toast[]>([])
  confirmRequest = $state<ConfirmRequest | null>(null)
  helpOpen = $state(false)
  langVersion = $state(0)

  private toastSeq = 0
  private threadsRequest = 0
  private articleRequest = 0

  constructor() {
    setUnauthenticatedHandler(() => {
      if (this.authenticated) {
        this.authenticated = false
        this.user = null
      }
    })
  }

  // ------------------------------------------------------------------ session

  async init(): Promise<void> {
    try {
      const s = await api.get<SessionInfo>('session')
      this.applySession(s)
      if (s.setupRequired) await this.loadSetupStatus()
    } catch (e) {
      // A fresh installation without database schema cannot answer /session yet
      if (!(await this.loadSetupStatus())) this.toast((e as Error).message, 'error')
    } finally {
      this.ready = true
    }
  }

  private async loadSetupStatus(): Promise<boolean> {
    try {
      const st = await api.get<{ needsSetup: boolean; setupEnabled: boolean }>('setup')
      this.setupRequired = st.needsSetup
      this.setupEnabled = st.setupEnabled
      return st.needsSetup
    } catch {
      return false
    }
  }

  applySession(s: SessionInfo): void {
    this.version = s.build ? `${s.version} (${s.build})` : s.version
    this.authenticated = s.authenticated
    this.mfaPending = !!s.mfaPending
    this.user = s.user ?? null
    if (s.prefs) {
      this.prefs = s.prefs
      this.applyPrefsSideEffects()
    }
    setCsrfToken(s.csrfToken)
  }

  async reloadSession(): Promise<void> {
    this.applySession(await api.get<SessionInfo>('session'))
  }

  async logout(): Promise<void> {
    try {
      await api.post('auth/logout')
    } finally {
      setCsrfToken(null)
      this.authenticated = false
      this.user = null
      this.servers = []
      this.groups = []
      this.threads = []
      this.article = null
      this.groupsLoaded = false
    }
  }

  // ------------------------------------------------------------------ prefs

  applyPrefsSideEffects(): void {
    const theme = this.prefs.theme
    const root = document.documentElement
    if (theme === 'system') root.removeAttribute('data-theme')
    else root.setAttribute('data-theme', theme)
    const before = document.documentElement.lang
    setLanguage(this.prefs.language)
    if (before && before !== document.documentElement.lang) this.langVersion++
  }

  async setPref<K extends keyof Prefs>(key: K, value: Prefs[K]): Promise<void> {
    this.prefs[key] = value
    this.applyPrefsSideEffects()
    try {
      await api.put('me/prefs', { [key]: value })
    } catch (e) {
      this.toast((e as Error).message, 'error')
    }
  }

  // ------------------------------------------------------------------ servers & groups

  async loadServers(): Promise<void> {
    this.servers = await api.get<Server[]>('servers')
  }

  async loadGroups(): Promise<void> {
    this.groups = await api.get<Group[]>('groups')
    this.groupsLoaded = true
  }

  async loadAll(): Promise<void> {
    await Promise.all([this.loadServers(), this.loadGroups()])
  }

  server(id: number | null | undefined): Server | undefined {
    return this.servers.find((s) => s.id === id)
  }

  group(id: number | null | undefined): Group | undefined {
    return this.groups.find((g) => g.id === id)
  }

  serverColor(serverId: number | undefined): string {
    return this.server(serverId)?.color ?? 'var(--accent)'
  }

  // ------------------------------------------------------------------ threads

  async loadThreads(groupId: number, reset = true): Promise<void> {
    const req = ++this.threadsRequest
    if (reset) {
      if (this.threadsGroupId !== groupId) {
        this.threads = []
        this.threadsTotal = 0
        this.autoExpandRoot = null
      }
      this.threadsGroupId = groupId
    }
    this.threadsLoading = true
    this.threadsError = null
    try {
      const offset = reset ? 0 : this.threads.length
      const limit = reset ? Math.max(PAGE, Math.min(this.threads.length, 500)) : PAGE
      const res = await api.get<{ total: number; threads: ThreadSummary[] }>(`groups/${groupId}/threads`, {
        unreadOnly: this.prefs.hideRead, sort: this.prefs.threadSort, limit, offset,
      })
      if (req !== this.threadsRequest) return
      let threads = res.threads
      // With "hide read" the server leaves out fully read threads; keep the one being read in place
      const keep = reset && this.prefs.hideRead && this.activeRoot !== null
        ? this.threads.findIndex((x) => x.root === this.activeRoot) : -1
      if (keep >= 0 && !threads.some((x) => x.root === this.activeRoot)) {
        threads = [...threads]
        threads.splice(Math.min(keep, threads.length), 0, this.threads[keep])
      }
      this.threads = reset ? threads : [...this.threads, ...threads]
      this.threadsTotal = res.total
      if (reset) {
        const only = res.total === 1 && res.threads.length === 1 && res.threads[0].total > 1 ? res.threads[0].root : null
        if (!this.prefs.hideRead) this.autoExpandRoot = null
        else if (only) this.autoExpandRoot = only
        else if (!threads.some((x) => x.root === this.autoExpandRoot)) this.autoExpandRoot = null
        // The open thread's tree is loaded separately; reload it if new articles arrived (e.g. after
        // posting a reply) or its read state changed elsewhere, so the tree matches the summary.
        const open = this.threadRoot ? res.threads.find((x) => x.root === this.threadRoot) : undefined
        if (open && (open.total !== this.threadItems.length
          || open.unread !== this.threadItems.filter((i) => !i.isRead).length)) {
          await this.refreshThread(groupId, open.root).catch(() => {})
        }
      }
    } catch (e) {
      if (req === this.threadsRequest) this.threadsError = (e as Error).message
    } finally {
      if (req === this.threadsRequest) this.threadsLoading = false
    }
  }

  /** Thread the user is in (reading one of its articles or viewing it). With "hide read", a fully read
   * thread stays listed while it is active and is removed once the user moves on. */
  private activeRoot: string | null = null
  private pruneTimer: ReturnType<typeof setTimeout> | undefined
  /** Threads currently being removed by a delayed prune. The thread list animates only these out
   * (collapsing), so other list changes such as switching groups stay instant. */
  pruningRoots = new Set<string>()

  /** `delay` (ms): wait before removing the thread that was left, so the list doesn't shift right
   * after a click; the removal is then animated. Without delay it is removed at once (mobile, where
   * the list is not visible at that moment). */
  setActiveThread(root: string | null, opts: { delay?: number } = {}): void {
    if (root === this.activeRoot) return
    this.activeRoot = root
    clearTimeout(this.pruneTimer)
    if (opts.delay) {
      this.pruneTimer = setTimeout(() => this.pruneReadThreads(true), opts.delay)
    } else {
      this.pruneReadThreads()
    }
  }

  /** "Hide read": drops threads without unread articles from the list, except the active one. */
  pruneReadThreads(animate = false): void {
    if (!this.prefs.hideRead) return
    const kept = this.threads.filter((x) => x.unread > 0 || x.root === this.activeRoot)
    const removed = this.threads.length - kept.length
    if (removed > 0) {
      const keptRoots = new Set(kept.map((x) => x.root))
      this.pruningRoots = animate ? new Set(this.threads.filter((x) => !keptRoots.has(x.root)).map((x) => x.root)) : new Set()
      this.threads = kept
      this.threadsTotal = Math.max(kept.length, this.threadsTotal - removed)
    }
  }

  async loadThread(groupId: number, root: string): Promise<ThreadItem[]> {
    this.threadLoading = true
    try {
      const items = await api.get<ThreadItem[]>(`groups/${groupId}/thread`, { root })
      this.threadRoot = root
      this.threadItems = items
      // The article being shown was just marked read by opening it (that happens before the thread loads)
      const shown = this.article?.root === root ? [this.article.id] : []
      this.threadUnreadIds = new Set([...items.filter((i) => !i.isRead).map((i) => i.id), ...shown])
      // Opening an article of another thread marks it read before its thread is loaded, so the local
      // counter update can't reach this thread's summary. Resync it from the loaded items.
      const th = this.threads.find((x) => x.root === root)
      if (th && items.length > 0) {
        th.unread = items.filter((i) => !i.isRead).length
        th.isRead = items.find((i) => i.id === th.articleId)?.isRead ?? th.isRead
      }
      return items
    } finally {
      this.threadLoading = false
    }
  }

  /** Reloads the open thread's tree in place (no loading state). Articles that were unread in the
   * tree before stay in `threadUnreadIds`, so with "hide read" nothing the user is reading vanishes. */
  async refreshThread(groupId: number, root: string): Promise<void> {
    const items = await api.get<ThreadItem[]>(`groups/${groupId}/thread`, { root })
    if (this.threadRoot !== root) return
    const ids = new Set(items.map((i) => i.id))
    this.threadItems = items
    this.threadUnreadIds = new Set([
      ...[...this.threadUnreadIds].filter((id) => ids.has(id)),
      ...items.filter((i) => !i.isRead).map((i) => i.id),
    ])
  }

  // ------------------------------------------------------------------ article

  async openArticle(articleId: number, opts: { refetch?: boolean; html?: boolean } = {}): Promise<Article | null> {
    const req = ++this.articleRequest
    this.articleLoading = true
    this.articleError = null
    try {
      const a = await api.get<Article>(`articles/${articleId}`, {
        markRead: true, refetch: opts.refetch ? true : undefined, html: opts.html === undefined ? undefined : opts.html,
      })
      if (req !== this.articleRequest) return null
      const wasUnread = this.isUnreadLocally(articleId)
      this.article = a
      if (wasUnread) this.applyReadLocally([articleId], true)
      return a
    } catch (e) {
      if (req === this.articleRequest) {
        this.article = null
        this.articleError = e instanceof ApiError ? e : new ApiError(0, 'error', String(e))
      }
      return null
    } finally {
      if (req === this.articleRequest) this.articleLoading = false
    }
  }

  private isUnreadLocally(articleId: number): boolean {
    const item = this.threadItems.find((i) => i.id === articleId)
    if (item) return !item.isRead
    const th = this.threads.find((t) => t.articleId === articleId)
    return th ? !th.isRead : true
  }

  // ------------------------------------------------------------------ read state

  /** Updates counters locally after articles changed their read state. */
  applyReadLocally(ids: number[], read: boolean): void {
    const set = new Set(ids)
    let changedInThread = 0
    for (const item of this.threadItems) {
      if (set.has(item.id) && item.isRead !== read) {
        item.isRead = read
        changedInThread++
      }
    }
    if (!read && changedInThread > 0) this.threadUnreadIds = new Set([...this.threadUnreadIds, ...ids])
    const root = this.threadRoot
    for (const th of this.threads) {
      if (set.has(th.articleId)) th.isRead = read
      if (root && th.root === root && changedInThread > 0) {
        th.unread = Math.max(0, Math.min(th.total, th.unread + (read ? -changedInThread : changedInThread)))
      } else if (set.has(th.articleId) && th.total === 1) {
        th.unread = read ? 0 : 1
      }
    }
    // Group counters are refreshed from the server (cross-posts may affect several groups).
    this.refreshGroupsSoon()
  }

  private groupsTimer: number | undefined
  refreshGroupsSoon(): void {
    clearTimeout(this.groupsTimer)
    this.groupsTimer = window.setTimeout(() => this.loadGroups().catch(() => {}), 400)
  }

  async markArticles(ids: number[], read: boolean): Promise<void> {
    this.applyReadLocally(ids, read)
    if (this.article && ids.includes(this.article.id)) this.article.isRead = read
    try {
      await api.post('articles/read', { ids, read })
    } catch (e) {
      this.toast((e as Error).message, 'error')
    }
  }

  async markThread(groupId: number, root: string, read: boolean): Promise<void> {
    await api.post(`groups/${groupId}/thread-read`, { root, read })
    const th = this.threads.find((x) => x.root === root)
    if (th) {
      th.unread = read ? 0 : th.total
      th.isRead = read
    }
    if (this.threadRoot === root) {
      for (const i of this.threadItems) i.isRead = read
      if (!read) this.threadUnreadIds = new Set(this.threadItems.map((i) => i.id))
    }
    if (this.prefs.hideRead && read) this.threads = this.threads.filter((x) => x.root !== root)
    await this.loadGroups()
  }

  async markGroup(groupId: number, read = true): Promise<void> {
    await api.post(`groups/${groupId}/read`, { read })
    await this.loadGroups()
    if (this.threadsGroupId === groupId) await this.loadThreads(groupId)
    if (this.threadRoot) for (const i of this.threadItems) i.isRead = read
  }

  async markServer(serverId: number): Promise<void> {
    await api.post(`servers/${serverId}/read`, { read: true })
    await this.loadGroups()
    if (this.threadsGroupId) await this.loadThreads(this.threadsGroupId)
  }

  // ------------------------------------------------------------------ sync

  async sync(opts: { serverId?: number; groupIds?: number[]; quiet?: boolean } = {}): Promise<void> {
    if (this.syncing) return
    this.syncing = true
    this.syncError = null
    this.syncStatus = t('Syncing…')
    let total = 0
    try {
      for (let round = 0; round < 30; round++) {
        const res = await api.post<SyncResult>('sync', { serverId: opts.serverId, groupIds: opts.groupIds })
        const errors = res.servers.filter((s) => s.error).map((s) => `${this.server(s.serverId)?.name ?? s.serverId}: ${tServer(s.error ?? '')}`)
        total += res.servers.reduce((n, s) => n + s.newArticles, 0)
        if (errors.length) this.syncError = errors.join('; ')
        this.syncStatus = t('{n} new articles', { n: total })
        await this.loadGroups()
        if (res.done || res.servers.every((s) => s.locked)) break
      }
      await this.loadServers()
      if (this.threadsGroupId) await this.loadThreads(this.threadsGroupId)
      if (this.syncError && !opts.quiet) this.toast(t('Sync failed: {error}', { error: this.syncError }), 'error')
    } catch (e) {
      this.syncError = (e as Error).message
      if (!opts.quiet) this.toast(t('Sync failed: {error}', { error: this.syncError }), 'error')
    } finally {
      this.syncing = false
      window.setTimeout(() => {
        if (!this.syncing) this.syncStatus = null
      }, 4000)
    }
  }

  /**
   * Downloads the bodies of all cached headers that have none yet (all servers, one server or
   * some groups), in time-limited rounds until done or cancelled. Shares the sync status line.
   */
  async downloadBodies(opts: { serverId?: number; groupIds?: number[] } = {}): Promise<void> {
    if (this.syncing) return
    this.syncing = true
    this.downloadingBodies = true
    this.bodiesCancelled = false
    this.syncError = null
    this.syncStatus = t('Downloading message texts…')
    let fetched = 0
    let remaining = 0
    try {
      for (let round = 0; round < 300 && !this.bodiesCancelled; round++) {
        const res = await api.post<BodiesResult>('bodies', { serverId: opts.serverId, groupIds: opts.groupIds })
        const errors = res.servers.filter((s) => s.error).map((s) => `${this.server(s.serverId)?.name ?? s.serverId}: ${tServer(s.error ?? '')}`)
        if (errors.length) this.syncError = errors.join('; ')
        fetched += res.servers.reduce((n, s) => n + s.fetched, 0)
        remaining = res.servers.reduce((n, s) => n + s.remaining, 0)
        this.syncStatus = t('{n} message texts downloaded, {m} remaining', { n: fetched, m: remaining })
        if (res.done || res.servers.every((s) => s.locked) || errors.length) break
      }
      if (this.syncError) this.toast(t('Download failed: {error}', { error: this.syncError }), 'error')
      else if (this.bodiesCancelled) this.toast(t('Download stopped: {n} message texts downloaded, {m} remaining', { n: fetched, m: remaining }))
      else this.toast(t('{n} message texts downloaded', { n: fetched }))
    } catch (e) {
      this.syncError = (e as Error).message
      this.toast(t('Download failed: {error}', { error: this.syncError }), 'error')
    } finally {
      this.syncing = false
      this.downloadingBodies = false
      window.setTimeout(() => {
        if (!this.syncing) this.syncStatus = null
      }, 4000)
    }
  }

  /** Stops a running body download after the current round. */
  cancelBodies(): void {
    this.bodiesCancelled = true
    this.syncStatus = t('Stopping…')
  }

  // ------------------------------------------------------------------ ui helpers

  toast(text: string, kind: 'info' | 'error' = 'info', action?: Toast['action']): void {
    const id = ++this.toastSeq
    this.toasts.push({ id, text, kind, action })
    window.setTimeout(() => this.dismissToast(id), kind === 'error' ? 8000 : 4000)
  }

  dismissToast(id: number): void {
    this.toasts = this.toasts.filter((t) => t.id !== id)
  }

  confirm(message: string, buttons?: ConfirmRequest['buttons']): Promise<string | null> {
    return new Promise((resolve) => {
      this.confirmRequest = {
        message,
        buttons: buttons ?? [
          { label: t('Cancel'), value: 'cancel' },
          { label: t('OK'), value: 'ok', primary: true },
        ],
        resolve: (v) => {
          this.confirmRequest = null
          resolve(v)
        },
      }
    })
  }

  async ask(message: string): Promise<boolean> {
    return (await this.confirm(message)) === 'ok'
  }
}

export const store = new Store()
