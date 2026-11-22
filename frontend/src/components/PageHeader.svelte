<script lang="ts">
  import type { Snippet } from 'svelte'
  import { store } from '../lib/store.svelte'
  import { nav } from '../lib/nav.svelte'
  import { t } from '../lib/i18n'
  import Icon from './Icon.svelte'

  let { title, back, actions }: { title: string; back?: () => void; actions?: Snippet } = $props()
</script>

<header class="bar">
  {#if back}
    <button class="icon-btn" aria-label={t('Back')} onclick={back}><Icon name="back" /></button>
  {:else if !nav.wide}
    <button class="icon-btn" aria-label={t('Menu')} onclick={() => (store.drawerOpen = true)}><Icon name="menu" /></button>
  {/if}
  <h1 class="grow truncate">{title}</h1>
  {#if actions}{@render actions()}{/if}
</header>

<style>
  .bar {
    position: sticky;
    top: 0;
    z-index: 5;
    display: flex;
    align-items: center;
    gap: 6px;
    min-height: var(--topbar-h);
    padding: calc(6px + var(--safe-top)) 10px 6px 6px;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
  }
  h1 { font-size: 1.1rem; padding-left: 6px; }
</style>
