<script lang="ts">
  import { onDestroy, onMount, tick } from 'svelte'
  import { api } from '../lib/api'
  import { store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { nav } from '../lib/nav.svelte'
  import { onCloseRequest } from '../lib/closeRequest'
  import { t } from '../lib/i18n'
  import { longDate, shortDate } from '../lib/format'
  import { formatSize, quoteForReply, removeExcessLineBreaks, replySubject } from '../lib/text'
  import type { Article } from '../lib/types'
  import Icon from './Icon.svelte'
  import ArticleBody from './ArticleBody.svelte'

  let { groupId, replyTo, serverId: serverParam }: { groupId?: number; replyTo?: number; serverId?: number } = $props()

  let serverId = $state<number | null>(null)
  let newsgroups = $state<string[]>([])
  let groupInput = $state('')
  let subject = $state('')
  let body = $state('')
  let files = $state<File[]>([])
  let reference = $state<Article | null>(null)
  let keepReference = $state(true)
  let sending = $state(false)
  let error = $state<string | null>(null)
  let ready = $state(false)
  let previewing = $state(false)
  let initialBody = ''
  let textarea: HTMLTextAreaElement | undefined = $state()
  let fileInput: HTMLInputElement | undefined = $state()

  const server = $derived(store.server(serverId))
  const draftKey = $derived(`tincup-draft:${replyTo ?? 'new'}:${groupId ?? serverParam ?? ''}`)
  const serverGroups = $derived(store.groups.filter((g) => g.serverId === serverId))
  const totalSize = $derived(files.reduce((n, f) => n + f.size, 0))
  const followupPoster = $derived(reference?.headers.followupTo.length === 1 && reference.headers.followupTo[0].toLowerCase() === 'poster')
  // Rendered the way the article view will show it (trailing whitespace is trimmed when posting)
  const previewText = $derived.by(() => {
    if (!previewing) return ''
    const text = body.replace(/\s+$/, '')
    return store.prefs.reflow ? removeExcessLineBreaks(text) : text
  })

  onMount(async () => {
    const group = store.group(groupId)
    serverId = group?.serverId ?? serverParam ?? store.prefs.activeServerId ?? store.servers[0]?.id ?? null
    let cursor = 0

    if (replyTo) {
      try {
        const a = store.article?.id === replyTo ? store.article : await api.get<Article>(`articles/${replyTo}`, { markRead: false })
        reference = a
        serverId = a.serverId
        const fup = a.headers.followupTo.filter((g) => g.toLowerCase() !== 'poster')
        newsgroups = fup.length ? fup : a.headers.newsgroups.length ? a.headers.newsgroups : group ? [group.name] : []
        subject = replySubject(a.headers.subject)
        const names = new Map(a.attachments.map((x) => [x.id, x.filename]))
        const intro = t('On {date}, {name} wrote:', { date: longDate(a.headers.date), name: a.headers.fromName })
        body = intro + '\n' + quoteForReply(a.text, names) + '\n\n'
        cursor = body.length
      } catch (e) {
        error = (e as Error).message
      }
    } else if (group) {
      newsgroups = [group.name]
    }

    const sig = store.server(serverId)?.signature
    if (sig) body += (replyTo ? '\n\n' : '\n\n\n') + sig
    initialBody = body

    // Restore a draft
    try {
      const saved = localStorage.getItem(draftKey)
      if (saved) {
        const d = JSON.parse(saved)
        if (d.body && d.body !== initialBody) {
          subject = d.subject ?? subject
          body = d.body
          newsgroups = d.newsgroups ?? newsgroups
          store.toast(t('Draft restored.'))
        }
      }
    } catch {
      // storage not available
    }

    ready = true
    await tick()
    if (textarea) {
      textarea.focus()
      textarea.setSelectionRange(cursor, cursor)
      textarea.scrollTop = replyTo ? textarea.scrollHeight : 0
      if (replyTo) {
        // place caret below the quote but keep the view at the caret
        const before = body.substring(0, cursor)
        textarea.scrollTop = Math.max(0, (before.split('\n').length - 6) * 20)
      }
    }
  })

  let saveTimer: number | undefined
  $effect(() => {
    if (!ready) return
    const data = JSON.stringify({ subject, body, newsgroups })
    clearTimeout(saveTimer)
    saveTimer = window.setTimeout(() => {
      try {
        if (body !== initialBody) localStorage.setItem(draftKey, data)
      } catch {
        // ignore
      }
    }, 600)
  })
  onDestroy(() => clearTimeout(saveTimer))

  function clearDraft() {
    try {
      localStorage.removeItem(draftKey)
    } catch {
      // ignore
    }
  }

  function addGroup(name: string) {
    const n = name.trim().replace(/,$/, '')
    if (!n) return
    if (newsgroups.includes(n)) {
      store.toast(t('This newsgroup is already selected.'))
    } else {
      newsgroups = [...newsgroups, n]
    }
    groupInput = ''
  }

  function groupKey(e: KeyboardEvent) {
    if (e.key === 'Enter' || e.key === ',' || e.key === ' ') {
      e.preventDefault()
      addGroup(groupInput)
    } else if (e.key === 'Backspace' && groupInput === '' && newsgroups.length) {
      newsgroups = newsgroups.slice(0, -1)
    }
  }

  function addFiles(list: FileList | null) {
    if (!list) return
    files = [...files, ...Array.from(list)]
    if (fileInput) fileInput.value = ''
  }

  function goBack() {
    if (replyTo && groupId) router.back({ name: 'article', groupId, articleId: replyTo })
    else if (groupId) router.back({ name: 'group', groupId })
    else nav.up()
  }

  // System back gesture: ask before dropping a changed message (re-armed if the user keeps it)
  let backArmed = $state(0)
  $effect(() => {
    void backArmed
    if (body === initialBody && !files.length) return
    return onCloseRequest(async () => {
      await discard()
      backArmed++
    })
  })

  async function discard() {
    if (body !== initialBody || files.length) {
      if (!(await store.ask(t('Discard this message?')))) return
    }
    clearDraft()
    goBack()
  }

  async function send() {
    if (groupInput.trim()) addGroup(groupInput)
    if (!serverId) return
    sending = true
    error = null
    try {
      const fd = new FormData()
      fd.set('serverId', String(serverId))
      fd.set('newsgroups', newsgroups.join(','))
      fd.set('subject', subject)
      fd.set('body', body)
      if (reference && keepReference) fd.set('replyTo', String(reference.id))
      for (const f of files) fd.append('attachments[]', f, f.name)
      await api.post('post', fd)
      clearDraft()
      store.toast(t('Your message has been posted.'))
      const syncGroups = store.groups.filter((g) => g.serverId === serverId && newsgroups.includes(g.name)).map((g) => g.id)
      if (syncGroups.length) window.setTimeout(() => store.sync({ serverId: serverId!, groupIds: syncGroups, quiet: true }), 2500)
      goBack()
    } catch (e) {
      // The NNTP error for a rejected post already starts with "Posting failed: "; don't repeat it.
      const message = (e as Error).message
      error = message.startsWith(t('Posting failed: {error}', { error: '' })) ? message : t('Posting failed: {error}', { error: message })
    } finally {
      sending = false
    }
  }

  async function togglePreview() {
    if (groupInput.trim()) addGroup(groupInput)
    previewing = !previewing
    if (!previewing) {
      await tick()
      textarea?.focus()
    }
  }

  function onKey(e: KeyboardEvent) {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
      e.preventDefault()
      if (!sendDisabled) send()
    }
  }

  const sendDisabled = $derived(sending || !ready || !newsgroups.length && !groupInput.trim() || !subject.trim() || !server?.fromEmail)
</script>

<svelte:window onkeydown={onKey} />

<div class="compose">
  <header class="bar">
    <button class="icon-btn" aria-label={t('Discard')} title={t('Discard')} onclick={discard}><Icon name="close" /></button>
    <h1 class="grow truncate">{reference ? t('Reply') : t('Compose')}</h1>
    <button class="icon-btn" class:active={previewing} aria-pressed={previewing} aria-label={previewing ? t('Back to editing') : t('Preview')}
      title={previewing ? t('Back to editing') : t('Preview')} onclick={togglePreview} disabled={!ready}><Icon name={previewing ? 'edit' : 'eye'} /></button>
    <button class="icon-btn" aria-label={t('Attach file')} title={t('Attach file')} onclick={() => fileInput?.click()}><Icon name="attach" /></button>
    <button class="btn primary" onclick={send} disabled={sendDisabled} title="Ctrl+Enter">
      <Icon name="send" size={18} /> {t('Send')}
    </button>
  </header>

  <div class="form">
    {#if !ready}
      <div class="empty"><div class="spinner"></div></div>
    {:else if previewing}
      <div class="preview" role="region" aria-label={t('Preview')} style:--text-size={store.prefs.textSize + 'px'}>
        <p class="preview-note"><Icon name="eye" size={16} /> {t('Preview: this is how your message will look.')}</p>
        <h1 class="p-subject">{subject.trim() || '(no subject)'}</h1>
        <div class="p-meta">
          <div class="p-avatar" style:background={store.serverColor(serverId ?? undefined)} aria-hidden="true">
            {(server?.fromName || '?').trim().charAt(0).toUpperCase()}
          </div>
          <div class="grow p-meta-text">
            <div><strong>{server?.fromName}</strong>
              {#if server?.fromEmail && server.fromEmail !== server.fromName}<span class="p-email">&lt;{server.fromEmail}&gt;</span>{/if}
            </div>
            <div class="p-groups">{t('To:')} {newsgroups.join(', ') || '–'}</div>
          </div>
        </div>
        {#if reference && keepReference}
          <div class="p-reply"><Icon name="reply" size={16} /> {t('In reply to {name} ({date})', { name: reference.headers.fromName, date: shortDate(reference.headers.date) })}</div>
        {/if}
        <ArticleBody text={previewText} attachments={[]} articleId={0} mono={store.prefs.monoFont} />
        {#if files.length}
          <section class="p-files">
            <h3>{t('Attachments')} ({files.length})</h3>
            <ul>
              {#each files as f}
                <li><Icon name="attach" size={16} /> <span class="grow truncate">{f.name}</span> <span class="muted">{formatSize(f.size)}</span></li>
              {/each}
            </ul>
          </section>
        {/if}
      </div>
      {#if error}<p class="error-text err">{error}</p>{/if}
    {:else}
      {#if store.servers.length > 1 && !reference}
        <div class="row-field">
          <label for="server" class="lbl">{t('Server')}</label>
          <select id="server" class="select grow" bind:value={serverId}>
            {#each store.servers as s (s.id)}<option value={s.id}>{s.name}</option>{/each}
          </select>
        </div>
      {/if}

      {#if server && !server.fromEmail}
        <p class="warn">{t('Set your name and email address in the server settings before posting.')} <a href={'#/servers/' + server.id}>{t('Edit server')}</a></p>
      {:else if server}
        <p class="from">{t('Posting as {from}', { from: `${server.fromName} <${server.fromEmail}>` })}</p>
      {/if}

      {#if followupPoster && reference}
        <p class="warn">{t('The author requested replies by email.')}
          <a href={'mailto:' + (reference.headers.replyTo ?? reference.headers.fromEmail) + '?subject=' + encodeURIComponent(subject)}>{t('Reply by email')}</a></p>
      {/if}

      <div class="row-field chips-field">
        <span class="lbl">{t('To:')}</span>
        <div class="chips grow">
          {#each newsgroups as g (g)}
            {@const known = serverGroups.find((x) => x.name === g)}
            <span class="chip">
              {g}{#if known?.moderated}<em> ({t('moderated')})</em>{/if}
              <button aria-label={t('Delete')} onclick={() => (newsgroups = newsgroups.filter((x) => x !== g))}><Icon name="close" size={14} /></button>
            </span>
          {/each}
          <input class="chip-input" list="compose-groups" placeholder={newsgroups.length ? '' : t('Add newsgroup…')}
            bind:value={groupInput} onkeydown={groupKey} onblur={() => addGroup(groupInput)} autocapitalize="off" autocomplete="off" spellcheck="false" />
          <datalist id="compose-groups">
            {#each serverGroups as g (g.id)}<option value={g.name}></option>{/each}
          </datalist>
        </div>
      </div>

      <div class="row-field">
        <label for="subject" class="lbl">{t('Subject')}</label>
        <input id="subject" class="plain grow" bind:value={subject} maxlength="250" />
      </div>

      {#if reference && keepReference}
        <div class="reference">
          <span class="grow truncate">{t('Referenced article:')} <strong>{reference.headers.fromName}</strong> – {reference.headers.subject}</span>
          <button class="icon-btn" aria-label={t('Remove reference to article')} title={t('Remove reference to article')} onclick={() => (keepReference = false)}><Icon name="close" size={18} /></button>
        </div>
      {/if}

      <textarea class="body" bind:this={textarea} bind:value={body} spellcheck="true"></textarea>

      {#if files.length}
        <ul class="files">
          {#each files as f, i}
            <li>
              <Icon name="attach" size={18} />
              <span class="grow truncate">{f.name}</span>
              <span class="muted">{formatSize(f.size)}</span>
              <button class="icon-btn" aria-label={t('Remove attachment')} onclick={() => (files = files.filter((_, j) => j !== i))}><Icon name="close" size={18} /></button>
            </li>
          {/each}
        </ul>
        {#if totalSize > 4 * 1024 * 1024}<p class="warn">{formatSize(totalSize)}</p>{/if}
      {/if}
      {#if error}<p class="error-text err">{error}</p>{/if}
    {/if}
  </div>
  <input type="file" multiple bind:this={fileInput} onchange={(e) => addFiles((e.target as HTMLInputElement).files)} hidden />
</div>

<style>
  .compose { display: flex; flex-direction: column; height: 100%; background: var(--surface); }
  .bar {
    display: flex;
    align-items: center;
    gap: 6px;
    min-height: var(--topbar-h);
    padding: calc(6px + var(--safe-top)) 10px 6px 6px;
    border-bottom: 1px solid var(--border);
  }
  .bar h1 { font-size: 1.05rem; padding-left: 4px; }
  .form { flex: 1; display: flex; flex-direction: column; min-height: 0; max-width: 900px; width: 100%; margin: 0 auto; }
  .row-field {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 16px;
    border-bottom: 1px solid var(--border);
    min-height: 46px;
  }
  .lbl { color: var(--text-3); font-size: .9rem; min-width: 60px; }
  .plain { border: none; background: transparent; padding: 8px 0; outline: none; font-weight: 550; }
  .chips { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; padding: 4px 0; }
  .chip {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    padding: 3px 4px 3px 10px;
    border-radius: 14px;
    background: var(--accent-soft);
    color: var(--text);
    font-size: .88rem;
  }
  .chip em { color: var(--text-3); font-style: normal; font-size: .8rem; }
  .chip button { border: none; background: none; color: var(--text-2); cursor: pointer; padding: 2px; border-radius: 50%; display: flex; }
  .chip button:hover { background: rgba(0,0,0,.08); }
  .chip-input { flex: 1; min-width: 160px; border: none; background: transparent; outline: none; padding: 6px 0; }
  .from { margin: 0; padding: 8px 16px 0; font-size: .82rem; color: var(--text-3); }
  .warn { margin: 8px 16px 0; padding: 8px 12px; border-radius: var(--radius-sm); background: var(--accent-soft); font-size: .88rem; }
  .reference {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 8px 16px 0;
    padding: 4px 4px 4px 12px;
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    font-size: .85rem;
    color: var(--text-2);
  }
  .body {
    flex: 1;
    min-height: 240px;
    margin: 0;
    padding: 14px 16px;
    border: none;
    outline: none;
    resize: none;
    background: transparent;
    font-family: var(--mono);
    font-size: .93rem;
    line-height: 1.5;
  }
  .files { list-style: none; margin: 0; padding: 6px 12px; border-top: 1px solid var(--border); }
  .files li { display: flex; align-items: center; gap: 10px; padding: 2px 0 2px 6px; }
  .err { padding: 0 16px 12px; }
  .preview { flex: 1; overflow-y: auto; padding: 14px 20px 40px; }
  .preview-note {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 0 0 16px;
    padding: 6px 12px;
    border-radius: var(--radius-sm);
    background: var(--accent-soft);
    font-size: .85rem;
    color: var(--text-2);
  }
  .p-subject { font-size: 1.3rem; margin-bottom: 12px; overflow-wrap: anywhere; }
  .p-meta { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
  .p-meta-text { min-width: 0; overflow-wrap: anywhere; }
  .p-avatar {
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
  .p-email { color: var(--text-3); font-size: .9rem; }
  .p-groups { color: var(--text-3); font-size: .85rem; }
  .p-reply {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 14px;
    padding: 4px 10px;
    border-radius: 14px;
    background: var(--surface-2);
    color: var(--text-2);
    font-size: .85rem;
  }
  .p-files { margin-top: 20px; padding-top: 12px; border-top: 1px solid var(--border); }
  .p-files h3 { font-size: .9rem; margin: 0 0 6px; color: var(--text-2); }
  .p-files ul { list-style: none; margin: 0; padding: 0; }
  .p-files li { display: flex; align-items: center; gap: 8px; padding: 2px 0; font-size: .9rem; }
</style>
