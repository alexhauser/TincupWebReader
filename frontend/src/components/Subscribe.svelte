<script lang="ts">
  import { onMount } from 'svelte'
  import { api } from '../lib/api'
  import { store } from '../lib/store.svelte'
  import { nav } from '../lib/nav.svelte'
  import { t } from '../lib/i18n'
  import type { AvailableGroup } from '../lib/types'
  import Icon from './Icon.svelte'
  import PageHeader from './PageHeader.svelte'

  let { serverId }: { serverId: number } = $props()

  const server = $derived(store.server(serverId))
  let filter = $state('')
  let groups = $state<AvailableGroup[]>([])
  let total = $state(0)
  let loading = $state(false)
  let listing = $state(false)
  let saving = $state(false)
  let changes = $state<Record<string, boolean>>({})
  let addName = $state('')
  let error = $state<string | null>(null)
  const PAGE = 200

  const changeCount = $derived(Object.keys(changes).length)

  onMount(async () => {
    if (!server) await store.loadServers()
    if (!store.server(serverId)?.groupsListedAt) {
      await refreshList()
    } else {
      await load(true)
    }
  })

  let filterTimer: number | undefined
  function onFilter() {
    clearTimeout(filterTimer)
    filterTimer = window.setTimeout(() => load(true), 250)
  }

  async function load(reset: boolean) {
    loading = true
    error = null
    try {
      const res = await api.get<{ total: number; groups: AvailableGroup[] }>(`servers/${serverId}/groups`, {
        filter, limit: PAGE, offset: reset ? 0 : groups.length,
      })
      groups = reset ? res.groups : [...groups, ...res.groups]
      total = res.total
    } catch (e) {
      error = (e as Error).message
    } finally {
      loading = false
    }
  }

  async function refreshList() {
    listing = true
    error = null
    try {
      await api.post(`servers/${serverId}/groups/refresh`)
      await store.loadServers()
      await load(true)
    } catch (e) {
      error = (e as Error).message
    } finally {
      listing = false
    }
  }

  function isChecked(g: AvailableGroup): boolean {
    return changes[g.name] ?? g.subscribed
  }

  function toggle(g: AvailableGroup) {
    const next = !isChecked(g)
    const copy = { ...changes }
    if (next === g.subscribed) delete copy[g.name]
    else copy[g.name] = next
    changes = copy
  }

  async function save() {
    saving = true
    try {
      await api.put(`servers/${serverId}/subscriptions`, { changes })
      changes = {}
      await store.loadGroups()
      store.toast(t('Subscriptions saved.'))
      await load(true)
      // Fetch articles of the newly subscribed groups right away
      store.sync({ serverId })
    } catch (e) {
      store.toast((e as Error).message, 'error')
    } finally {
      saving = false
    }
  }

  async function addByName(e: SubmitEvent) {
    e.preventDefault()
    if (!addName.trim()) return
    try {
      await api.post(`servers/${serverId}/groups/add`, { name: addName.trim() })
      addName = ''
      await store.loadGroups()
      await load(true)
      store.toast(t('Subscriptions saved.'))
      store.sync({ serverId })
    } catch (err) {
      store.toast((err as Error).message, 'error')
    }
  }
</script>

<div class="page-wrap">
  <PageHeader title={t('Subscribe') + (server ? ' · ' + server.name : '')} back={nav.wide ? undefined : () => nav.up()}>
    {#snippet actions()}
      <button class="icon-btn" title={t('Reload group list from server')} aria-label={t('Reload group list from server')} onclick={refreshList} disabled={listing}><Icon name="refresh" /></button>
      <button class="btn primary" onclick={save} disabled={saving || changeCount === 0}><Icon name="check" size={18} /> {t('Save')}{changeCount ? ` (${changeCount})` : ''}</button>
    {/snippet}
  </PageHeader>

  <div class="filter-row">
    <Icon name="search" size={20} />
    <input class="grow plain" placeholder={t('Filter newsgroups…')} bind:value={filter} oninput={onFilter} autocapitalize="off" spellcheck="false" />
    <span class="muted count">{t('{n} newsgroups', { n: total })}</span>
  </div>

  <div class="scroll">
    {#if listing}
      <div class="empty"><div class="spinner"></div><p>{t('Loading the group list from the server. This can take a while on large servers…')}</p></div>
    {:else}
      {#if error}<p class="error-text pad">{error}</p>{/if}
      <ul>
        {#each groups as g (g.id)}
          <li>
            <label class="item" class:changed={g.name in changes}>
              <input type="checkbox" checked={isChecked(g)} onchange={() => toggle(g)} />
              <div class="grow info">
                <div class="name">{g.name}{#if g.moderated}<span class="tag">{t('moderated')}</span>{/if}</div>
                {#if g.description}<div class="desc truncate">{g.description}</div>{/if}
              </div>
              {#if g.estimatedCount > 0}<span class="muted num">{g.estimatedCount.toLocaleString()}</span>{/if}
            </label>
          </li>
        {/each}
      </ul>
      {#if loading}
        <div class="empty"><div class="spinner"></div></div>
      {:else if groups.length < total}
        <div class="more"><button class="btn" onclick={() => load(false)}>{t('Load more')}</button></div>
      {/if}
      <form class="add" onsubmit={addByName}>
        <label for="addname" class="label">{t('Add newsgroup by name')}</label>
        <div class="row">
          <input id="addname" class="input grow" bind:value={addName} placeholder="comp.lang.php" autocapitalize="off" spellcheck="false" />
          <button class="btn">{t('Add')}</button>
        </div>
        <p class="hint">{t('Unsubscribing removes all cached articles of the group.')}</p>
      </form>
    {/if}
  </div>
</div>

<style>
  .page-wrap { display: flex; flex-direction: column; height: 100%; background: var(--surface); }
  .filter-row {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 16px;
    border-bottom: 1px solid var(--border);
    color: var(--text-3);
  }
  .plain { border: none; outline: none; background: transparent; padding: 10px 0; color: var(--text); }
  .count { font-size: .8rem; white-space: nowrap; }
  .scroll { flex: 1; overflow-y: auto; }
  ul { list-style: none; margin: 0; padding: 0; }
  .item {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 10px 16px;
    border-bottom: 1px solid var(--border);
    cursor: pointer;
  }
  .item:hover { background: var(--hover); }
  .item.changed { background: var(--accent-soft); }
  .item input { width: 18px; height: 18px; accent-color: var(--accent); flex: none; }
  .info { min-width: 0; }
  .name { font-weight: 550; overflow-wrap: anywhere; }
  .tag { margin-left: 8px; font-size: .72rem; color: var(--text-3); border: 1px solid var(--border); border-radius: 4px; padding: 0 4px; }
  .desc { font-size: .82rem; color: var(--text-3); }
  .num { font-size: .78rem; font-variant-numeric: tabular-nums; }
  .more { display: flex; justify-content: center; padding: 14px; }
  .add { padding: 20px 16px 40px; max-width: 560px; }
  .add .row { margin: 6px 0; flex-wrap: nowrap; }
  .pad { padding: 12px 16px; }
</style>
