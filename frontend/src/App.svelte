<script lang="ts">
  import { onMount } from 'svelte'
  import { store } from './lib/store.svelte'
  import { router } from './lib/router.svelte'
  import Login from './components/Login.svelte'
  import Setup from './components/Setup.svelte'
  import Invite from './components/Invite.svelte'
  import Shell from './components/Shell.svelte'
  import Toasts from './components/Toasts.svelte'
  import ConfirmDialog from './components/ConfirmDialog.svelte'

  onMount(() => {
    store.init()
  })
</script>

{#if !store.ready}
  <div class="splash"><div class="spinner"></div></div>
{:else if store.setupRequired && !store.authenticated}
  <Setup />
{:else if router.route.name === 'invite' && !store.authenticated}
  <Invite token={router.route.token} />
{:else if !store.authenticated}
  <Login />
{:else}
  {#key store.langVersion}
    <Shell />
  {/key}
{/if}

<Toasts />
<ConfirmDialog />

<style>
  .splash {
    height: 100%;
    display: flex;
    align-items: center;
    justify-content: center;
  }
</style>
