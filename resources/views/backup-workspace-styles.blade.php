<style>
.cm-wrap{max-width:1120px}.cm-toolbar{display:flex;align-items:end;flex-wrap:wrap;gap:12px;margin-bottom:18px}.cm-toolbar label{flex:1;max-width:420px}.cm-toolbar select{width:100%}
#cm-root section{padding:18px;margin-bottom:16px}#cm-root h2{font-size:15px;margin:0 0 10px}
#cm-root .cm-note{font-size:12px;color:var(--color-text-secondary);line-height:1.6;margin:8px 0}
#cm-root .cm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:14px}
#cm-root label{display:grid;gap:5px}#cm-root label.cm-check{display:flex;align-items:center;gap:8px}
#cm-root input,#cm-root select,#cm-root textarea{width:100%}#cm-root input[type=checkbox]{width:auto}
#cm-root .cm-primary{background:var(--color-primary);color:var(--color-on-primary);border-color:var(--color-border)}
#cm-root button{padding:7px 12px;font-size:13px;font-weight:500}
#cm-root button:disabled{opacity:.5;cursor:wait}.cm-actions{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-top:14px}
#cm-root .cm-table{overflow:auto}#cm-root table{min-width:560px}#cm-root td{overflow-wrap:anywhere}
#cm-root td button{border:0;background:transparent;padding:3px 6px}
#cm-root .cm-error{color:var(--color-danger);background:var(--color-surface-subtle);border:1px solid var(--color-border);border-radius:6px;padding:10px}
#cm-root textarea{min-height:240px;font:13px/1.6 ui-monospace,monospace}
#cm-root dialog{border:1px solid var(--color-border);border-radius:9px;padding:20px;width:min(640px,calc(100% - 24px));max-height:85dvh;overflow:auto;background:var(--color-surface);color:var(--color-text)}
#cm-root dialog::backdrop{background:color-mix(in srgb, var(--color-overlay) 40%, transparent)}
#cm-root .cm-dialog-head{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:14px}
#cm-root progress{width:100%;height:9px;accent-color:var(--color-primary)}#cm-root details{font-size:12px;margin-top:12px}
#cm-root .cm-metric{font-size:23px;font-weight:600;color:var(--color-link)}
#cm-root pre{white-space:pre-wrap;overflow-wrap:anywhere;background:var(--color-surface-subtle);padding:10px;border-radius:4px;font-size:12px}
#cm-status{font-size:13px;margin-bottom:14px}#cm-root [hidden]{display:none!important}
#cm-review-contents{max-height:min(22rem,50vh);overflow:auto}
#cm-review-contents th{position:sticky;top:0;background:var(--color-surface-subtle)}
#cm-review-notes:not(:empty){margin:8px 0 14px}
#cm-root .cb-restore-choices{max-height:min(14rem,40vh);overflow:auto;overflow-wrap:anywhere}
#cm-root .cb-restore-choices > div + div{margin-top:4px}
#cm-root{max-width:1120px}#cm-root .cm-primary{background:var(--color-primary);border-color:var(--color-border)}#cm-root progress{accent-color:var(--color-primary)}#cm-root section{border:1px solid var(--color-border);border-radius:10px;background:var(--color-surface);padding:20px}#cm-root .cb-tabs{display:flex;gap:4px;overflow:auto;border-bottom:1px solid var(--color-border);margin-bottom:20px}#cm-root .cb-tabs button{border:0;border-radius:0;background:transparent;padding:12px;color:var(--color-text-secondary);white-space:nowrap}#cm-root .cb-tabs button[aria-current]{color:var(--color-link);border-bottom:2px solid var(--color-border);font-weight:600}#cm-root table{width:100%;border-collapse:collapse;text-align:left;font-size:13px}#cm-root :is(td,th){padding:10px 12px;border-bottom:1px solid var(--color-border)}#cm-root th{background:var(--color-surface-subtle);font-size:12px}#cm-root #cm-progress{width:min(560px,94vw)}#cm-root #cm-history a{color:var(--color-link);padding:4px 8px}#cm-root #cb-search{max-width:280px;font-size:13px}
#cm-root .cb-restore-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(150px,.7fr) minmax(0,1.2fr);gap:14px;align-items:end}#cm-root #cb-restore-account .cm-toolbar{display:flex;margin:0;align-items:end;gap:8px}#cm-root #cb-restore-account .cm-toolbar label{min-width:0;max-width:none}#cm-root .cb-restore-grid>.cm-actions{grid-column:1/-1}#cm-root .cb-operation-history>summary{font-size:13px;font-weight:600;cursor:pointer;padding:12px 0}#cm-root dialog h2{margin:0}@media(max-width:760px){#cm-root .cb-restore-grid{grid-template-columns:1fr}#cm-root #cb-restore-account .cm-toolbar{flex-wrap:nowrap}}
dialog[data-client-backup-dialog]{box-sizing:border-box;border:1px solid var(--color-border);border-radius:12px;padding:20px;background:var(--color-surface);color:var(--color-text);box-shadow:0 20px 60px color-mix(in srgb, var(--color-shadow) 14.9%, transparent);max-width:calc(100vw - 24px)!important;max-height:calc(100dvh - 32px)!important}dialog[data-client-backup-dialog]:not([open]){display:none!important}dialog[data-client-backup-dialog]::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}dialog[data-client-backup-dialog] .cm-dialog-head{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:16px}dialog[data-client-backup-dialog] h2{margin:0;font-size:16px;font-weight:600}dialog[data-client-backup-dialog] button{padding:7px 12px;font-size:13px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface)}dialog[data-client-backup-dialog] .cm-primary{background:var(--color-primary);border-color:var(--color-border);color:var(--color-on-primary)}dialog[data-client-backup-dialog] .cm-actions{display:flex;gap:10px;margin-top:16px}dialog[data-client-backup-dialog] progress{display:block;width:100%;height:9px;accent-color:var(--color-primary);margin:14px 0}dialog[data-client-backup-dialog] details{font-size:12px;margin-top:12px}dialog[data-client-backup-dialog] pre{font-size:12px;line-height:1.6;white-space:pre-wrap;overflow-wrap:anywhere;background:var(--color-surface-subtle);padding:12px;border-radius:6px}dialog[data-client-backup-dialog] [hidden]{display:none!important}
</style>
