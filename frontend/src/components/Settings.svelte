<script lang="ts">
  import { onMount } from 'svelte'
  import QRCode from 'qrcode'
  import { api } from '../lib/api'
  import { store } from '../lib/store.svelte'
  import { t } from '../lib/i18n'
  import { relativeTime, shortDate } from '../lib/format'
  import Icon from './Icon.svelte'
  import PageHeader from './PageHeader.svelte'

  interface SessionRow { id: number; userAgent: string; ip: string; createdAt: number; lastSeen: number; current: boolean }
  type TokenScope = 'full' | 'mcp'
  interface TokenRow { id: number; name: string; createdAt: number; lastUsed: number | null; scope: TokenScope }
  interface UserRow { id: number; email: string; displayName: string; isAdmin: boolean; disabled: boolean; totp: boolean; createdAt: number }
  interface InviteRow { id: number; email: string | null; note: string; createdAt: number; expiresAt: number; usedAt: number | null }

  // Account
  let displayName = $state(store.user?.displayName ?? '')
  let currentPw = $state('')
  let newPw = $state('')
  let newPw2 = $state('')
  let pwError = $state<string | null>(null)

  // TOTP
  let totpSetup = $state<{ secret: string; uri: string; qr: string } | null>(null)
  let totpCode = $state('')
  let totpError = $state<string | null>(null)
  let recoveryCodes = $state<string[] | null>(null)
  let disablePw = $state('')
  let showDisable = $state(false)

  // Sessions & tokens
  let sessions = $state<SessionRow[]>([])
  let tokens = $state<TokenRow[]>([])
  let tokenName = $state('')
  let tokenScope = $state<TokenScope>('full')
  let newToken = $state<{ token: string; scope: TokenScope } | null>(null)
  const mcpUrl = new URL('./api/mcp', document.baseURI).href
  const mcpCommand = (token: string) => `claude mcp add --transport http tincup ${mcpUrl} --header "Authorization: Bearer ${token}"`

  // Admin
  let users = $state<UserRow[]>([])
  let invites = $state<InviteRow[]>([])
  let inviteEmail = $state('')
  let inviteNote = $state('')
  let inviteUrl = $state<string | null>(null)

  let installPrompt: any = $state(null)

  onMount(() => {
    loadSessions()
    loadTokens()
    if (store.user?.isAdmin) loadAdmin()
    const handler = (e: Event) => {
      e.preventDefault()
      installPrompt = e
    }
    window.addEventListener('beforeinstallprompt', handler)
    return () => window.removeEventListener('beforeinstallprompt', handler)
  })

  async function loadSessions() {
    sessions = await api.get<SessionRow[]>('me/sessions')
  }
  async function loadTokens() {
    tokens = await api.get<TokenRow[]>('me/tokens')
  }
  async function loadAdmin() {
    ;[users, invites] = await Promise.all([api.get<UserRow[]>('admin/users'), api.get<InviteRow[]>('admin/invites')])
  }

  async function guard(fn: () => Promise<void>) {
    try {
      await fn()
    } catch (e) {
      store.toast((e as Error).message, 'error')
    }
  }

  const saveName = () => guard(async () => {
    await api.put('me', { displayName })
    await store.reloadSession()
    store.toast(t('Saved.'))
  })

  async function changePassword(e: SubmitEvent) {
    e.preventDefault()
    pwError = null
    if (newPw !== newPw2) {
      pwError = t('The passwords do not match.')
      return
    }
    try {
      await api.put('me/password', { current: currentPw, new: newPw })
      currentPw = newPw = newPw2 = ''
      store.toast(t('Password changed. All other sessions have been logged out.'))
      loadSessions()
    } catch (err) {
      pwError = (err as Error).message
    }
  }

  const beginTotp = () => guard(async () => {
    const r = await api.post<{ secret: string; uri: string }>('me/totp/begin')
    const qr = await QRCode.toDataURL(r.uri, { margin: 1, width: 220 })
    totpSetup = { ...r, qr }
    totpCode = ''
    totpError = null
  })

  async function enableTotp(e: SubmitEvent) {
    e.preventDefault()
    if (!totpSetup) return
    totpError = null
    try {
      const r = await api.post<{ recoveryCodes: string[] }>('me/totp/enable', { secret: totpSetup.secret, code: totpCode })
      recoveryCodes = r.recoveryCodes
      totpSetup = null
      await store.reloadSession()
    } catch (err) {
      totpError = (err as Error).message
    }
  }

  async function disableTotp(e: SubmitEvent) {
    e.preventDefault()
    await guard(async () => {
      await api.post('me/totp/disable', { password: disablePw })
      disablePw = ''
      showDisable = false
      recoveryCodes = null
      await store.reloadSession()
    })
  }

  const revokeSession = (id: number) => guard(async () => {
    await api.del(`me/sessions/${id}`)
    await loadSessions()
  })

  async function createToken(e: SubmitEvent) {
    e.preventDefault()
    await guard(async () => {
      const r = await api.post<{ token: string; scope: TokenScope }>('me/tokens', { name: tokenName, scope: tokenScope })
      newToken = { token: r.token, scope: r.scope }
      tokenName = ''
      await loadTokens()
    })
  }

  const deleteToken = (id: number) => guard(async () => {
    await api.del(`me/tokens/${id}`)
    await loadTokens()
  })

  async function createInvite(e: SubmitEvent) {
    e.preventDefault()
    await guard(async () => {
      const r = await api.post<{ url: string }>('admin/invites', { email: inviteEmail, note: inviteNote })
      inviteUrl = r.url
      inviteEmail = inviteNote = ''
      await loadAdmin()
    })
  }

  const deleteInvite = (id: number) => guard(async () => {
    await api.del(`admin/invites/${id}`)
    await loadAdmin()
  })

  const setUserDisabled = (u: UserRow, disabled: boolean) => guard(async () => {
    await api.put(`admin/users/${u.id}`, { disabled })
    await loadAdmin()
  })

  async function deleteUser(u: UserRow) {
    if (!(await store.ask(t('Really delete this user and all their data?') + '\n\n' + u.email))) return
    await guard(async () => {
      await api.del(`admin/users/${u.id}`)
      await loadAdmin()
    })
  }

  async function copy(text: string) {
    try {
      await navigator.clipboard.writeText(text)
      store.toast(t('Copied.'))
    } catch {
      // ignore
    }
  }

  function describeAgent(ua: string): string {
    const browser = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : /okhttp|Dalvik/i.test(ua) ? 'Android app' : 'Browser'
    const os = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Windows/.test(ua) ? 'Windows' : /Mac OS X/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : ''
    return os ? `${browser} · ${os}` : browser
  }
</script>

<div class="page-wrap">
  <PageHeader title={t('Settings')} />
  <div class="page">
    <div class="page-inner">
      <section class="section card">
        <h2>{t('Appearance')}</h2>
        <div class="grid2">
          <div class="field">
            <label for="theme">{t('Theme')}</label>
            <select id="theme" class="select" value={store.prefs.theme} onchange={(e) => store.setPref('theme', (e.target as HTMLSelectElement).value as any)}>
              <option value="system">{t('System default')}</option>
              <option value="light">{t('Light')}</option>
              <option value="dark">{t('Dark')}</option>
            </select>
          </div>
          <div class="field">
            <label for="lang">{t('Language')}</label>
            <select id="lang" class="select" value={store.prefs.language} onchange={(e) => store.setPref('language', (e.target as HTMLSelectElement).value as any)}>
              <option value="auto">{t('Automatic')}</option>
              <option value="en">English</option>
              <option value="de">Deutsch</option>
            </select>
          </div>
          <div class="field">
            <label for="size">{t('Text size')} ({store.prefs.textSize}px)</label>
            <input id="size" type="range" min="11" max="24" step="1" value={store.prefs.textSize}
              onchange={(e) => store.setPref('textSize', Number((e.target as HTMLInputElement).value))} />
          </div>
        </div>
        <label class="check"><input type="checkbox" checked={store.prefs.monoFont} onchange={() => store.setPref('monoFont', !store.prefs.monoFont)} /> {t('Fixed-width font')}</label>
      </section>

      <section class="section card">
        <h2>{t('Reading')}</h2>
        <div class="field">
          <label for="sort">{t('Thread order')}</label>
          <select id="sort" class="select" value={store.prefs.threadSort} onchange={(e) => store.setPref('threadSort', (e.target as HTMLSelectElement).value as any)}>
            <option value="date">{t('Newest thread first')}</option>
            <option value="activity">{t('Most recent activity first')}</option>
          </select>
        </div>
        <label class="check"><input type="checkbox" checked={store.prefs.hideRead} onchange={() => store.setPref('hideRead', !store.prefs.hideRead)} /> {t('Hide read')}</label>
        <label class="check"><input type="checkbox" checked={store.prefs.reflow} onchange={() => store.setPref('reflow', !store.prefs.reflow)} /> {t('Remove excess line breaks')}</label>
        <label class="check"><input type="checkbox" checked={store.prefs.preferHtml} onchange={() => store.setPref('preferHtml', !store.prefs.preferHtml)} /> {t('Prefer HTML version of messages')}</label>
        <label class="check"><input type="checkbox" checked={store.prefs.showImages} onchange={() => store.setPref('showImages', !store.prefs.showImages)} /> {t('Show image attachments inline')}</label>
      </section>

      <section class="section card">
        <h2>{t('Account')}</h2>
        <div class="field">
          <span class="label">{t('Email')}</span>
          <div>{store.user?.email}</div>
        </div>
        <div class="field">
          <label for="dname">{t('Display name')}</label>
          <div class="row nowrap">
            <input id="dname" class="input grow" bind:value={displayName} />
            <button class="btn" onclick={saveName}>{t('Save')}</button>
          </div>
        </div>
        <form onsubmit={changePassword}>
          <h3 class="sub">{t('Change password')}</h3>
          <input type="text" autocomplete="username" value={store.user?.email} hidden readonly />
          <div class="grid3">
            <div class="field"><label for="cpw">{t('Current password')}</label><input id="cpw" class="input" type="password" autocomplete="current-password" bind:value={currentPw} required /></div>
            <div class="field"><label for="npw">{t('New password')}</label><input id="npw" class="input" type="password" autocomplete="new-password" minlength="10" bind:value={newPw} required /></div>
            <div class="field"><label for="npw2">{t('Repeat password')}</label><input id="npw2" class="input" type="password" autocomplete="new-password" bind:value={newPw2} required /></div>
          </div>
          {#if pwError}<p class="error-text">{pwError}</p>{/if}
          <button class="btn">{t('Change password')}</button>
        </form>
      </section>

      <section class="section card">
        <h2>{t('Security')}</h2>
        <h3 class="sub">{t('Two-factor authentication')}</h3>
        {#if recoveryCodes}
          <div class="callout">
            <strong>{t('Recovery codes')}</strong>
            <p>{t('Store these recovery codes in a safe place. Each code can be used once if you lose access to your authenticator app.')}</p>
            <pre class="codes">{recoveryCodes.join('\n')}</pre>
            <button class="btn small" onclick={() => copy(recoveryCodes!.join('\n'))}>{t('Copy')}</button>
          </div>
        {/if}
        {#if store.user?.totpEnabled}
          <p class="ok"><Icon name="shield" size={18} /> {t('Two-factor authentication is enabled.')}</p>
          {#if showDisable}
            <form onsubmit={disableTotp} class="row nowrap">
              <input class="input grow" type="password" placeholder={t('Password')} bind:value={disablePw} required autocomplete="current-password" />
              <button class="btn danger">{t('Disable')}</button>
            </form>
            <p class="hint">{t('Enter your password to disable two-factor authentication.')}</p>
          {:else}
            <button class="btn danger" onclick={() => (showDisable = true)}>{t('Disable two-factor authentication')}</button>
          {/if}
        {:else if totpSetup}
          <p>{t('Scan this QR code with your authenticator app (e.g. Aegis, Google Authenticator, 1Password), then enter the code shown in the app.')}</p>
          <div class="totp">
            <img src={totpSetup.qr} alt="QR code" width="220" height="220" />
            <div>
              <p class="hint">{t('Or enter this key manually:')}</p>
              <code class="secret">{totpSetup.secret.match(/.{1,4}/g)?.join(' ')}</code>
              <form onsubmit={enableTotp} class="totp-form">
                <input class="input code" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" bind:value={totpCode} required />
                <button class="btn primary">{t('Verify')}</button>
              </form>
              {#if totpError}<p class="error-text">{totpError}</p>{/if}
            </div>
          </div>
        {:else}
          <p class="muted">{t('Two-factor authentication is not enabled.')}</p>
          <button class="btn primary" onclick={beginTotp}><Icon name="shield" size={18} /> {t('Enable two-factor authentication')}</button>
        {/if}

        <h3 class="sub">{t('Active sessions')}</h3>
        <ul class="rows">
          {#each sessions as s (s.id)}
            <li>
              <div class="grow">
                <div>{describeAgent(s.userAgent)} {#if s.current}<span class="badge">{t('This device')}</span>{/if}</div>
                <div class="hint">{s.ip} · {t('Last active {time}', { time: relativeTime(s.lastSeen) })}</div>
              </div>
              {#if !s.current}<button class="btn small" onclick={() => revokeSession(s.id)}>{t('Revoke')}</button>{/if}
            </li>
          {/each}
        </ul>
      </section>

      <section class="section card">
        <h2>{t('API tokens')}</h2>
        <p class="hint">{t('API tokens allow other apps (such as the Tincup Android app) to access your account.')}
          {t('A "Claude connector" token only allows read-only access to your newsgroups through the MCP endpoint, e.g. to let Claude summarize new articles.')}</p>
        {#if newToken}
          <div class="callout">
            <p>{t('Copy this token now. It will not be shown again:')}</p>
            <code class="secret">{newToken.token}</code>
            <button class="btn small" onclick={() => copy(newToken!.token)}>{t('Copy')}</button>
            {#if newToken.scope === 'mcp'}
              <p>{t('Connector URL:')}</p>
              <code class="secret">{mcpUrl}</code>
              <p>{t('To add it to Claude Code, run:')}</p>
              <code class="secret">{mcpCommand(newToken.token)}</code>
              <button class="btn small" onclick={() => copy(mcpCommand(newToken!.token))}>{t('Copy command')}</button>
            {/if}
          </div>
        {/if}
        <ul class="rows">
          {#each tokens as tk (tk.id)}
            <li>
              <div class="grow">
                <div>{tk.name}{#if tk.scope === 'mcp'}<span class="badge muted">{t('Claude connector')}</span>{/if}</div>
                <div class="hint">{shortDate(tk.createdAt)}{tk.lastUsed ? ' · ' + t('Last active {time}', { time: relativeTime(tk.lastUsed) }) : ''}</div>
              </div>
              <button class="btn small" onclick={() => deleteToken(tk.id)}>{t('Revoke')}</button>
            </li>
          {/each}
        </ul>
        <form class="grid-token" onsubmit={createToken}>
          <input class="input" placeholder={t('Token name')} bind:value={tokenName} required />
          <select class="select" bind:value={tokenScope} aria-label={t('Access')}>
            <option value="full">{t('Full access')}</option>
            <option value="mcp">{t('Claude connector (read-only)')}</option>
          </select>
          <button class="btn">{t('Create token')}</button>
        </form>
      </section>

      {#if store.user?.isAdmin}
        <section class="section card">
          <h2>{t('Administration')}</h2>
          <h3 class="sub">{t('Users')}</h3>
          <ul class="rows">
            {#each users as u (u.id)}
              <li>
                <div class="grow">
                  <div>{u.displayName || u.email}
                    {#if u.isAdmin}<span class="badge muted">{t('admin')}</span>{/if}
                    {#if u.disabled}<span class="badge muted">{t('disabled')}</span>{/if}
                    {#if u.totp}<Icon name="shield" size={14} />{/if}
                  </div>
                  <div class="hint">{u.email}</div>
                </div>
                {#if u.id !== store.user?.id}
                  <button class="btn small" onclick={() => setUserDisabled(u, !u.disabled)}>{u.disabled ? t('Enable') : t('Disable')}</button>
                  <button class="icon-btn" aria-label={t('Delete')} onclick={() => deleteUser(u)}><Icon name="delete" size={20} /></button>
                {/if}
              </li>
            {/each}
          </ul>

          <h3 class="sub">{t('Invitations')}</h3>
          {#if inviteUrl}
            <div class="callout">
              <p>{t('Send this link to the person you want to invite:')}</p>
              <code class="secret">{inviteUrl}</code>
              <button class="btn small" onclick={() => copy(inviteUrl!)}>{t('Copy')}</button>
            </div>
          {/if}
          <ul class="rows">
            {#each invites as i (i.id)}
              <li>
                <div class="grow">
                  <div>{i.email ?? '—'} {i.note ? '· ' + i.note : ''}</div>
                  <div class="hint">
                    {#if i.usedAt}{t('used')} {shortDate(i.usedAt)}{:else if i.expiresAt < Date.now() / 1000}{t('expired')}{:else}{t('expires {time}', { time: shortDate(i.expiresAt) })}{/if}
                  </div>
                </div>
                <button class="icon-btn" aria-label={t('Delete')} onclick={() => deleteInvite(i.id)}><Icon name="delete" size={20} /></button>
              </li>
            {/each}
          </ul>
          <form class="grid-invite" onsubmit={createInvite}>
            <input class="input" type="email" placeholder={t('Email (optional)')} bind:value={inviteEmail} />
            <input class="input" placeholder={t('Note (optional)')} bind:value={inviteNote} />
            <button class="btn primary">{t('Create invitation')}</button>
          </form>
        </section>
      {/if}

      <section class="section card">
        <h2>{t('About')}</h2>
        <p>Tincup Web Reader {store.version}</p>
        <div class="row">
          <button class="btn" onclick={() => (store.helpOpen = true)}><Icon name="keyboard" size={18} /> {t('Keyboard shortcuts')}</button>
          {#if installPrompt}
            <button class="btn" onclick={() => { installPrompt.prompt(); installPrompt = null }}><Icon name="download" size={18} /> {t('Install app')}</button>
          {/if}
          <button class="btn" onclick={() => store.logout()}><Icon name="logout" size={18} /> {t('Log out')}</button>
        </div>
      </section>
    </div>
  </div>
</div>

<style>
  .page-wrap { display: flex; flex-direction: column; height: 100%; }
  .page { flex: 1; }
  .section h2 { margin-bottom: 14px; }
  .sub { margin: 18px 0 10px; font-size: .95rem; }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 0 14px; }
  .grid3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0 12px; }
  .grid-invite { display: grid; grid-template-columns: 1fr 1fr auto; gap: 8px; margin-top: 10px; }
  .grid-token { display: grid; grid-template-columns: 1fr auto auto; gap: 8px; }
  @media (max-width: 640px) {
    .grid2, .grid3, .grid-invite, .grid-token { grid-template-columns: 1fr; }
  }
  .nowrap { flex-wrap: nowrap; }
  input[type=range] { width: 100%; accent-color: var(--accent); }
  .rows { list-style: none; margin: 0 0 12px; padding: 0; }
  .rows li { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--border); }
  .rows li:last-child { border-bottom: none; }
  .rows .badge { margin-left: 6px; }
  .callout { margin: 0 0 14px; padding: 12px 14px; border-radius: var(--radius); background: var(--accent-soft); }
  .callout p { margin: 4px 0 8px; }
  .codes { font-family: var(--mono); background: var(--surface); padding: 10px; border-radius: var(--radius-sm); }
  .secret { display: block; font-family: var(--mono); background: var(--surface-2); padding: 8px 10px; border-radius: var(--radius-sm); margin-bottom: 10px; overflow-wrap: anywhere; user-select: all; }
  .ok { display: flex; align-items: center; gap: 8px; color: var(--accent); }
  .totp { display: flex; gap: 20px; flex-wrap: wrap; align-items: flex-start; }
  .totp img { border-radius: var(--radius); background: #fff; }
  .totp-form { display: flex; gap: 8px; }
  .code { max-width: 140px; letter-spacing: .15em; font-size: 1.1rem; }
</style>
