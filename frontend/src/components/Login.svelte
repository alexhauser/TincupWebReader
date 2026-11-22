<script lang="ts">
  import { api } from '../lib/api'
  import { t } from '../lib/i18n'
  import { store } from '../lib/store.svelte'
  import AuthLayout from './AuthLayout.svelte'

  let email = $state('')
  let password = $state('')
  let remember = $state(true)
  let code = $state('')
  let error = $state<string | null>(null)
  let busy = $state(false)

  async function login(e: SubmitEvent) {
    e.preventDefault()
    busy = true
    error = null
    try {
      const res = await api.post<{ mfaRequired: boolean }>('auth/login', { email, password, remember })
      password = ''
      if (res.mfaRequired) {
        store.mfaPending = true
      } else {
        await store.reloadSession()
      }
    } catch (err) {
      error = (err as Error).message
    } finally {
      busy = false
    }
  }

  async function verify(e: SubmitEvent) {
    e.preventDefault()
    busy = true
    error = null
    try {
      await api.post('auth/mfa', { code })
      await store.reloadSession()
    } catch (err) {
      error = (err as Error).message
      code = ''
    } finally {
      busy = false
    }
  }
</script>

<AuthLayout>
  {#if !store.mfaPending}
    <form onsubmit={login}>
      <h1>{t('Log in')}</h1>
      <div class="field">
        <label for="email">{t('Email')}</label>
        <!-- svelte-ignore a11y_autofocus -->
        <input id="email" class="input" type="email" autocomplete="username" bind:value={email} required autofocus />
      </div>
      <div class="field">
        <label for="password">{t('Password')}</label>
        <input id="password" class="input" type="password" autocomplete="current-password" bind:value={password} required />
      </div>
      <label class="check"><input type="checkbox" bind:checked={remember} /> {t('Stay logged in on this device')}</label>
      {#if error}<p class="error-text">{error}</p>{/if}
      <button class="btn primary full" disabled={busy}>{t('Log in')}</button>
    </form>
  {:else}
    <form onsubmit={verify}>
      <h1>{t('Two-factor authentication')}</h1>
      <p class="hint">{t('Enter the 6-digit code from your authenticator app, or one of your recovery codes.')}</p>
      <div class="field">
        <label for="code">{t('Authentication code')}</label>
        <!-- svelte-ignore a11y_autofocus -->
        <input id="code" class="input code" inputmode="numeric" autocomplete="one-time-code" bind:value={code} required autofocus />
      </div>
      {#if error}<p class="error-text">{error}</p>{/if}
      <button class="btn primary full" disabled={busy}>{t('Verify')}</button>
      <button type="button" class="btn ghost full" onclick={() => { store.mfaPending = false; error = null }}>{t('Back')}</button>
    </form>
  {/if}
</AuthLayout>

<style>
  form { display: flex; flex-direction: column; }
  h1 { margin-bottom: 18px; }
  .hint { margin: -8px 0 16px; }
  .full { width: 100%; margin-top: 6px; }
  .code { font-size: 1.3rem; letter-spacing: .2em; text-align: center; }
</style>
