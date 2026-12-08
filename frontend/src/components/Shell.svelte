<script lang="ts">
  import { onDestroy, onMount, untrack } from 'svelte'
  import { LEAVE_DELAY_MS, store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { t } from '../lib/i18n'
  import { nav } from '../lib/nav.svelte'
  import { onCloseRequest } from '../lib/closeRequest'
  import Sidebar from './Sidebar.svelte'
  import ThreadList from './ThreadList.svelte'
  import ThreadView from './ThreadView.svelte'
  import ArticleView from './ArticleView.svelte'
  import Compose from './Compose.svelte'
  import Subscribe from './Subscribe.svelte'
  import Servers from './Servers.svelte'
  import ServerEdit from './ServerEdit.svelte'
  import Settings from './Settings.svelte'
  import Search from './Search.svelte'
  import ShortcutHelp from './ShortcutHelp.svelte'
  import Icon from './Icon.svelte'

  const route = $derived(router.route)
  const isPage = $derived(['compose', 'subscribe', 'servers', 'server', 'settings', 'search'].includes(route.name))
  const groupId = $derived('groupId' in route && route.name !== 'compose' && route.name !== 'search' ? route.groupId : null)

  let loaded = $state(false)
  let lastRefresh = Date.now()
  let timer: number | undefined

  onMount(async () => {
    try {
      await store.loadAll()
    } catch (e) {
      store.toast((e as Error).message, 'error')
    }
    loaded = true
    const stale = store.servers.some((s) => s.syncEnabled && (!s.lastSyncAt || Date.now() / 1000 - s.lastSyncAt > 600))
    if (stale && store.groups.length) store.sync({ quiet: true })
    timer = window.setInterval(refreshIfStale, 60_000)
    document.addEventListener('visibilitychange', refreshIfStale)
  })

  onDestroy(() => {
    clearInterval(timer)
    clearTimeout(exitTimer)
    document.removeEventListener('visibilitychange', refreshIfStale)
  })

  function refreshIfStale() {
    if (document.visibilityState !== 'visible' || store.syncing) return
    if (Date.now() - lastRefresh < 5 * 60_000) return
    lastRefresh = Date.now()
    store.loadAll().catch(() => {})
    if (store.threadsGroupId) store.loadThreads(store.threadsGroupId).catch(() => {})
  }

  // Home: redirect to the last used group, or to the server setup
  $effect(() => {
    if (!loaded || route.name !== 'home') return
    if (store.servers.length === 0) {
      router.go({ name: 'servers' }, true)
      return
    }
    const last = store.group(store.prefs.activeGroupId)
    const target = last ?? store.groups[0]
    if (target && nav.wide) router.go({ name: 'group', groupId: target.id }, true)
  })

  // Load thread list when the group changes
  $effect(() => {
    if (!loaded || groupId === null) return
    if (store.threadsGroupId !== groupId) {
      store.loadThreads(groupId)
      if (store.prefs.activeGroupId !== groupId) {
        const g = store.group(groupId)
        store.setPref('activeGroupId', groupId)
        if (g && store.prefs.activeServerId !== g.serverId) store.setPref('activeServerId', g.serverId)
      }
    }
  })

  // Thread route: load the thread
  $effect(() => {
    if (!loaded || route.name !== 'thread') return
    const { groupId: gid, root } = route
    if (store.threadRoot !== root) store.loadThread(gid, root).catch((e) => store.toast(e.message, 'error'))
  })

  // Article route: load article and its thread (for previous/next navigation)
  $effect(() => {
    if (!loaded || route.name !== 'article') return
    const { groupId: gid, articleId } = route
    if (store.article?.id === articleId) return
    store.openArticle(articleId).then((a) => {
      if (a && store.threadRoot !== a.root) store.loadThread(gid, a.root).catch(() => {})
    })
  })

  // Track the thread the user is in. "Hide read" removes a fully read thread from the list only once
  // the user leaves it (other thread, next unread, back to the list), not while it is still open.
  // undefined = unknown yet (article loading) or a page like compose/settings: keep the current state.
  const activeRoot = $derived.by((): string | null | undefined => {
    if (route.name === 'thread') return route.root
    if (route.name === 'article') {
      if (store.article?.id === route.articleId) return store.article.root
      if (store.threadItems.some((i) => i.id === route.articleId)) return store.threadRoot
      return undefined
    }
    return route.name === 'group' || route.name === 'home' ? null : undefined
  })
  $effect(() => {
    const root = activeRoot
    // Desktop: the list stays visible, so let the click settle before the left thread collapses
    if (root !== undefined) untrack(() => store.setActiveThread(root, { delay: nav.mobile ? 0 : LEAVE_DELAY_MS }))
  })

  // System back gesture, as in the Android app: on the thread list (root) it toggles the drawer, and a
  // second back within 2 s leaves the app (no watcher, so the root history entry is left). Elsewhere it
  // closes an open drawer; otherwise the browser history pops the screen (see backstack.ts).
  let exitArmed = $state(false)
  let exitTimer: number | undefined
  const atRoot = $derived(route.name === 'group' || route.name === 'home')
  $effect(() => {
    if (nav.wide || exitArmed) return
    if (atRoot) {
      return onCloseRequest(() => {
        store.drawerOpen = !store.drawerOpen
        store.toast(t('Press back again to exit.'))
        exitArmed = true
        exitTimer = window.setTimeout(() => (exitArmed = false), 2000)
      })
    }
    if (store.drawerOpen) return onCloseRequest(() => (store.drawerOpen = false))
  })

  // Close the drawer on navigation
  $effect(() => {
    void route
    if (!nav.wide) store.drawerOpen = false
  })

  // Mobile + "Hide read": going back onto a screen with nothing left to read skips it (fully read
  // thread → on to the thread list) or opens the drawer (empty thread list → pick another group).
  // Runs once per arrival (only `route` is tracked), so marking a thread read while viewing it doesn't
  // move the user. Declared after the drawer-closing effect so that one cannot undo the opening.
  $effect(() => {
    const r = route
    untrack(() => {
      if (!nav.mobile || !router.viaBack || !store.prefs.hideRead) return
      if (r.name === 'thread') {
        if (store.threadRoot === r.root && !store.threadLoading && store.threadItems.length > 0
          && store.threadItems.every((i) => i.isRead)) nav.up()
      } else if (r.name === 'group') {
        if (store.threadsGroupId === r.groupId && !store.threadsLoading && store.threads.length === 0) {
          store.drawerOpen = true
        }
      }
    })
  })

  function isTyping(e: KeyboardEvent): boolean {
    const el = e.target as HTMLElement | null
    return !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName))
  }

  function onKey(e: KeyboardEvent) {
    if (e.ctrlKey || e.metaKey || e.altKey || isTyping(e) || store.confirmRequest) return
    switch (e.key) {
      case 'j': nav.step(1); break
      case 'k': nav.step(-1); break
      case 'n': nav.nextUnread(); break
      case ' ': if (!isPage && nav.spaceKey()) break; return
      case 'm': nav.toggleRead(); break
      case 'r': nav.reply(); break
      case 'c': nav.compose(); break
      case 'R': store.sync(); break
      case '/': router.go({ name: 'search', q: '', groupId: groupId ?? undefined }); break
      case 'u': case 'Escape': nav.up(); break
      case '?': store.helpOpen = !store.helpOpen; break
      default: return
    }
    e.preventDefault()
  }
</script>

<svelte:window onkeydown={onKey} />

<div class="shell" class:wide={nav.wide} class:medium={nav.medium} class:mobile={nav.mobile}>
  <aside class="sidebar" class:open={store.drawerOpen} aria-label={t('Subscribed newsgroups')}>
    <Sidebar />
  </aside>
  {#if !nav.wide && store.drawerOpen}
    <button class="scrim" aria-label={t('Close')} onclick={() => (store.drawerOpen = false)}></button>
  {/if}

  <main class="main">
    {#if !loaded}
      <div class="center"><div class="spinner"></div></div>
    {:else if isPage}
      <div class="pane page-pane">
        {#if route.name === 'compose'}
          {#key route}<Compose groupId={route.groupId} replyTo={route.replyTo} serverId={route.serverId} />{/key}
        {:else if route.name === 'subscribe'}
          {#key route.serverId}<Subscribe serverId={route.serverId} />{/key}
        {:else if route.name === 'servers'}
          <Servers />
        {:else if route.name === 'server'}
          {#key route.id}<ServerEdit id={route.id} />{/key}
        {:else if route.name === 'settings'}
          <Settings />
        {:else if route.name === 'search'}
          <Search q={route.q} groupId={route.groupId} />
        {/if}
      </div>
    {:else}
      <div class="pane list-pane" class:hidden={nav.mobile && (route.name === 'thread' || route.name === 'article')}>
        <ThreadList groupId={groupId} />
      </div>
      <div class="pane detail-pane" class:hidden={nav.mobile && route.name !== 'thread' && route.name !== 'article'}>
        {#if route.name === 'article'}
          <ArticleView groupId={route.groupId} articleId={route.articleId} />
        {:else if route.name === 'thread'}
          <ThreadView groupId={route.groupId} root={route.root} />
        {:else}
          <div class="center placeholder">
            <Icon name="forum" size={56} />
            <p>{groupId ? t('Select an article') : t('Select a newsgroup')}</p>
          </div>
        {/if}
      </div>
    {/if}
  </main>
</div>

{#if store.helpOpen}
  <ShortcutHelp />
{/if}

<style>
  .shell {
    display: flex;
    height: 100%;
    height: 100dvh;
    overflow: hidden;
  }
  .sidebar {
    width: var(--sidebar-w);
    flex: none;
    height: 100%;
    background: var(--surface-2);
    border-right: 1px solid var(--border);
    overflow: hidden;
    z-index: 30;
  }
  .shell:not(.wide) .sidebar {
    position: fixed;
    left: 0;
    top: 0;
    bottom: 0;
    width: min(var(--sidebar-w), 86vw);
    transform: translateX(-102%);
    transition: transform .2s ease;
    box-shadow: var(--shadow-lg);
  }
  .shell:not(.wide) .sidebar.open { transform: none; }
  .scrim {
    position: fixed;
    inset: 0;
    border: none;
    background: rgba(0, 0, 0, .4);
    z-index: 25;
    animation: fade .2s;
  }
  @keyframes fade { from { opacity: 0; } }

  .main {
    flex: 1;
    min-width: 0;
    display: flex;
    height: 100%;
  }
  .pane { height: 100%; min-width: 0; overflow: hidden; position: relative; }
  .list-pane {
    width: var(--list-w);
    flex: none;
    border-right: 1px solid var(--border);
    background: var(--surface);
  }
  .detail-pane { flex: 1; background: var(--bg); }
  .page-pane { flex: 1; background: var(--bg); }
  .shell.medium .list-pane { width: 42%; min-width: 320px; }
  .shell.mobile .list-pane, .shell.mobile .detail-pane { width: 100%; flex: 1; border-right: none; }
  .hidden { display: none; }

  .center {
    height: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8px;
  }
  .placeholder { color: var(--text-3); opacity: .8; }
</style>
