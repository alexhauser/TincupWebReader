<script lang="ts">
  import { api } from '../lib/api'
  import { store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { nav } from '../lib/nav.svelte'
  import { t } from '../lib/i18n'
  import { longDate, shortDate } from '../lib/format'
  import { removeExcessLineBreaks } from '../lib/text'
  import Icon from './Icon.svelte'
  import Menu from './Menu.svelte'
  import ArticleBody from './ArticleBody.svelte'
  import HtmlBody from './HtmlBody.svelte'
  import Attachments from './Attachments.svelte'

  let { groupId, articleId }: { groupId: number; articleId: number } = $props()

  const article = $derived(store.article?.id === articleId ? store.article : null)
  const items = $derived(store.threadItems)
  const index = $derived(items.findIndex((i) => i.id === articleId))
  const server = $derived(store.server(article?.serverId))

  let showRaw = $state(false)
  let raw = $state<string | null>(null)
  let showHeaders = $state(false)
  let htmlMode = $state<boolean | null>(null)
  let scrollEl: HTMLElement | undefined = $state()

  // Reset per-article view state
  $effect(() => {
    void articleId
    showRaw = false
    raw = null
    htmlMode = null
    scrollEl?.scrollTo({ top: 0 })
  })

  // Sender/date/"in reply to" stay pinned at the top; show a separator only while they're pinned
  let sentinel: HTMLElement | undefined = $state()
  let stuck = $state(false)
  $effect(() => {
    if (!sentinel || !scrollEl) return
    const obs = new IntersectionObserver(([e]) => (stuck = !e.isIntersecting), { root: scrollEl })
    obs.observe(sentinel)
    return () => obs.disconnect()
  })

  const useHtml = $derived(!!article?.html && (htmlMode ?? (store.prefs.preferHtml || article.htmlOnly)))
  const bodyText = $derived(article ? (store.prefs.reflow ? removeExcessLineBreaks(article.text) : article.text) : '')
  const followupPoster = $derived(article?.headers.followupTo.length === 1 && article.headers.followupTo[0].toLowerCase() === 'poster')

  async function toggleRaw() {
    showRaw = !showRaw
    if (showRaw && raw === null) {
      try {
        raw = (await api.get<{ raw: string }>(`articles/${articleId}/raw`)).raw
      } catch (e) {
        store.toast((e as Error).message, 'error')
        showRaw = false
      }
    }
  }

  function changeTextSize(delta: number) {
    const sizes = [11, 12, 13, 14, 15, 16, 18, 20, 22, 24]
    const cur = sizes.findIndex((s) => s >= store.prefs.textSize)
    const next = sizes[Math.max(0, Math.min(sizes.length - 1, (cur < 0 ? 4 : cur) + delta))]
    store.setPref('textSize', next)
  }

  async function markUnread() {
    await store.markArticles([articleId], false)
    if (nav.mobile) nav.up()
  }

  // Article gone (430): offer to delete the header or mark it read (as in the Android app)
  let goneHandled = 0
  $effect(() => {
    const err = store.articleError
    if (!err || err.code !== 'article_gone' || goneHandled === articleId) return
    goneHandled = articleId
    store.confirm(t('This article seems to have been removed or cancelled on the server.\n\nDelete the article header, or just mark it read?'), [
      { label: t('Cancel'), value: 'cancel' },
      { label: t('Mark read'), value: 'read' },
      { label: t('Delete'), value: 'delete', danger: true },
    ]).then(async (choice) => {
      if (choice === 'read') {
        await store.markArticles([articleId], true)
      } else if (choice === 'delete') {
        await api.del(`articles/${articleId}`)
        store.threadItems = store.threadItems.filter((i) => i.id !== articleId)
        await store.loadGroups()
        if (store.threadsGroupId) await store.loadThreads(store.threadsGroupId)
        router.go({ name: 'group', groupId })
      }
    })
  })

  // Swipe navigation on touch devices
  let touchX = 0
  let touchY = 0
  let swipeOffset = $state(0)
  function touchStart(e: TouchEvent) {
    if (e.touches.length !== 1) return
    touchX = e.touches[0].clientX
    touchY = e.touches[0].clientY
  }
  function touchMove(e: TouchEvent) {
    if (!nav.mobile || e.touches.length !== 1) return
    const dx = e.touches[0].clientX - touchX
    const dy = e.touches[0].clientY - touchY
    if (Math.abs(dx) > 20 && Math.abs(dx) > Math.abs(dy) * 1.5) swipeOffset = dx * 0.35
  }
  function touchEnd() {
    if (swipeOffset > 40) nav.step(-1)
    else if (swipeOffset < -40) nav.step(1)
    swipeOffset = 0
  }
</script>

<div class="view">
  <header class="bar">
    {#if !nav.wide}
      <button class="icon-btn" aria-label={t('Back')} onclick={() => nav.up()}><Icon name="back" /></button>
    {/if}
    <div class="grow"></div>
    <button class="icon-btn" title={t('Reply') + ' (r)'} aria-label={t('Reply')} onclick={() => nav.reply()} disabled={!article}><Icon name="reply" /></button>
    <button class="icon-btn" title={t('Mark as unread') + ' (m)'} aria-label={t('Mark as unread')} onclick={markUnread} disabled={!article}><Icon name="markUnread" /></button>
    <button class="icon-btn" title={t('Next unread') + ' (n)'} aria-label={t('Next unread')} onclick={() => nav.nextUnread()}><Icon name="nextUnread" /></button>
    <Menu label={t('More')} items={[
      { label: t('Remove excess line breaks'), icon: 'wrap', onclick: () => store.setPref('reflow', !store.prefs.reflow), checked: store.prefs.reflow },
      { label: t('Fixed-width font'), icon: 'code', onclick: () => store.setPref('monoFont', !store.prefs.monoFont), checked: store.prefs.monoFont },
      { label: t('Text size') + ' +', icon: 'textSize', onclick: () => changeTextSize(1) },
      { label: t('Text size') + ' −', icon: 'textSize', onclick: () => changeTextSize(-1) },
      ...(article?.html && !article.htmlOnly ? [{ label: useHtml ? t('Show text version') : t('Show HTML version'), icon: 'code', onclick: () => (htmlMode = !useHtml) }] : []),
      { label: showHeaders ? t('Hide headers') : t('Show headers'), icon: 'info', onclick: () => (showHeaders = !showHeaders) },
      { label: showRaw ? t('Hide raw message') : t('Show raw message'), icon: 'code', onclick: toggleRaw },
      { label: t('Reload from server'), icon: 'refresh', onclick: () => store.openArticle(articleId, { refetch: true }) },
    ]} />
  </header>

  <div class="scroll" id="article-scroll" role="region" aria-label={t('Article')} bind:this={scrollEl}
    ontouchstart={touchStart} ontouchmove={touchMove} ontouchend={touchEnd}
    style:transform={swipeOffset ? `translateX(${swipeOffset}px)` : undefined}>
    {#if store.articleLoading && !article}
      <div class="empty"><div class="spinner"></div></div>
    {:else if store.articleError && !article}
      <div class="empty">
        <h2>{t('Article not available')}</h2>
        <p class="error-text">{store.articleError.message}</p>
        <button class="btn" onclick={() => store.openArticle(articleId)}>{t('Retry')}</button>
      </div>
    {:else if article}
      <article class="article" style:--text-size={store.prefs.textSize + 'px'}>
        <h1 class="subject">{article.headers.subject || '(no subject)'}</h1>
        <div class="head-sentinel" bind:this={sentinel}></div>
        <div class="article-head" class:stuck>
        <div class="meta">
          <div class="avatar" style:background={store.serverColor(article.serverId)} aria-hidden="true">
            {(article.headers.fromName || '?').trim().charAt(0).toUpperCase()}
          </div>
          <div class="grow meta-text">
            <div class="from"><strong>{article.headers.fromName}</strong>
              {#if article.headers.fromEmail && article.headers.fromEmail !== article.headers.fromName}
                <span class="email">&lt;{article.headers.fromEmail}&gt;</span>
              {/if}
            </div>
            <div class="date">{longDate(article.headers.date)}</div>
          </div>
        </div>

        {#if article.parent}
          <a class="in-reply" href={`#/g/${groupId}/a/${article.parent.id}`}>
            <Icon name="reply" size={16} />
            {t('In reply to {name} ({date})', { name: article.parent.fromName, date: shortDate(article.parent.date) })}
          </a>
        {/if}
        </div>

        {#if showHeaders}
          <dl class="headers">
            <dt>{t('Newsgroups')}</dt><dd>{article.headers.newsgroups.join(', ')}</dd>
            {#if article.headers.followupTo.length}<dt>{t('Follow-up to')}</dt><dd>{article.headers.followupTo.join(', ')}</dd>{/if}
            <dt>Message-ID</dt><dd>{article.messageId}</dd>
            {#if article.headers.organization}<dt>{t('Organization')}</dt><dd>{article.headers.organization}</dd>{/if}
            {#if article.headers.userAgent}<dt>{t('Client')}</dt><dd>{article.headers.userAgent}</dd>{/if}
          </dl>
        {/if}

        {#if followupPoster}
          <div class="notice">
            {t('The author requested replies by email.')}
            <a href={'mailto:' + (article.headers.replyTo ?? article.headers.fromEmail) + '?subject=' + encodeURIComponent('Re: ' + article.headers.subject)}>{t('Reply by email')}</a>
          </div>
        {/if}

        {#if showRaw}
          <pre class="raw">{raw ?? t('Loading…')}</pre>
        {:else if useHtml && article.html}
          <HtmlBody html={article.html} />
        {:else}
          <ArticleBody text={bodyText} attachments={article.attachments} articleId={article.id} mono={store.prefs.monoFont} />
        {/if}

        <Attachments attachments={article.attachments} articleId={article.id} showImages={store.prefs.showImages} />
      </article>
    {/if}
  </div>

  {#if items.length > 1 && index >= 0}
    <footer class="thread-nav">
      <button class="icon-btn" aria-label={t('Previous')} title={t('Previous') + ' (k)'} disabled={index <= 0} onclick={() => nav.step(-1)}><Icon name="chevronLeft" /></button>
      <span class="pos" title={t('Thread')}>{index + 1} / {items.length}</span>
      <button class="icon-btn" aria-label={t('Next')} title={t('Next') + ' (j)'} disabled={index >= items.length - 1} onclick={() => nav.step(1)}><Icon name="chevronRight" /></button>
    </footer>
  {/if}
</div>

<style>
  .view { display: flex; flex-direction: column; height: 100%; background: var(--surface); }
  .bar {
    display: flex;
    align-items: center;
    gap: 2px;
    min-height: var(--topbar-h);
    padding: calc(4px + var(--safe-top)) 6px 4px 6px;
    border-bottom: 1px solid var(--border);
  }
  .scroll { flex: 1; overflow-y: auto; overscroll-behavior: contain; transition: transform .05s; }
  .article { max-width: 860px; margin: 0 auto; padding: 18px 20px 40px; }
  .subject { font-size: 1.3rem; margin-bottom: 6px; overflow-wrap: anywhere; }
  .head-sentinel { height: 1px; }
  .article-head {
    position: sticky;
    top: 0;
    z-index: 1;
    display: flow-root;
    margin: 0 -20px 4px;
    padding: 7px 20px 0;
    background: var(--surface);
    border-bottom: 1px solid transparent;
    transition: border-color .15s, box-shadow .15s;
  }
  .article-head.stuck { border-bottom-color: var(--border); box-shadow: var(--shadow); }
  .meta { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
  .avatar {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    flex: none;
  }
  .meta-text { min-width: 0; }
  .from { overflow-wrap: anywhere; }
  .email { color: var(--text-3); font-size: .9rem; }
  .date { color: var(--text-3); font-size: .85rem; }
  .in-reply {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 14px;
    padding: 4px 10px;
    border-radius: 14px;
    background: var(--surface-2);
    color: var(--text-2);
    font-size: .85rem;
    text-decoration: none;
  }
  .in-reply:hover { background: var(--surface-3); }
  .headers {
    display: grid;
    grid-template-columns: max-content 1fr;
    gap: 4px 14px;
    margin: 0 0 16px;
    padding: 12px 14px;
    border-radius: var(--radius);
    background: var(--surface-2);
    font-size: .85rem;
  }
  .headers dt { color: var(--text-3); }
  .headers dd { margin: 0; overflow-wrap: anywhere; }
  .notice {
    margin-bottom: 14px;
    padding: 10px 14px;
    border-radius: var(--radius);
    background: var(--accent-soft);
    font-size: .9rem;
  }
  .raw {
    font-family: var(--mono);
    font-size: .82rem;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    background: var(--surface-2);
    padding: 14px;
    border-radius: var(--radius);
  }
  .thread-nav {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 4px 8px calc(4px + var(--safe-bottom));
    border-top: 1px solid var(--border);
    background: var(--surface);
  }
  .pos {
    min-width: 80px;
    text-align: center;
    color: var(--text-2);
    font-variant-numeric: tabular-nums;
  }
</style>
