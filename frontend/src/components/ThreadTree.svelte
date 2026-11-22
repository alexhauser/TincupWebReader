<script lang="ts">
  import { store } from '../lib/store.svelte'
  import { t } from '../lib/i18n'
  import { shortDate } from '../lib/format'
  import type { ThreadItem } from '../lib/types'
  import Icon from './Icon.svelte'

  let { items, groupId, currentId, skipId = null, compact = false }:
    { items: ThreadItem[]; groupId: number; currentId: number | null; skipId?: number | null; compact?: boolean } = $props()

  const maxIndent = $derived(compact ? 8 : 12)

  async function toggle(e: Event, item: ThreadItem) {
    e.preventDefault()
    e.stopPropagation()
    await store.markArticles([item.id], !item.isRead)
  }

  // Long press on touch devices toggles read state
  let pressTimer: number | undefined
  let longPressed = false
  function pointerDown(e: PointerEvent, item: ThreadItem) {
    if (e.pointerType !== 'touch') return
    longPressed = false
    pressTimer = window.setTimeout(async () => {
      longPressed = true
      navigator.vibrate?.(20)
      const choice = await store.confirm(item.subject, [
        { label: t('Cancel'), value: 'cancel' },
        item.isRead ? { label: t('Mark as unread'), value: 'toggle', primary: true } : { label: t('Mark read'), value: 'toggle', primary: true },
      ])
      if (choice === 'toggle') await store.markArticles([item.id], !item.isRead)
    }, 550)
  }
  function cancelPress() {
    clearTimeout(pressTimer)
  }
</script>

<ul class="tree" class:compact>
  {#each items as item (item.id)}
    {#if item.id !== skipId}
      <li>
        <div class="item" class:unread={!item.isRead} class:current={item.id === currentId}
          style:padding-left={(compact ? 18 : 12) + Math.min(item.depth, maxIndent) * (compact ? 12 : 16) + 'px'}>
          <button class="dot" aria-label={item.isRead ? t('Mark as unread') : t('Mark read')} title={item.isRead ? t('Mark as unread') : t('Mark read')}
            onclick={(e) => toggle(e, item)}><span></span></button>
          <a class="content" href={`#/g/${groupId}/a/${item.id}`}
            onclick={(e) => { if (longPressed) { e.preventDefault(); longPressed = false } }}
            onpointerdown={(e) => pointerDown(e, item)} onpointerup={cancelPress} onpointercancel={cancelPress} onpointermove={cancelPress}>
            <div class="line1">
              <span class="from truncate">{item.fromName}</span>
              {#if item.hasAttachment}<Icon name="attach" size={14} />{/if}
              <span class="date">{shortDate(item.date)}</span>
            </div>
            {#if !compact}
              <div class="subject truncate">{item.subject}</div>
            {/if}
          </a>
        </div>
      </li>
    {/if}
  {/each}
</ul>

<style>
  .tree { list-style: none; margin: 0; padding: 0 0 6px; }
  .tree.compact { padding: 0 0 6px; }
  .item {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 7px 12px 7px 12px;
    color: var(--text-2);
    text-decoration: none;
    border-left: 3px solid transparent;
    -webkit-user-select: none;
    user-select: none;
    -webkit-touch-callout: none;
  }
  .tree:not(.compact) .item { border-bottom: 1px solid var(--border); padding-top: 10px; padding-bottom: 10px; }
  .item:hover { background: var(--hover); }
  .item.current { background: var(--selected); border-left-color: var(--accent); }
  .item.unread .from { color: var(--text); font-weight: 650; }
  .dot {
    width: 22px;
    height: 22px;
    flex: none;
    border: none;
    background: none;
    padding: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    border-radius: 50%;
  }
  .dot:hover { background: var(--surface-3); }
  .dot span { width: 8px; height: 8px; border-radius: 50%; border: 1.5px solid var(--text-3); }
  .item.unread .dot span { background: var(--unread); border-color: var(--unread); }
  .content { flex: 1; min-width: 0; color: inherit; text-decoration: none; }
  .line1 { display: flex; align-items: center; gap: 6px; min-width: 0; }
  .from { flex: 1; font-size: .88rem; }
  .compact .from { font-size: .85rem; }
  .date { flex: none; font-size: .76rem; color: var(--text-3); }
  .subject { font-size: .85rem; color: var(--text-3); }
  .item.unread .subject { color: var(--text-2); }
</style>
