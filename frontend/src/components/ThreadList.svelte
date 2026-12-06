<script lang="ts">
  import { onDestroy, untrack } from 'svelte'
  import { slide } from 'svelte/transition'
  import { LEAVE_DELAY_MS, store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { nav } from '../lib/nav.svelte'
  import { t } from '../lib/i18n'
  import { shortDate, unreadBadge } from '../lib/format'
  import type { ThreadItem, ThreadSummary } from '../lib/types'
  import Icon from './Icon.svelte'
  import Menu from './Menu.svelte'
  import ThreadTree from './ThreadTree.svelte'

  let { groupId }: { groupId: number | null } = $props()

  const group = $derived(store.group(groupId))
  const route = $derived(router.route)
  const currentRoot = $derived(
    route.name === 'thread' ? route.root : route.name === 'article' ? (store.article?.root ?? null) : null,
  )
  const currentArticleId = $derived(route.name === 'article' ? route.articleId : null)
  const visibleThreads = $derived(store.threadsGroupId === groupId ? store.threads : [])
  // Expanded thread tree (desktop): with "hide read", show only articles that were unread when the
  // thread was opened, so the one being read (and those read in this pass) don't vanish from under the cursor.
  const treeItems = $derived(store.prefs.hideRead
    ? store.threadItems.filter((i) => !i.isRead || store.threadUnreadIds.has(i.id) || i.id === currentArticleId)
    : store.threadItems)

  // Desktop: the selected thread shows its articles as a tree below its row. With nothing selected,
  // the only unread thread is shown expanded (store.autoExpandRoot).
  const autoRoot = $derived(!nav.mobile && route.name === 'group' ? store.autoExpandRoot : null)
  const expandedRoot = $derived.by(() => {
    const root = currentRoot ?? autoRoot
    if (nav.mobile || !root || store.threadRoot !== root) return null
    const th = visibleThreads.find((x) => x.root === root)
    return th && treeItems.some((i) => i.id !== th.articleId) ? root : null
  })

  // Load the auto-expanded thread's articles (without opening one). Once the user opens another
  // thread, the automatic choice is dropped.
  $effect(() => {
    const root = autoRoot
    const gid = groupId
    if (!root || gid === null || store.threadsGroupId !== gid) return
    untrack(() => {
      if (store.threadRoot !== root) store.loadThread(gid, root).catch(() => {})
    })
  })
  $effect(() => {
    const root = currentRoot
    untrack(() => {
      if (root && store.autoExpandRoot && root !== store.autoExpandRoot) store.autoExpandRoot = null
    })
  })

  let listEl: HTMLElement | undefined = $state()

  // Read threads removed by "hide read" collapse instead of vanishing (see store.pruneReadThreads)
  const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)').matches
  const collapse = (root: string) => ({ duration: !reduceMotion && store.pruningRoots.has(root) ? 250 : 0 })

  // The tree of a thread the user just left stays (as a snapshot, the store already holds the next
  // thread's articles) for LEAVE_DELAY_MS, like the read thread's row, then collapses. If the whole
  // thread is about to be removed by "hide read", it goes together with its row instead.
  type TreeSnapshot = { root: string; items: ThreadItem[] }
  let leaving = $state<TreeSnapshot | null>(null)
  let shown: TreeSnapshot | null = null
  let leaveTimer: ReturnType<typeof setTimeout> | undefined
  let animateLeave = false
  $effect(() => {
    const root = expandedRoot
    const items = treeItems
    untrack(() => {
      if (shown && shown.root !== root) startLeaving(shown)
      shown = root ? { root, items } : null
      if (root && leaving?.root === root) {
        animateLeave = false // back in that thread: its live tree replaces the snapshot at once
        leaving = null
      }
    })
  })
  function startLeaving(s: TreeSnapshot) {
    clearTimeout(leaveTimer)
    animateLeave = false
    leaving = s
    const th = store.threads.find((x) => x.root === s.root)
    const removedWithRow = store.prefs.hideRead && th !== undefined && th.unread === 0
    // removedWithRow: the snapshot collapses as part of its row; clear it only after that animation
    // (or if the row stayed after all, e.g. "hide read" was switched off meanwhile)
    leaveTimer = setTimeout(() => {
      if (leaving?.root !== s.root) return
      animateLeave = true
      leaving = null
    }, LEAVE_DELAY_MS + (removedWithRow ? 400 : 0))
  }
  onDestroy(() => clearTimeout(leaveTimer))
  const leaveCollapse = () => ({ duration: !reduceMotion && animateLeave ? 250 : 0 })

  // Keep the selected thread in view
  $effect(() => {
    if (!currentRoot || !listEl) return
    const el = listEl.querySelector(`[data-root="${CSS.escape(currentRoot)}"]`)
    el?.scrollIntoView({ block: 'nearest' })
  })

  async function markGroupRead() {
    if (!group) return
    if (await store.ask(t('Really mark all articles in "{name}" as read?', { name: group.name }))) {
      await store.markGroup(group.id)
    }
  }

  async function toggleHideRead() {
    await store.setPref('hideRead', !store.prefs.hideRead)
    if (groupId) store.loadThreads(groupId)
  }

  async function setSort(sort: 'date' | 'activity') {
    await store.setPref('threadSort', sort)
    if (groupId) store.loadThreads(groupId)
  }

  async function threadActions(th: ThreadSummary) {
    if (!groupId) return
    const choice = await store.confirm(th.subject, [
      { label: t('Cancel'), value: 'cancel' },
      { label: t('Mark thread unread'), value: 'unread' },
      { label: t('Mark thread read'), value: 'read', primary: true },
    ])
    if (choice === 'read' || choice === 'unread') await store.markThread(groupId, th.root, choice === 'read')
  }

  // Long press support for touch devices
  let pressTimer: number | undefined
  let longPressed = false
  function pointerDown(e: PointerEvent, th: ThreadSummary) {
    if (e.pointerType !== 'touch') return
    longPressed = false
    pressTimer = window.setTimeout(() => {
      longPressed = true
      navigator.vibrate?.(20)
      threadActions(th)
    }, 550)
  }
  function pointerUp() {
    clearTimeout(pressTimer)
  }

  function open(e: MouseEvent, th: ThreadSummary) {
    if (longPressed) {
      e.preventDefault()
      longPressed = false
      return
    }
    nav.openThread(th)
  }

  async function refresh() {
    if (groupId) await store.sync({ groupIds: [groupId], serverId: group?.serverId })
  }
</script>

<div class="list">
  <header class="bar">
    {#if !nav.wide}
      <button class="icon-btn" aria-label={t('Menu')} onclick={() => (store.drawerOpen = true)}><Icon name="menu" /></button>
    {/if}
    <div class="title grow">
      {#if group}
        <div class="name truncate" title={group.name}>{group.name}</div>
        <div class="sub">{t('{n} unread', { n: group.unread })} · {t('{n} articles', { n: group.total })}</div>
      {:else}
        <div class="name">Tincup</div>
      {/if}
    </div>
    {#if group}
      <button class="icon-btn" class:spinning={store.syncing} aria-label={t('Refresh')} title={t('Refresh')} onclick={refresh} disabled={store.syncing}><Icon name="refresh" /></button>
      <button class="icon-btn" class:active={store.prefs.hideRead} aria-pressed={store.prefs.hideRead}
        title={store.prefs.hideRead ? t('Show read') : t('Hide read')} aria-label={t('Hide read')} onclick={toggleHideRead}>
        <Icon name={store.prefs.hideRead ? 'eyeOff' : 'eye'} />
      </button>
      <Menu label={t('More')} items={[
        { label: t('Next unread'), icon: 'nextUnread', onclick: () => nav.nextUnread() },
        { label: t('Mark all read'), icon: 'doneAll', onclick: markGroupRead, disabled: group.unread === 0 },
        { label: t('Sort by thread start'), icon: 'sort', onclick: () => setSort('date'), checked: store.prefs.threadSort === 'date' },
        { label: t('Sort by latest activity'), icon: 'sort', onclick: () => setSort('activity'), checked: store.prefs.threadSort === 'activity' },
        { label: t('Search'), icon: 'search', onclick: () => router.go({ name: 'search', q: '', groupId: group.id }) },
        { label: t('Download message texts'), icon: 'download', onclick: () => store.downloadBodies({ serverId: group.serverId, groupIds: [group.id] }), disabled: store.syncing },
        { label: t('New post'), icon: 'edit', onclick: () => nav.compose() },
      ]} />
    {/if}
  </header>

  <div class="scroll" bind:this={listEl}>
    {#if !groupId}
      <div class="empty">
        {#if store.groups.length === 0 && store.servers.length > 0}
          <a href={'#/subscribe/' + store.servers[0].id}>{t('No newsgroups found. Subscribe now!')}</a>
        {:else}
          {t('Select a newsgroup')}
        {/if}
      </div>
    {:else if store.threadsError}
      <div class="empty error-text">{store.threadsError}<button class="btn" onclick={() => groupId && store.loadThreads(groupId)}>{t('Retry')}</button></div>
    {:else if visibleThreads.length === 0 && store.threadsLoading}
      <div class="empty"><div class="spinner"></div></div>
    {:else if visibleThreads.length === 0}
      <div class="empty">
        {store.prefs.hideRead ? t('No unread items available.') : t('No articles found.')}
        {#if store.syncing}<div class="spinner"></div>{/if}
      </div>
    {:else}
      <ul>
        {#each visibleThreads as th (th.root)}
          {@const selected = th.root === currentRoot}
          {@const expanded = th.root === expandedRoot}
          <li data-root={th.root} class:selected out:slide={collapse(th.root)}>
            <a class="row" class:unread={th.unread > 0} class:root-unread={!th.isRead} class:current={th.articleId === currentArticleId}
              href={nav.mobile && th.total > 1 ? `#/g/${groupId}/t/${encodeURIComponent(th.root)}` : `#/g/${groupId}/a/${th.articleId}`}
              onclick={(e) => { e.preventDefault(); open(e, th) }}
              oncontextmenu={(e) => { e.preventDefault(); threadActions(th) }}
              onpointerdown={(e) => pointerDown(e, th)} onpointerup={pointerUp} onpointercancel={pointerUp} onpointermove={pointerUp}>
              <span class="indicator" aria-hidden="true"></span>
              <div class="content">
                <div class="line1">
                  <span class="subject truncate">{th.subject || '(no subject)'}</span>
                  <span class="date">{shortDate(store.prefs.threadSort === 'activity' ? th.lastDate : th.date)}</span>
                </div>
                <div class="line2">
                  <span class="from truncate">{th.fromName}</span>
                  {#if th.total > 1}
                    <span class="count" title={t('{n} articles', { n: th.total })}><Icon name="forum" size={14} />{th.total}</span>
                  {/if}
                  {#if th.unread > 0 && th.total > 1}
                    <span class="badge">{unreadBadge(th.unread)}</span>
                  {/if}
                </div>
              </div>
            </a>
            {#if expanded}
              <ThreadTree items={treeItems} groupId={groupId} currentId={currentArticleId} skipId={th.articleId} compact />
            {:else if leaving?.root === th.root}
              <div out:slide={leaveCollapse()}>
                <ThreadTree items={leaving.items} groupId={groupId} currentId={null} skipId={th.articleId} compact />
              </div>
            {/if}
          </li>
        {/each}
      </ul>
      {#if visibleThreads.length < store.threadsTotal}
        <div class="more">
          <button class="btn" disabled={store.threadsLoading} onclick={() => groupId && store.loadThreads(groupId, false)}>
            {store.threadsLoading ? t('Loading…') : t('Load more')}
          </button>
        </div>
      {/if}
    {/if}
  </div>

  {#if group && nav.mobile}
    <button class="fab" aria-label={t('New post')} onclick={() => nav.compose()}><Icon name="edit" /></button>
  {/if}
</div>

<style>
  .list { display: flex; flex-direction: column; height: 100%; position: relative; }
  .bar {
    display: flex;
    align-items: center;
    gap: 2px;
    min-height: var(--topbar-h);
    padding: calc(4px + var(--safe-top)) 6px 4px 8px;
    border-bottom: 1px solid var(--border);
    background: var(--surface);
  }
  .title { padding: 0 6px; min-width: 0; }
  .name { font-weight: 700; font-size: 1.02rem; }
  .sub { font-size: .76rem; color: var(--text-3); }
  .spinning :global(svg) { animation: spin 1s linear infinite; }

  .scroll { flex: 1; overflow-y: auto; overscroll-behavior: contain; }
  ul { list-style: none; margin: 0; padding: 0; }
  li { border-bottom: 1px solid var(--border); }
  li.selected { background: var(--surface-2); }
  .row {
    display: flex;
    gap: 10px;
    padding: 10px 12px 10px 0;
    color: var(--text-2);
    text-decoration: none;
    -webkit-user-select: none;
    user-select: none;
    -webkit-touch-callout: none;
  }
  .row:hover { background: var(--hover); }
  .row.current { background: var(--selected); }
  .indicator { width: 4px; flex: none; border-radius: 0 3px 3px 0; }
  .row.unread .indicator { background: var(--unread); opacity: .45; }
  .row.root-unread .indicator { opacity: 1; }
  .content { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; }
  .line1, .line2 { display: flex; align-items: center; gap: 8px; min-width: 0; }
  .subject { flex: 1; color: var(--text); }
  .row.root-unread .subject { font-weight: 650; }
  .row.unread:not(.root-unread) .subject { font-weight: 550; }
  .date { flex: none; font-size: .78rem; color: var(--text-3); font-variant-numeric: tabular-nums; }
  .from { flex: 1; font-size: .85rem; }
  .count { display: inline-flex; align-items: center; gap: 3px; font-size: .78rem; color: var(--text-3); }
  .more { display: flex; justify-content: center; padding: 14px; }

  .fab {
    position: absolute;
    right: 18px;
    bottom: calc(18px + var(--safe-bottom));
    width: 56px;
    height: 56px;
    border-radius: 16px;
    border: none;
    background: var(--accent);
    color: var(--accent-text);
    box-shadow: var(--shadow-lg);
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
  }
</style>
