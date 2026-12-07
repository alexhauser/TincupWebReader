<script lang="ts" module>
  export interface MenuItem {
    label: string
    icon?: string
    onclick: () => void
    disabled?: boolean
    danger?: boolean
    checked?: boolean
  }
</script>

<script lang="ts">
  import Icon from './Icon.svelte'
  import { onCloseRequest } from '../lib/closeRequest'

  let { items, label, icon = 'more' }: { items: MenuItem[]; label: string; icon?: string } = $props()

  let open = $state(false)
  let root: HTMLElement | undefined = $state()
  let flipUp = $state(false)

  // System back gesture closes the menu
  $effect(() => {
    if (open) return onCloseRequest(() => (open = false))
  })

  function toggle(e: MouseEvent) {
    e.stopPropagation()
    open = !open
    if (open && root) {
      const r = root.getBoundingClientRect()
      flipUp = r.bottom + items.length * 44 + 16 > window.innerHeight
    }
  }

  function onWindowClick(e: MouseEvent) {
    if (open && root && !root.contains(e.target as Node)) open = false
  }

  function onKey(e: KeyboardEvent) {
    if (open && e.key === 'Escape') {
      open = false
      e.stopPropagation()
    }
  }
</script>

<svelte:window onclick={onWindowClick} onkeydown={onKey} />

<div class="menu" bind:this={root}>
  <button class="icon-btn" aria-label={label} title={label} aria-haspopup="menu" aria-expanded={open} onclick={toggle}>
    <Icon name={icon} />
  </button>
  {#if open}
    <div class="popup" class:up={flipUp} role="menu">
      {#each items as item}
        <button role="menuitem" class="item" class:danger={item.danger} disabled={item.disabled}
          onclick={(e) => { e.stopPropagation(); open = false; item.onclick() }}>
          {#if item.icon}<Icon name={item.icon} size={19} />{/if}
          <span class="grow">{item.label}</span>
          {#if item.checked}<Icon name="check" size={18} />{/if}
        </button>
      {/each}
    </div>
  {/if}
</div>

<style>
  .menu { position: relative; }
  .popup {
    position: absolute;
    right: 0;
    top: calc(100% + 4px);
    min-width: 230px;
    padding: 6px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--surface);
    box-shadow: var(--shadow-lg);
    z-index: 100;
    animation: appear .12s ease-out;
  }
  .popup.up { top: auto; bottom: calc(100% + 4px); }
  @keyframes appear { from { opacity: 0; transform: translateY(-4px); } }
  .item {
    display: flex;
    align-items: center;
    gap: 12px;
    width: 100%;
    padding: 9px 10px;
    border: none;
    border-radius: var(--radius-sm);
    background: none;
    color: var(--text);
    text-align: left;
    cursor: pointer;
    font-size: .93rem;
  }
  .item :global(svg) { color: var(--text-2); }
  .item:hover:not(:disabled) { background: var(--hover); }
  .item:disabled { opacity: .45; cursor: default; }
  .item.danger, .item.danger :global(svg) { color: var(--danger); }
</style>
