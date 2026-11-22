<script lang="ts">
  import DOMPurify from 'dompurify'
  import { t } from '../lib/i18n'

  let { html }: { html: string } = $props()

  let frame: HTMLIFrameElement | undefined = $state()
  let height = $state(200)
  const blockedRemote = $derived(/<img[^>]+src=["']?https?:/i.test(html))

  DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A') {
      node.setAttribute('target', '_blank')
      node.setAttribute('rel', 'noopener noreferrer nofollow')
    }
  })

  const doc = $derived.by(() => {
    const clean = DOMPurify.sanitize(html, {
      WHOLE_DOCUMENT: false,
      FORBID_TAGS: ['form', 'input', 'button', 'textarea', 'select', 'iframe', 'object', 'embed', 'base', 'link', 'meta'],
      FORBID_ATTR: ['srcset'],
    })
    return `<!doctype html><html><head><meta charset="utf-8"><style>
      body{margin:0;padding:14px;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#1c2226;background:#fff;overflow-wrap:anywhere}
      img{max-width:100%;height:auto} pre{white-space:pre-wrap} table{max-width:100%}
      blockquote{margin:6px 0;padding-left:10px;border-left:3px solid #3F51B5;color:#4d5961}
    </style></head><body>${clean}</body></html>`
  })

  function measure() {
    try {
      const h = frame?.contentDocument?.documentElement?.scrollHeight
      if (h) height = Math.min(Math.max(h + 4, 60), 20000)
    } catch {
      // cross-origin (should not happen with allow-same-origin)
    }
  }
</script>

{#if blockedRemote}
  <p class="notice">{t('Remote content is blocked.')}</p>
{/if}
<!-- Scripts can never run: the sandbox has no allow-scripts and the page CSP forbids inline scripts. -->
<iframe
  bind:this={frame}
  title="HTML"
  sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
  srcdoc={doc}
  style:height={height + 'px'}
  onload={measure}
></iframe>

<style>
  iframe {
    width: 100%;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: #fff;
    display: block;
  }
  .notice { font-size: .8rem; color: var(--text-3); margin: 0 0 6px; }
</style>
