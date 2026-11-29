<script lang="ts">
  import { t } from '../lib/i18n'
  import { store } from '../lib/store.svelte'
  import Icon from './Icon.svelte'
</script>

<div class="toasts" aria-live="polite">
  {#each store.toasts as toast (toast.id)}
    <div class="toast" class:error={toast.kind === 'error'} role="status">
      <span class="grow">{toast.text}</span>
      {#if toast.action}
        <button class="btn ghost small action" onclick={() => { toast.action!.run(); store.dismissToast(toast.id) }}>{toast.action.label}</button>
      {/if}
      <button class="icon-btn close" aria-label={t('Close')} onclick={() => store.dismissToast(toast.id)}><Icon name="close" size={18} /></button>
    </div>
  {/each}
</div>

<style>
  .toasts {
    position: fixed;
    left: 50%;
    bottom: calc(18px + var(--safe-bottom));
    transform: translateX(-50%);
    display: flex;
    flex-direction: column;
    gap: 8px;
    z-index: 1000;
    width: min(520px, calc(100vw - 32px));
    pointer-events: none;
  }
  .toast {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 6px 6px 6px 16px;
    border-radius: var(--radius);
    background: #263238;
    color: #eceff1;
    box-shadow: var(--shadow-lg);
    pointer-events: auto;
    animation: pop .18s ease-out;
    white-space: pre-line;
  }
  .toast.error { background: #8e2424; }
  .close { color: inherit; width: 32px; height: 32px; }
  .close:hover { background: rgba(255,255,255,.12); color: inherit; }
  .action { color: #80cbc4; }
  @keyframes pop { from { transform: translateY(8px); opacity: 0; } }
</style>
