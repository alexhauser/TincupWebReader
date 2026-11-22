<script lang="ts">
  import { api } from '../lib/api'
  import { t } from '../lib/i18n'
  import { router } from '../lib/router.svelte'
  import { store } from '../lib/store.svelte'
  import AuthLayout from './AuthLayout.svelte'

  // First-run page: creates the administrator account. Requires the setup_token from config.php.
  let token = $state('')
  let email = $state('')
  let displayName = $state('')
  let password = $state('')
  let password2 = $state('')
  let error = $state<string | null>(null)
  let busy = $state(false)

  async function submit(e: SubmitEvent) {
    e.preventDefault()
    error = null
    if (password !== password2) {
      error = t('The passwords do not match.')
      return
    }
    busy = true
    try {
      await api.post('setup/admin', { token: token.trim(), email, displayName, password })
      store.setupRequired = false
      await api.post('auth/login', { email, password, remember: true })
      password = password2 = ''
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
  {#if !store.setupEnabled}
    <h1>{t('Setup')}</h1>
    <p>{t('No account exists yet. Set setup_token in config.php to create the administrator account.')}</p>
  {:else}
    <form onsubmit={submit}>
      <h1>{t('Setup')}</h1>
      <p class="hint">{t('Create the administrator account. You find the setup token in config.php.')}</p>
      <div class="field">
        <label for="token">{t('Setup token')}</label>
        <!-- svelte-ignore a11y_autofocus -->
        <input id="token" class="input mono" autocomplete="off" spellcheck="false" bind:value={token} required autofocus />
      </div>
      <div class="field">
        <label for="email">{t('Email')}</label>
        <input id="email" class="input" type="email" autocomplete="username" bind:value={email} required />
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
  .hint { margin: -8px 0 16px; }
  .mono { font-family: var(--mono); }
</style>
