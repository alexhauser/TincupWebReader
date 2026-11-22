<script lang="ts">
  import type { Snippet } from 'svelte'
  let { children }: { children: Snippet } = $props()
</script>

<div class="wrap">
  <div class="box">
    <div class="brand">
      <img src="./icons/icon-192.png" alt="" width="56" height="56" />
      <div>
        <div class="name">Tincup</div>
        <div class="sub">Web Reader</div>
      </div>
    </div>
    <div class="card">
      {@render children()}
    </div>
  </div>
</div>

<style>
  .wrap {
    height: 100%;
    overflow-y: auto;
    display: flex;
    align-items: flex-start;
    justify-content: center;
    padding: max(8vh, 24px) 16px 24px;
    background:
      radial-gradient(1200px 500px at 50% -200px, var(--accent-soft), transparent),
      var(--bg);
  }
  .box { width: 100%; max-width: 400px; }
  .brand { display: flex; align-items: center; gap: 14px; margin: 0 0 20px 4px; }
  .brand img { border-radius: 14px; box-shadow: var(--shadow); }
  .name { font-size: 1.5rem; font-weight: 750; letter-spacing: -.01em; }
  .sub { color: var(--text-3); margin-top: -3px; }
  .card { padding: 24px; box-shadow: var(--shadow); }
</style>
