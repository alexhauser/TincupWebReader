<script lang="ts">
  import { t } from '../lib/i18n'
  import { store } from '../lib/store.svelte'
  import { onCloseRequest } from '../lib/closeRequest'

  // System back gesture closes the help (the component only exists while it is open)
  $effect(() => onCloseRequest(() => (store.helpOpen = false)))

  const shortcuts: [string[], string][] = [
    [['j'], 'Next article'],
    [['k'], 'Previous article'],
    [['n'], 'Next unread article'],
    [['Space'], 'Scroll down / next unread'],
    [['m'], 'Toggle read'],
    [['r'], 'Reply'],
    [['c'], 'Compose new post'],
    [['Shift', 'R'], 'Refresh'],
    [['/'], 'Focus search'],
    [['u', 'Esc'], 'Go back'],
    [['?'], 'Show this help'],
  ]
</script>

<div class="overlay" role="presentation" onclick={() => (store.helpOpen = false)}>
  <div class="panel card" role="dialog" aria-label={t('Keyboard shortcuts')} tabindex="-1" onclick={(e) => e.stopPropagation()} onkeydown={() => {}}>
    <h2>{t('Keyboard shortcuts')}</h2>
    <table>
      <tbody>
        {#each shortcuts as [keys, label]}
          <tr>
            <td>{#each keys as k, i}{#if i > 0}<span class="plus">{label === 'Go back' ? '/' : '+'}</span>{/if}<kbd>{k}</kbd>{/each}</td>
            <td>{t(label)}</td>
          </tr>
        {/each}
      </tbody>
    </table>
  </div>
</div>

<style>
  .overlay {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, .4);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 200;
    padding: 16px;
  }
  .panel { width: min(420px, 100%); box-shadow: var(--shadow-lg); }
  h2 { margin-bottom: 14px; }
  table { width: 100%; border-collapse: collapse; }
  td { padding: 6px 0; vertical-align: middle; }
  td:first-child { width: 120px; white-space: nowrap; }
  .plus { margin: 0 4px; color: var(--text-3); }
</style>
