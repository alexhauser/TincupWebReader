<script lang="ts">
  import { store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { nav } from '../lib/nav.svelte'
  import { t } from '../lib/i18n'
  import Icon from './Icon.svelte'
  import Menu from './Menu.svelte'
  import ThreadTree from './ThreadTree.svelte'

  let { groupId, root }: { groupId: number; root: string } = $props()

  const items = $derived(store.threadRoot === root ? store.threadItems : [])
  const visible = $derived(store.prefs.hideRead ? items.filter((i) => !i.isRead) : items)
  const subject = $derived(items[0]?.subject ?? store.threads.find((x) => x.root === root)?.subject ?? '')
  const unread = $derived(items.filter((i) => !i.isRead).length)

  async function markRead() {
    if (await store.ask(t('Really mark all articles in this thread as read?'))) {
      await store.markThread(groupId, root, true)
    }
  }
</script>

<div class="view">
  <header class="bar">
    <button class="icon-btn" aria-label={t('Back')} onclick={() => router.go({ name: 'group', groupId })}><Icon name="back" /></button>
    <div class="title grow">
      <div class="name truncate">{subject}</div>
      <div class="sub">{t('{n} articles', { n: items.length })}{unread ? ' · ' + t('{n} unread', { n: unread }) : ''}</div>
    </div>
    <button class="icon-btn" class:active={store.prefs.hideRead} aria-pressed={store.prefs.hideRead} aria-label={t('Hide read')}
      onclick={() => store.setPref('hideRead', !store.prefs.hideRead)}>
      <Icon name={store.prefs.hideRead ? 'eyeOff' : 'eye'} />
    </button>
    <Menu label={t('More')} items={[
      { label: t('Mark thread read'), icon: 'doneAll', onclick: markRead, disabled: unread === 0 },
      { label: t('Mark thread unread'), icon: 'markUnread', onclick: () => store.markThread(groupId, root, false) },
      { label: t('Refresh'), icon: 'refresh', onclick: () => store.loadThread(groupId, root) },
    ]} />
  </header>
  <div class="scroll">
    {#if store.threadLoading && items.length === 0}
      <div class="empty"><div class="spinner"></div></div>
    {:else if visible.length === 0}
      <div class="empty">{t('No unread items available.')}</div>
    {:else}
      <ThreadTree items={visible} {groupId} currentId={null} />
    {/if}
  </div>
  {#if nav.mobile}
    <button class="fab" aria-label={t('Next unread')} onclick={() => nav.nextUnread()}><Icon name="nextUnread" /></button>
  {/if}
</div>

<style>
  .view { display: flex; flex-direction: column; height: 100%; background: var(--surface); position: relative; }
  .bar {
    display: flex;
    align-items: center;
    gap: 2px;
    min-height: var(--topbar-h);
    padding: calc(4px + var(--safe-top)) 6px 4px 6px;
    border-bottom: 1px solid var(--border);
  }
  .title { padding: 0 6px; min-width: 0; }
  .name { font-weight: 700; }
  .sub { font-size: .76rem; color: var(--text-3); }
  .scroll { flex: 1; overflow-y: auto; }
  .fab {
    position: absolute;
    right: 18px;
    bottom: calc(18px + var(--safe-bottom));
    width: 56px;
    height: 56px;
    border-radius: 16px;
    border: none;
    background: var(--accent);
    color: var(--accent-text);
    box-shadow: var(--shadow-lg);
    display: flex;
    align-items: center;
    justify-content: center;
  }
</style>
