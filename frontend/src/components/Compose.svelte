<script lang="ts">
  import { onDestroy, onMount, tick } from 'svelte'
  import { api } from '../lib/api'
  import { store } from '../lib/store.svelte'
  import { router } from '../lib/router.svelte'
  import { nav } from '../lib/nav.svelte'
  import { t } from '../lib/i18n'
  import { longDate } from '../lib/format'
  import { formatSize, quoteForReply, replySubject } from '../lib/text'
  import type { Article } from '../lib/types'
  import Icon from './Icon.svelte'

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
  let initialBody = ''
  let textarea: HTMLTextAreaElement | undefined = $state()
  let fileInput: HTMLInputElement | undefined = $state()

  const server = $derived(store.server(serverId))
  const draftKey = $derived(`tincup-draft:${replyTo ?? 'new'}:${groupId ?? serverParam ?? ''}`)
  const serverGroups = $derived(store.groups.filter((g) => g.serverId === serverId))
  const totalSize = $derived(files.reduce((n, f) => n + f.size, 0))
  const followupPoster = $derived(reference?.headers.followupTo.length === 1 && reference.headers.followupTo[0].toLowerCase() === 'poster')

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
    if (replyTo && groupId) router.go({ name: 'article', groupId, articleId: replyTo })
    else if (groupId) router.go({ name: 'group', groupId })
    else nav.up()
  }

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

  function onKey(e: KeyboardEvent) {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
      e.preventDefault()
      send()
    }
  }
</script>

<div class="compose">
  <header class="bar">
    <button class="icon-btn" aria-label={t('Discard')} title={t('Discard')} onclick={discard}><Icon name="close" /></button>
    <h1 class="grow truncate">{reference ? t('Reply') : t('Compose')}</h1>
    <button class="icon-btn" aria-label={t('Attach file')} title={t('Attach file')} onclick={() => fileInput?.click()}><Icon name="attach" /></button>
    <button class="btn primary" onclick={send} disabled={sending || !ready || !newsgroups.length && !groupInput.trim() || !subject.trim() || !server?.fromEmail} title="Ctrl+Enter">
      <Icon name="send" size={18} /> {t('Send')}
    </button>
  </header>

  <div class="form">
    {#if !ready}
      <div class="empty"><div class="spinner"></div></div>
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

      <textarea class="body" bind:this={textarea} bind:value={body} onkeydown={onKey} spellcheck="true"></textarea>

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
</style>
