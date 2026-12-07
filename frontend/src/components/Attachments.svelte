<script lang="ts">
  import { api } from '../lib/api'
  import { t } from '../lib/i18n'
  import { formatSize } from '../lib/text'
  import type { Attachment } from '../lib/types'
  import Icon from './Icon.svelte'
  import { onCloseRequest } from '../lib/closeRequest'

  let { attachments, articleId, showImages }: { attachments: Attachment[]; articleId: number; showImages: boolean } = $props()

  const images = $derived(showImages ? attachments.filter((a) => a.isImage) : [])
  let zoomed = $state<Attachment | null>(null)

  // System back gesture closes the zoomed image
  $effect(() => {
    if (zoomed) return onCloseRequest(() => (zoomed = null))
  })

  const src = (a: Attachment, download = false) => api.url(`articles/${articleId}/attachments/${a.id}`, { download })
</script>

{#if attachments.length > 0}
  <section class="attachments">
    <h3>{t('Attachments')} ({attachments.length})</h3>
    {#if images.length}
      <div class="images">
        {#each images as a (a.id)}
          <button class="thumb" onclick={() => (zoomed = a)} title={a.filename}>
            <img src={src(a)} alt={a.filename} loading="lazy" />
          </button>
        {/each}
      </div>
    {/if}
    <ul>
      {#each attachments as a (a.id)}
        <li>
          <Icon name={a.isImage ? 'image' : 'file'} size={20} />
          <span class="name truncate" title={a.filename}>{a.filename}</span>
          <span class="size">{formatSize(a.size)}</span>
          <a class="icon-btn" href={src(a, true)} download={a.filename} aria-label={t('Download')} title={t('Download')}><Icon name="download" size={20} /></a>
        </li>
      {/each}
    </ul>
  </section>
{/if}

{#if zoomed}
  <div class="lightbox" role="presentation" onclick={() => (zoomed = null)}>
    <img src={src(zoomed)} alt={zoomed.filename} />
    <div class="caption">{zoomed.filename} · <a href={src(zoomed, true)} download={zoomed.filename} onclick={(e) => e.stopPropagation()}>{t('Download')}</a></div>
  </div>
{/if}

<style>
  .attachments { margin-top: 26px; padding-top: 16px; border-top: 1px solid var(--border); }
  h3 { font-size: .9rem; color: var(--text-2); margin-bottom: 10px; }
  .images { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; margin-bottom: 12px; }
  .thumb {
    padding: 0;
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    overflow: hidden;
    background: var(--surface-2);
    aspect-ratio: 4 / 3;
    cursor: zoom-in;
  }
  .thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
  ul { list-style: none; margin: 0; padding: 0; }
  li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 4px 4px 4px 10px;
    border-radius: var(--radius-sm);
    color: var(--text-2);
  }
  li:hover { background: var(--hover); }
  .name { flex: 1; color: var(--text); }
  .size { font-size: .8rem; color: var(--text-3); }
  .lightbox {
    position: fixed;
    inset: 0;
    z-index: 300;
    background: rgba(0, 0, 0, .88);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 16px;
    cursor: zoom-out;
  }
  .lightbox img { max-width: 100%; max-height: calc(100% - 40px); object-fit: contain; }
  .caption { color: #ddd; margin-top: 10px; font-size: .9rem; }
  .caption a { color: #80cbc4; }
</style>
