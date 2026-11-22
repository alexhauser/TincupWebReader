<script lang="ts">
  import { onMount } from 'svelte'
  import { api } from '../lib/api'
  import { store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { t } from '../lib/i18n'
  import { shortDate } from '../lib/format'
  import type { SearchResult } from '../lib/types'
  import PageHeader from './PageHeader.svelte'

  let { q, groupId }: { q: string; groupId?: number } = $props()

  let query = $state('')
  let scope = $state<number[]>([])
  let bodies = $state(false)
  let results = $state<SearchResult[] | null>(null)
  let loading = $state(false)
  let error = $state<string | null>(null)
  let input: HTMLInputElement | undefined = $state()

  onMount(() => {
    query = q
    scope = groupId ? [groupId] : []
    input?.focus()
    if (q) run()
  })

  async function run(e?: SubmitEvent) {
    e?.preventDefault()
    if (query.trim().length < 2) return
    loading = true
    error = null
    router.go({ name: 'search', q: query, groupId: scope.length === 1 ? scope[0] : undefined }, true)
    try {
      results = await api.get<SearchResult[]>('search', { q: query, groups: scope.join(','), bodies })
    } catch (err) {
      error = (err as Error).message
    } finally {
      loading = false
    }
  }

  function toggleGroup(id: number) {
    scope = scope.includes(id) ? scope.filter((x) => x !== id) : [...scope, id]
  }

  function highlight(text: string): { text: string; hit: boolean }[] {
    const term = query.trim()
    if (!term) return [{ text, hit: false }]
    const out: { text: string; hit: boolean }[] = []
    const lower = text.toLowerCase()
    const lt = term.toLowerCase()
    let i = 0
    for (;;) {
      const j = lower.indexOf(lt, i)
      if (j < 0) break
      if (j > i) out.push({ text: text.substring(i, j), hit: false })
      out.push({ text: text.substring(j, j + term.length), hit: true })
      i = j + term.length
    }
    if (i < text.length) out.push({ text: text.substring(i), hit: false })
    return out
  }
</script>

<div class="page-wrap">
  <PageHeader title={t('Search')} />
  <div class="page">
    <div class="page-inner">
      <form class="search" onsubmit={run}>
        <input class="input grow" type="search" bind:this={input} bind:value={query} placeholder={t('Enter search term…')} />
        <button class="btn primary" disabled={loading || query.trim().length < 2}>{t('Search')}</button>
      </form>
      <div class="scope">
        <span class="label">{t('Search in:')}</span>
        <button class="chip" class:on={scope.length === 0} onclick={() => (scope = [])}>{t('All groups')}</button>
        {#each store.groups as g (g.id)}
          <button class="chip" class:on={scope.includes(g.id)} onclick={() => toggleGroup(g.id)}>{g.name}</button>
        {/each}
      </div>
      <div class="row modes">
        <label class="check"><input type="radio" name="mode" checked={!bodies} onchange={() => (bodies = false)} /> {t('Subject + author only')}</label>
        <label class="check"><input type="radio" name="mode" checked={bodies} onchange={() => (bodies = true)} /> {t('Subject + message text')}</label>
      </div>
      {#if bodies}<p class="hint">{t('Only downloaded message texts are searched.')}</p>{/if}

      {#if loading}
        <div class="empty"><div class="spinner"></div></div>
      {:else if error}
        <p class="error-text">{error}</p>
      {:else if results}
        <p class="muted">{t('{n} results found.', { n: results.length })}</p>
        <ul class="results">
          {#each results as r (r.id + ':' + r.groupId)}
            <li>
              <a href={`#/g/${r.groupId}/a/${r.id}`} class:unread={!r.isRead}>
                <div class="line1">
                  <span class="subject grow truncate">{#each highlight(r.subject) as p}{#if p.hit}<mark>{p.text}</mark>{:else}{p.text}{/if}{/each}</span>
                  <span class="date">{shortDate(r.date)}</span>
                </div>
                <div class="line2 muted"><span class="truncate">{r.fromName}</span> · <span class="truncate">{r.groupName}</span></div>
                {#if r.snippet}
                  <div class="snippet">{#each highlight(r.snippet) as p}{#if p.hit}<mark>{p.text}</mark>{:else}{p.text}{/if}{/each}</div>
                {/if}
              </a>
            </li>
          {/each}
        </ul>
      {/if}
    </div>
  </div>
</div>

<style>
  .page-wrap { display: flex; flex-direction: column; height: 100%; }
  .page { flex: 1; }
  .search { display: flex; gap: 8px; margin-bottom: 14px; }
  .scope { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 12px; }
  .chip {
    border: 1px solid var(--border);
    background: var(--surface);
    border-radius: 14px;
    padding: 3px 11px;
    font-size: .85rem;
    cursor: pointer;
  }
  .chip.on { background: var(--accent-soft); border-color: var(--accent); }
  .modes { gap: 18px; }
  .results { list-style: none; margin: 0; padding: 0; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
  .results li + li { border-top: 1px solid var(--border); }
  .results a { display: block; padding: 10px 14px; color: inherit; text-decoration: none; }
  .results a:hover { background: var(--hover); }
  .results a.unread .subject { font-weight: 650; }
  .line1, .line2 { display: flex; gap: 8px; align-items: center; min-width: 0; }
  .line2 { font-size: .83rem; }
  .date { font-size: .78rem; color: var(--text-3); flex: none; }
  .snippet { font-size: .85rem; color: var(--text-2); margin-top: 4px; }
  mark { background: var(--accent-soft); color: inherit; border-radius: 3px; padding: 0 1px; }
</style>
