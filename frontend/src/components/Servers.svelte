<script lang="ts">
  import { store } from '../lib/store.svelte'
  import { t } from '../lib/i18n'
  import { relativeTime } from '../lib/format'
  import Icon from './Icon.svelte'
  import PageHeader from './PageHeader.svelte'
</script>

<div class="page-wrap">
  <PageHeader title={t('Manage servers')}>
    {#snippet actions()}
      <a class="btn primary" href="#/servers/new"><Icon name="add" size={18} /> {t('Add server')}</a>
    {/snippet}
  </PageHeader>
  <div class="page">
    <div class="page-inner">
      {#if store.servers.length === 0}
        <div class="empty card">
          <Icon name="server" size={48} />
          <p>{t('Pretty empty in here, isn\'t it?')}<br />{t('Time to add your first server!')}</p>
          <a class="btn primary" href="#/servers/new"><Icon name="add" size={18} /> {t('Add server')}</a>
        </div>
      {:else}
        <ul class="list">
          {#each store.servers as s (s.id)}
            {@const count = store.groups.filter((g) => g.serverId === s.id).length}
            <li class="card">
              <span class="dot" style:background={s.color}></span>
              <a class="info grow" href={'#/servers/' + s.id}>
                <div class="name">{s.name}</div>
                <div class="muted small">{s.host}:{s.port} · {s.security.toUpperCase()} · {t('{n} newsgroups', { n: count })}</div>
                {#if s.lastSyncError}
                  <div class="error-text small">{t('Sync failed: {error}', { error: s.lastSyncError })}</div>
                {:else if s.lastSyncAt}
                  <div class="muted small">{t('Last sync: {time}', { time: relativeTime(s.lastSyncAt) })}</div>
                {/if}
              </a>
              <a class="icon-btn" href={'#/subscribe/' + s.id} title={t('Subscribe')} aria-label={t('Subscribe')}><Icon name="subscribe" /></a>
              <a class="icon-btn" href={'#/servers/' + s.id} title={t('Edit server')} aria-label={t('Edit server')}><Icon name="edit" /></a>
            </li>
          {/each}
        </ul>
      {/if}
    </div>
  </div>
</div>

<style>
  .page-wrap { display: flex; flex-direction: column; height: 100%; }
  .page { flex: 1; }
  .list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 10px; }
  .list li { display: flex; align-items: center; gap: 12px; padding: 12px 10px 12px 16px; }
  .dot { width: 14px; height: 14px; border-radius: 50%; flex: none; }
  .info { color: inherit; text-decoration: none; min-width: 0; }
  .name { font-weight: 650; }
  .small { font-size: .82rem; }
</style>
