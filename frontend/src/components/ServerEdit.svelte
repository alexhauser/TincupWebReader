<script lang="ts">
  import { onMount } from 'svelte'
  import { api } from '../lib/api'
  import { store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { t, tServer } from '../lib/i18n'
  import type { Security, Server } from '../lib/types'
  import Icon from './Icon.svelte'
  import PageHeader from './PageHeader.svelte'

  let { id }: { id: number | 'new' } = $props()

  const COLORS = ['#F44336', '#3F51B5', '#43A047', '#F4511E', '#546E7A', '#1E88E5', '#E91E63']
  const INTERVALS: [number, string][] = [[15, '15 minutes'], [30, '30 minutes'], [60, '1 hour'], [120, '2 hours'], [240, '4 hours'], [480, '8 hours'], [1440, '1 day']]

  const isNew = $derived(id === 'new')
  let existing = $state<Server | null>(null)

  let name = $state('')
  let host = $state('')
  let port = $state(119)
  let portTouched = $state(false)
  let security = $state<Security>('tls')
  let trustAllCerts = $state(false)
  let useAuth = $state(false)
  let username = $state('')
  let password = $state('')
  let fromName = $state(store.user?.displayName ?? '')
  let fromEmail = $state('')
  let signature = $state('-- \nSent with Tincup Web Reader')
  let color = $state(COLORS[1])
  let maxArticles = $state(500)
  let syncEnabled = $state(true)
  let syncInterval = $state(60)
  let downloadBodies = $state(false)

  let busy = $state(false)
  let testing = $state(false)
  let testResult = $state<{ ok: boolean; error?: string; postingAllowed?: boolean } | null>(null)
  let error = $state<string | null>(null)

  onMount(() => {
    if (id === 'new') {
      port = 563
      color = COLORS[store.servers.length % COLORS.length]
      return
    }
    const s = store.server(id)
    if (!s) {
      router.go({ name: 'servers' }, true)
      return
    }
    existing = s
    name = s.name
    host = s.host
    port = s.port
    portTouched = true
    security = s.security
    trustAllCerts = s.trustAllCerts
    useAuth = !!s.username
    username = s.username ?? ''
    fromName = s.fromName
    fromEmail = s.fromEmail
    signature = s.signature ?? ''
    color = s.color
    maxArticles = s.maxArticles
    syncEnabled = s.syncEnabled
    syncInterval = s.syncInterval
    downloadBodies = s.downloadBodies
  })

  function onSecurityChange() {
    if (!portTouched) port = security === 'tls' ? 563 : 119
  }

  function payload() {
    return {
      id: existing?.id,
      name, host: host.trim(), port, security, trustAllCerts,
      username: useAuth ? username : '',
      password: useAuth ? (password === '' ? (existing ? null : '') : password) : '',
      fromName, fromEmail, signature, color, maxArticles, syncEnabled, syncInterval, downloadBodies,
    }
  }

  async function test() {
    testing = true
    testResult = null
    try {
      testResult = await api.post('servers/test', payload())
    } catch (e) {
      testResult = { ok: false, error: (e as Error).message }
    } finally {
      testing = false
    }
    return testResult
  }

  async function save(e: SubmitEvent) {
    e.preventDefault()
    busy = true
    error = null
    try {
      const result = await test()
      if (!result?.ok && !(await store.ask(t('The connection test failed. Save anyway?')))) return
      const data = payload()
      const saved = existing
        ? await api.put<Server>(`servers/${existing.id}`, data)
        : await api.post<Server>('servers', data)
      await store.loadAll()
      store.toast(t('Saved.'))
      if (!existing) router.go({ name: 'subscribe', serverId: saved.id }, true)
      else router.back({ name: 'servers' })
    } catch (err) {
      error = (err as Error).message
    } finally {
      busy = false
    }
  }

  async function remove() {
    if (!existing) return
    if (!(await store.ask(t('Really delete the server "{name}"?', { name: existing.name })))) return
    try {
      await api.del(`servers/${existing.id}`)
      await store.loadAll()
      router.back({ name: 'servers' })
    } catch (e) {
      store.toast((e as Error).message, 'error')
    }
  }
</script>

<div class="page-wrap">
  <PageHeader title={isNew ? t('Add server') : t('Edit server')} back={() => router.back({ name: 'servers' })}>
    {#snippet actions()}
      {#if existing}
        <button class="icon-btn" title={t('Delete server')} aria-label={t('Delete server')} onclick={remove}><Icon name="delete" /></button>
      {/if}
    {/snippet}
  </PageHeader>

  <div class="page">
    <form class="page-inner" onsubmit={save}>
      <section class="section card">
        <h2>{t('Server settings')}</h2>
        <div class="field">
          <label for="host">{t('Host name or IP')}</label>
          <input id="host" class="input" bind:value={host} required placeholder="news.example.com" autocapitalize="off" spellcheck="false" />
        </div>
        <div class="grid2">
          <div class="field">
            <label for="sec">{t('Connection security')}</label>
            <select id="sec" class="select" bind:value={security} onchange={onSecurityChange}>
              <option value="tls">{t('TLS (usually port 563)')}</option>
              <option value="starttls">{t('STARTTLS (usually port 119)')}</option>
              <option value="none">{t('None (plain text)')}</option>
            </select>
          </div>
          <div class="field">
            <label for="port">{t('Port')}</label>
            <input id="port" class="input" type="number" min="1" max="65535" bind:value={port} oninput={() => (portTouched = true)} required />
          </div>
        </div>
        {#if security !== 'none'}
          <label class="check"><input type="checkbox" bind:checked={trustAllCerts} /> {t('Trust all certificates')}</label>
        {/if}
        <div class="field">
          <label for="name">{t('Server name')}</label>
          <input id="name" class="input" bind:value={name} placeholder={host} />
        </div>
        <div class="field">
          <span class="label">{t('Color')}</span>
          <div class="colors">
            {#each COLORS as c}
              <button type="button" class="swatch" class:sel={c.toLowerCase() === color.toLowerCase()} style:background={c} aria-label={c} onclick={() => (color = c)}>
                {#if c.toLowerCase() === color.toLowerCase()}<Icon name="check" size={18} />{/if}
              </button>
            {/each}
          </div>
        </div>
      </section>

      <section class="section card">
        <h2>{t('Authentication')}</h2>
        <p class="hint">{t('Some news servers require authentication to read or post articles.')}</p>
        <label class="check"><input type="checkbox" bind:checked={useAuth} /> {t('Authentication')}</label>
        {#if useAuth}
          <div class="grid2">
            <div class="field">
              <label for="user">{t('Username')}</label>
              <input id="user" class="input" bind:value={username} autocomplete="off" autocapitalize="off" spellcheck="false" />
            </div>
            <div class="field">
              <label for="pass">{t('Password')}</label>
              <input id="pass" class="input" type="password" bind:value={password} autocomplete="new-password"
                placeholder={existing?.hasPassword ? '••••••••' : ''} />
              {#if existing?.hasPassword}<span class="hint">{t('Leave empty to keep the current password')}</span>{/if}
            </div>
          </div>
        {/if}
      </section>

      <section class="section card">
        <h2>{t('Identification')}</h2>
        <div class="grid2">
          <div class="field">
            <label for="fname">{t('Your name (for new posts)')}</label>
            <input id="fname" class="input" bind:value={fromName} autocomplete="name" />
          </div>
          <div class="field">
            <label for="femail">{t('Your email address (for new posts)')}</label>
            <input id="femail" class="input" type="email" bind:value={fromEmail} autocomplete="email" />
          </div>
        </div>
        <div class="field">
          <label for="sig">{t('Signature')}</label>
          <textarea id="sig" class="textarea mono" rows="3" bind:value={signature}></textarea>
        </div>
      </section>

      <section class="section card">
        <h2>{t('Synchronization')}</h2>
        <label class="check"><input type="checkbox" bind:checked={syncEnabled} /> {t('Fetch new articles for subscribed newsgroups in the background')}</label>
        <div class="grid2">
          <div class="field">
            <label for="interval">{t('Sync interval')}</label>
            <select id="interval" class="select" bind:value={syncInterval} disabled={!syncEnabled}>
              {#each INTERVALS as [v, label]}<option value={v}>{t(label)}</option>{/each}
            </select>
          </div>
          <div class="field">
            <label for="max">{t('Max. number of articles for the first download')}</label>
            <input id="max" class="input" type="number" min="0" max="100000" bind:value={maxArticles} />
            <span class="hint">{t('0 = unlimited')}</span>
          </div>
        </div>
        <label class="check"><input type="checkbox" bind:checked={downloadBodies} disabled={!syncEnabled} /> {t('Also download message texts in the background')}</label>
        <div class="hint">{t('Makes articles open without delay and lets the full-text search find them. Very large articles (binaries) are skipped.')}</div>
      </section>

      {#if testResult}
        <p class:error-text={!testResult.ok} class="test-result">
          {testResult.ok ? t('Connection successful.') : t('Connection failed: {error}', { error: tServer(testResult.error ?? '') })}
          {#if testResult.ok && testResult.postingAllowed === false} · {t('Posting not allowed on this server')}{/if}
        </p>
      {/if}
      {#if error}<p class="error-text">{error}</p>{/if}

      <div class="actions">
        <button type="button" class="btn" onclick={test} disabled={testing || !host}>{testing ? t('Loading…') : t('Test connection')}</button>
        <button class="btn primary" disabled={busy}>{t('Save')}</button>
      </div>
    </form>
  </div>
</div>

<style>
  .page-wrap { display: flex; flex-direction: column; height: 100%; }
  .page { flex: 1; }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 0 14px; }
  @media (max-width: 600px) { .grid2 { grid-template-columns: 1fr; } }
  .section h2 { margin-bottom: 14px; }
  .section .hint { margin: -6px 0 12px; }
  .colors { display: flex; gap: 10px; flex-wrap: wrap; }
  .swatch {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    border: 2px solid transparent;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
  }
  .swatch.sel { border-color: var(--text); }
  .mono { font-family: var(--mono); }
  .test-result { margin: 0 0 14px; }
  .actions { display: flex; gap: 10px; justify-content: flex-end; flex-wrap: wrap; }
</style>
