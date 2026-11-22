<script lang="ts">
  import { store } from '../lib/store.svelte'

  let dialog: HTMLDialogElement | undefined = $state()

  $effect(() => {
    if (!dialog) return
    if (store.confirmRequest && !dialog.open) dialog.showModal()
    if (!store.confirmRequest && dialog.open) dialog.close()
  })

  function choose(value: string | null) {
    store.confirmRequest?.resolve(value)
  }
</script>

<dialog bind:this={dialog} oncancel={(e) => { e.preventDefault(); choose(null) }}>
  {#if store.confirmRequest}
    <p class="message">{store.confirmRequest.message}</p>
    <div class="buttons">
      {#each store.confirmRequest.buttons as b, i}
        <!-- svelte-ignore a11y_autofocus -->
        <button class="btn" class:primary={b.primary} class:danger={b.danger} autofocus={b.primary || (i === store.confirmRequest.buttons.length - 1)} onclick={() => choose(b.value)}>{b.label}</button>
      {/each}
    </div>
  {/if}
</dialog>

<style>
  dialog {
    border: none;
    border-radius: 12px;
    padding: 22px;
    width: min(440px, calc(100vw - 32px));
    background: var(--surface);
    color: var(--text);
    box-shadow: var(--shadow-lg);
  }
  dialog::backdrop { background: rgba(0, 0, 0, .45); }
  .message { margin: 0 0 20px; white-space: pre-line; }
  .buttons { display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap; }
</style>
