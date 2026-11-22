<script lang="ts">
  import { api } from '../lib/api'
  import { t } from '../lib/i18n'
  import { parseBody } from '../lib/text'
  import type { Attachment } from '../lib/types'
  import Icon from './Icon.svelte'

  let { text, attachments, articleId, mono }: { text: string; attachments: Attachment[]; articleId: number; mono: boolean } = $props()

  // Quote level colours (same palette as the Android app's server colours)
  const QUOTE_COLORS = ['#3F51B5', '#43A047', '#F4511E', '#E91E63', '#1E88E5', '#546E7A', '#F44336']

  const blocks = $derived(parseBody(text))

  function attachment(id: number): Attachment | undefined {
    return attachments.find((a) => a.id === id)
  }
</script>

<div class="body" class:mono>
  {#each blocks as block}
    {#if block.kind === 'attachment'}
      {@const a = attachment(block.id)}
      {#if a}
        <a class="inline-att" href={api.url(`articles/${articleId}/attachments/${a.id}`, { download: !a.isImage })} target="_blank" rel="noopener">
          <Icon name={a.isImage ? 'image' : 'attach'} size={18} /> {t('Attachment')}: {a.filename}
        </a>
      {/if}
    {:else}
      <div class="block" class:signature={block.signature} class:quote={block.depth > 0}>
        {#each Array(block.depth) as _, level}
          <span class="bar" style:left={level * 12 + 'px'} style:background={QUOTE_COLORS[level % QUOTE_COLORS.length]}></span>
        {/each}
        <div class="lines" style:padding-left={block.depth * 12 + (block.depth > 0 ? 6 : 0) + 'px'}>
          {#each block.lines as segs}
            <div class="line">{#each segs as s}{#if s.kind === 'link'}<a href={s.href} target="_blank" rel="noopener noreferrer nofollow">{s.text}</a>{:else}{s.text}{/if}{/each}{#if segs.length === 1 && segs[0].kind === 'text' && segs[0].text === ''}&nbsp;{/if}</div>
          {/each}
        </div>
      </div>
    {/if}
  {/each}
</div>

<style>
  .body {
    font-size: var(--text-size, 15px);
    line-height: 1.55;
    overflow-wrap: anywhere;
    color: var(--text);
  }
  .body.mono { font-family: var(--mono); font-size: calc(var(--text-size, 15px) * .92); line-height: 1.45; }
  .line { white-space: pre-wrap; min-height: 1.2em; }
  .block { position: relative; }
  .block.quote { color: var(--text-2); margin: 2px 0; }
  .bar { position: absolute; top: 2px; bottom: 2px; width: 3px; border-radius: 2px; opacity: .8; }
  .signature { color: var(--text-3); font-size: .9em; }
  .inline-att {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin: 4px 0;
    padding: 6px 12px;
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    text-decoration: none;
    font-size: .9rem;
  }
  a { overflow-wrap: anywhere; }
</style>
