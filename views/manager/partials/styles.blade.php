{{-- Inlined so the module renders before any publish step. Plain, close to the 3.5 manager. --}}
<style>
    :root {
        --af-bg: #f5f6f7; --af-panel: #fff; --af-border: #dde1e6; --af-text: #2a2f35; --af-muted: #6b7280; --af-chip: #eef0f3;
        --af-accent: #3481bc; --af-accent-text: #fff; --af-ok: #1e7d47; --af-ok-soft: #e8f6ee; --af-warn: #a15c07; --af-warn-soft: #fef6e7;
        --af-danger: #c0392b; --af-danger-soft: #fdf3f2;
    }
    /* Inside evo-ui (Evolution 3.6+) the manager's theme, light or dark, drives the colours. */
    .af-evo {
        --af-bg: var(--color-base-200, #f5f6f7); --af-panel: var(--color-base-100, #fff); --af-border: var(--color-base-300, #dde1e6);
        --af-text: var(--color-base-content, #2a2f35); --af-muted: color-mix(in oklab, var(--color-base-content, #2a2f35) 62%, transparent);
        --af-chip: color-mix(in oklab, var(--color-base-content, #2a2f35) 9%, transparent);
        --af-accent: var(--color-primary, #3481bc); --af-accent-text: var(--color-primary-content, #fff);
        --af-ok: var(--color-success, #1e7d47); --af-ok-soft: color-mix(in oklab, var(--color-success, #1e7d47) 14%, transparent);
        --af-warn: var(--color-warning, #a15c07); --af-warn-soft: color-mix(in oklab, var(--color-warning, #a15c07) 14%, transparent);
        --af-danger: var(--color-error, #c0392b); --af-danger-soft: color-mix(in oklab, var(--color-error, #c0392b) 12%, transparent);
        min-height: 100vh;
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--af-bg); color: var(--af-text); font: 14px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
    .af-shell { padding: 1rem 1.5rem 3rem; max-width: 1400px; margin: 0 auto; color: var(--af-text); }
    .af-head h1 { margin: 0; font-size: 1.4rem; }
    .af-head p { margin: .1rem 0 1rem; }
    .af-muted, .af-note { color: var(--af-muted); }
    .af-note { font-size: .9rem; margin: 0 0 .75rem; }
    h2 { font-size: 1.1rem; margin: 1.5rem 0 .5rem; }
    h3 { font-size: 1rem; margin: 1rem 0 .4rem; }
    a { color: var(--af-accent); }
    .af-tabs { display: flex; flex-wrap: wrap; gap: .25rem; border-bottom: 1px solid var(--af-border); margin-bottom: 1rem; }
    .af-tab { padding: .55rem .9rem; color: var(--af-muted); text-decoration: none; border-bottom: 2px solid transparent; }
    .af-tab:hover { color: var(--af-text); }
    .af-tab[aria-current="page"] { color: var(--af-accent); border-bottom-color: var(--af-accent); font-weight: 600; }
    .af-alert { padding: .65rem .9rem; border-left: 3px solid; border-radius: 4px; margin: 0 0 1rem; }
    .af-alert p { margin: .3rem 0; }
    .af-ok { background: var(--af-ok-soft); border-color: var(--af-ok); }
    .af-info { background: var(--af-chip); border-color: var(--af-accent); }
    .af-warn { background: var(--af-warn-soft); border-color: var(--af-warn); }
    .af-error { background: var(--af-danger-soft); border-color: var(--af-danger); }
    .af-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: .75rem; }
    .af-card { background: var(--af-panel); border: 1px solid var(--af-border); border-radius: 6px; padding: .75rem 1rem; }
    .af-card h3 { margin: 0 0 .35rem; font-size: .95rem; }
    .af-card dl { display: grid; grid-template-columns: auto auto; gap: .1rem 1rem; margin: 0; }
    .af-card dd { margin: 0; text-align: right; font-variant-numeric: tabular-nums; }
    .af-table { width: 100%; border-collapse: collapse; background: var(--af-panel); border: 1px solid var(--af-border); }
    .af-table th, .af-table td { text-align: left; vertical-align: top; padding: .45rem .6rem; border-bottom: 1px solid var(--af-border); }
    .af-table th { background: var(--af-chip); font-weight: 600; white-space: nowrap; }
    .af-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
    .af-wrap { overflow-x: auto; }
    code, pre { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .82rem; }
    code { background: var(--af-chip); padding: .05rem .35rem; border-radius: 3px; word-break: break-all; }
    pre { background: var(--af-chip); padding: .6rem .8rem; border-radius: 4px; overflow-x: auto; white-space: pre-wrap; margin: .4rem 0; }
    .af-badge { display: inline-block; padding: .05rem .45rem; border-radius: 999px; font-size: .78rem; background: var(--af-chip); white-space: nowrap; }
    .af-badge.is-ok { background: var(--af-ok-soft); color: var(--af-ok); }
    .af-badge.is-warn { background: var(--af-warn-soft); color: var(--af-warn); }
    .af-badge.is-bad { background: var(--af-danger-soft); color: var(--af-danger); }
    .af-filters { display: flex; flex-wrap: wrap; gap: .5rem; align-items: flex-end; margin-bottom: .75rem; }
    .af-filters label, .af-form label { display: flex; flex-direction: column; gap: .15rem; font-size: .85rem; color: var(--af-muted); }
    .af-form { display: flex; flex-wrap: wrap; gap: .5rem; align-items: flex-end; margin: .4rem 0; }
    .af-form label.af-check { flex-direction: row; align-items: center; gap: .35rem; color: var(--af-text); }
    input[type=text], input[type=number], input[type=password], select, textarea { font: inherit; padding: .3rem .45rem; border: 1px solid var(--af-border); border-radius: 4px; background: var(--af-panel); color: var(--af-text); min-width: 9rem; }
    input.af-wide { min-width: 18rem; }
    .af-btn { font: inherit; padding: .32rem .8rem; border: 1px solid var(--af-accent); border-radius: 4px; background: var(--af-accent); color: var(--af-accent-text); cursor: pointer; text-decoration: none; display: inline-block; }
    .af-btn.is-plain { background: var(--af-panel); color: var(--af-accent); }
    .af-btn.is-danger { background: var(--af-danger); border-color: var(--af-danger); color: #fff; }
    details.af-act { margin: .2rem 0; }
    details.af-act > summary { cursor: pointer; color: var(--af-accent); }
    .af-help { font-size: .85rem; max-width: 60rem; overflow-wrap: anywhere; }
    .af-help > summary { padding: .35rem 0; }
    .af-help p, .af-help ul { margin: .3rem 0; }
    .af-help ul { padding-left: 1.2rem; }
    /* An action opened in a table row: its fields take the full width, the button its own line below them. */
    td details.af-act > .af-form { flex-direction: column; align-items: stretch; }
    td details.af-act > .af-form > label:not(.af-check) > :is(input, select, textarea) { width: 100%; box-sizing: border-box; }
    td details.af-act > .af-form > .af-btn { align-self: flex-start; }
    .af-pager { display: flex; gap: .75rem; align-items: center; margin: .6rem 0; }
    .af-small { font-size: .82rem; }
    .af-panel { background: var(--af-panel); border: 1px solid var(--af-border); border-radius: 6px; padding: .75rem 1rem; margin: 1rem 0; }
    .af-fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: .6rem 1rem; margin: .4rem 0 .8rem; }
    .af-tags { display: flex; flex-wrap: wrap; gap: .25rem; }
    .af-tags .af-badge { border: 0; color: var(--af-text); cursor: pointer; }
    .af-fields label, .af-field { display: flex; flex-direction: column; gap: .15rem; font-size: .85rem; color: var(--af-muted); }
</style>
