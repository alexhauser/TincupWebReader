<script lang="ts">
  import { onMount } from 'svelte'
  import { api } from '../lib/api'
  import { t } from '../lib/i18n'
  import { router } from '../lib/router.svelte'
  import { store } from '../lib/store.svelte'
  import AuthLayout from './AuthLayout.svelte'

  let { token }: { token: string } = $props()

  let loading = $state(true)
  let valid = $state(false)
  let fixedEmail = $state<string | null>(null)
  let email = $state('')
  let displayName = $state('')
  let password = $state('')
  let password2 = $state('')
  let error = $state<string | null>(null)
  let busy = $state(false)

  onMount(async () => {
    try {
      const res = await api.get<{ valid: boolean; email: string | null }>('invites/' + token)
      valid = res.valid
      fixedEmail = res.email
      if (res.email) email = res.email
    } catch (e) {
      error = (e as Error).message
    } finally {
      loading = false
    }
  })

  async function submit(e: SubmitEvent) {
    e.preventDefault()
    error = null
    if (password !== password2) {
      error = t('The passwords do not match.')
      return
    }
    busy = true
    try {
      await api.post(`invites/${token}/accept`, { email, displayName, password })
      await store.reloadSession()
      router.go({ name: 'servers' }, true)
    } catch (err) {
      error = (err as Error).message
    } finally {
      busy = false
    }
  }
</script>

<AuthLayout>
  {#if loading}
    <div class="spinner"></div>
  {:else if !valid}
    <h1>{t('Accept invitation')}</h1>
    <p>{t('This invitation link is invalid or has expired.')}</p>
    <a class="btn" href="#/">{t('Log in')}</a>
  {:else}
    <form onsubmit={submit}>
      <h1>{t('Create your account')}</h1>
      <div class="field">
        <label for="email">{t('Email')}</label>
        <input id="email" class="input" type="email" autocomplete="username" bind:value={email} required disabled={!!fixedEmail} />
      </div>
      <div class="field">
        <label for="name">{t('Your name')}</label>
        <input id="name" class="input" autocomplete="name" bind:value={displayName} />
      </div>
      <div class="field">
        <label for="pw">{t('Password')}</label>
        <input id="pw" class="input" type="password" autocomplete="new-password" minlength="10" bind:value={password} required />
        <span class="hint">{t('At least 10 characters')}</span>
      </div>
      <div class="field">
        <label for="pw2">{t('Repeat password')}</label>
        <input id="pw2" class="input" type="password" autocomplete="new-password" bind:value={password2} required />
      </div>
      {#if error}<p class="error-text">{error}</p>{/if}
      <button class="btn primary" disabled={busy}>{t('Create account')}</button>
    </form>
  {/if}
</AuthLayout>

<style>
  form { display: flex; flex-direction: column; }
  h1 { margin-bottom: 18px; }
</style>
