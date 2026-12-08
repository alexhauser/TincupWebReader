<script lang="ts">
  import { store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { t } from '../lib/i18n'
  import { relativeTime, unreadBadge } from '../lib/format'
  import type { Group, Server } from '../lib/types'
  import Icon from './Icon.svelte'
  import Menu from './Menu.svelte'

  const activeGroupId = $derived.by(() => {
    const r = router.route
    return r.name === 'group' || r.name === 'thread' || r.name === 'article' ? r.groupId : null
  })

  // "Hide read" keeps the current group listed, and on pages without one (settings, subscribe, …) the
  // last used group, so there is always a way back to the thread list even when everything is read.
  const keepGroupId = $derived(activeGroupId ?? store.prefs.activeGroupId ?? null)

  function groupsOf(server: Server): Group[] {
    return store.groups.filter((g) => g.serverId === server.id && (!store.prefs.hideRead || g.unread > 0 || g.id === keepGroupId))
  }

  function unreadOf(server: Server): number {
    return store.groups.filter((g) => g.serverId === server.id).reduce((n, g) => n + g.unread, 0)
  }

  function isCollapsed(server: Server): boolean {
    return store.prefs.collapsedServers?.includes(server.id) ?? false
  }

  function toggleCollapsed(server: Server) {
    const list = store.prefs.collapsedServers ?? []
    store.setPref('collapsedServers', isCollapsed(server) ? list.filter((id) => id !== server.id) : [...list, server.id])
  }

  async function markServerRead(server: Server) {
    if (await store.ask(t('Really mark all newsgroups on "{name}" as read?', { name: server.name }))) {
      await store.markServer(server.id)
    }
  }

  const totalUnread = $derived(store.groups.reduce((n, g) => n + g.unread, 0))
  const anyVisible = $derived(store.servers.some((s) => groupsOf(s).length > 0))
  const lastSync = $derived(Math.max(0, ...store.servers.map((s) => s.lastSyncAt ?? 0)))
  const activeServerId = $derived(store.group(activeGroupId)?.serverId ?? store.prefs.activeServerId ?? store.servers[0]?.id)

  $effect(() => {
    document.title = totalUnread > 0 ? `(${totalUnread}) Tincup` : 'Tincup Web Reader'
  })
</script>

<div class="sidebar-inner">
  <header class="head">
    <img src="./icons/icon-48.png" alt="" width="30" height="30" />
    <div class="title grow">
      <div class="app">Tincup</div>
      <div class="status truncate" title={store.syncError ?? ''}>
        {#if store.syncing}
          {store.syncStatus}
        {:else if store.syncStatus}
          {store.syncStatus}
        {:else if lastSync}
          {t('Last sync: {time}', { time: relativeTime(lastSync) })}
        {/if}
      </div>
    </div>
    {#if store.downloadingBodies}
      <button class="icon-btn" title={t('Stop download')} aria-label={t('Stop download')} onclick={() => store.cancelBodies()}>
        <Icon name="close" />
      </button>
    {/if}
    <button class="icon-btn" class:spinning={store.syncing} title={t('Refresh') + ' (Shift+R)'} aria-label={t('Refresh')} onclick={() => store.sync()} disabled={store.syncing}>
      <Icon name="sync" />
    </button>
    <button class="icon-btn" class:active={store.prefs.hideRead} title={store.prefs.hideRead ? t('Show read') : t('Hide read')}
      aria-label={t('Hide read')} aria-pressed={store.prefs.hideRead}
      onclick={async () => { await store.setPref('hideRead', !store.prefs.hideRead); if (store.threadsGroupId) store.loadThreads(store.threadsGroupId) }}>
      <Icon name={store.prefs.hideRead ? 'eyeOff' : 'eye'} />
    </button>
  </header>

  <nav class="groups">
    {#if store.servers.length === 0}
      <div class="empty">
        <p>{t('Pretty empty in here, isn\'t it?')}<br />{t('Time to add your first server!')}</p>
        <a class="btn primary" href="#/servers/new"><Icon name="add" size={18} /> {t('Add server')}</a>
      </div>
    {/if}
    {#each store.servers as server (server.id)}
      {@const groups = groupsOf(server)}
      {@const unread = unreadOf(server)}
      <section class="server">
        <div class="server-head">
          <button class="server-toggle grow" onclick={() => toggleCollapsed(server)} aria-expanded={!isCollapsed(server)}>
            <span class="dot" style:background={server.color}></span>
            <span class="server-name truncate">{server.name}</span>
            {#if isCollapsed(server) && unread > 0}<span class="badge">{unreadBadge(unread)}</span>{/if}
            <Icon name={isCollapsed(server) ? 'expandMore' : 'expandLess'} size={18} />
          </button>
          <Menu label={t('More')} items={[
            { label: t('Subscribe'), icon: 'subscribe', onclick: () => router.go({ name: 'subscribe', serverId: server.id }) },
            { label: t('Mark all read'), icon: 'doneAll', onclick: () => markServerRead(server), disabled: unread === 0 },
            { label: t('Refresh'), icon: 'sync', onclick: () => store.sync({ serverId: server.id }) },
            { label: t('Download message texts'), icon: 'download', onclick: () => store.downloadBodies({ serverId: server.id }), disabled: store.syncing },
            { label: t('Edit server'), icon: 'edit', onclick: () => router.go({ name: 'server', id: server.id }) },
          ]} />
        </div>
        {#if server.lastSyncError}
          <div class="server-error" title={server.lastSyncError}>{t('Sync failed: {error}', { error: server.lastSyncError })}</div>
        {/if}
        {#if !isCollapsed(server)}
          <ul>
            {#each groups as g (g.id)}
              <li>
                <a class="group" class:active={g.id === activeGroupId} class:has-unread={g.unread > 0}
                  href={'#/g/' + g.id} title={g.description ?? g.name}>
                  <span class="group-name truncate">{g.name}</span>
                  {#if g.unread > 0}<span class="badge" aria-label={t('Number of unread items')}>{unreadBadge(g.unread)}</span>{/if}
                </a>
              </li>
            {/each}
            {#if groups.length === 0 && store.groupsLoaded}
              <li class="none">
                {#if store.prefs.hideRead && store.groups.some((g) => g.serverId === server.id)}
                  {t('No unread items available.')}
                {:else}
                  <a href={'#/subscribe/' + server.id}>{t('No newsgroups found. Subscribe now!')}</a>
                {/if}
              </li>
            {/if}
          </ul>
        {/if}
      </section>
    {/each}
    {#if store.prefs.hideRead && !anyVisible && store.servers.length > 0 && store.servers.every(isCollapsed)}
      <p class="none">{t('No unread items available.')}</p>
    {/if}
  </nav>

  <footer class="foot">
    <a class="nav-item" href="#/search"><Icon name="search" size={20} /> {t('Search')}</a>
    {#if activeServerId}
      <a class="nav-item" href={'#/subscribe/' + activeServerId}><Icon name="subscribe" size={20} /> {t('Subscribe')}</a>
    {/if}
    <a class="nav-item" href="#/servers"><Icon name="server" size={20} /> {t('Manage servers')}</a>
    <a class="nav-item" href="#/settings"><Icon name="settings" size={20} /> {t('Settings')}</a>
    <button class="nav-item" onclick={() => store.logout()}><Icon name="logout" size={20} /> {t('Log out')}</button>
  </footer>
</div>

<style>
  .sidebar-inner { display: flex; flex-direction: column; height: 100%; }
  .head {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: calc(10px + var(--safe-top)) 8px 10px 14px;
    border-bottom: 1px solid var(--border);
  }
  .head img { border-radius: 7px; }
  .app { font-weight: 750; font-size: 1.05rem; }
  .status { font-size: .75rem; color: var(--text-3); min-height: 1em; }
  .spinning :global(svg) { animation: spin 1s linear infinite; }

  .groups { flex: 1; overflow-y: auto; padding: 6px 0 12px; }
  .server { margin-top: 4px; }
  .server-head { display: flex; align-items: center; padding-right: 4px; }
  .server-toggle {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    padding: 8px 6px 8px 14px;
    border: none;
    background: none;
    color: var(--text-2);
    font-size: .78rem;
    font-weight: 700;
    letter-spacing: .04em;
    text-transform: uppercase;
    cursor: pointer;
    text-align: left;
  }
  .server-name { flex: 1; min-width: 0; }
  .dot { width: 10px; height: 10px; border-radius: 50%; flex: none; }
  .server-error {
    margin: 0 12px 6px 32px;
    font-size: .75rem;
    color: var(--danger);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  ul { list-style: none; margin: 0; padding: 0 8px; }
  .group {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 10px 7px 24px;
    border-radius: var(--radius-sm);
    color: var(--text-2);
    text-decoration: none;
    font-size: .93rem;
  }
  .group:hover { background: var(--hover); }
  .group.has-unread { color: var(--text); font-weight: 600; }
  .group.active { background: var(--selected); color: var(--accent); }
  .group-name { flex: 1; }
  .none { padding: 6px 12px 6px 24px; font-size: .85rem; color: var(--text-3); list-style: none; margin: 0; }
  .empty { padding: 30px 16px; text-align: center; color: var(--text-3); }

  .foot {
    border-top: 1px solid var(--border);
    padding: 6px 8px calc(8px + var(--safe-bottom));
    display: flex;
    flex-direction: column;
  }
  .nav-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 8px 10px;
    border: none;
    border-radius: var(--radius-sm);
    background: none;
    color: var(--text-2);
    text-decoration: none;
    font-size: .92rem;
    cursor: pointer;
    text-align: left;
  }
  .nav-item:hover { background: var(--hover); color: var(--text); }
</style>
