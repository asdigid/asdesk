<style>
.client-domain-modal.client-dns-record-modal { width: min(94vw, 680px); padding: 1rem; }
.client-dns-record-modal > header { display:flex; align-items:center; justify-content:space-between; gap:1rem; margin-bottom:.75rem; }
.client-dns-record-modal > header h2 { margin:0; font-size:1rem; }
.client-dns-record-modal > header button { border:0; background:none; padding:0 .375rem; min-width:2rem; min-height:2rem; color:inherit; font-size:1.125rem; }
.client-dns-record-modal [data-dns-edit-form] button[type="submit"] { background:var(--color-surface); color:var(--color-link); }

[data-client-domains] [hidden],.client-domain-modal [hidden]{display:none!important}.client-domain-heading{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap}.client-domain-heading h1{margin:0}.client-domain-heading p,.client-domain-note{font-size:12px;color:var(--customer-muted);margin:8px 0 16px}.client-domain-tabs{display:flex;gap:8px;flex-wrap:wrap;border-bottom:1px solid var(--customer-border);margin:20px 0}.client-domain-tabs a{padding:10px 14px;text-decoration:none}.client-domain-tabs a[aria-current]{border-bottom:2px solid var(--customer-accent);color:var(--customer-accent);font-weight:700}.client-domain-filters{display:flex;gap:14px;flex-wrap:wrap;align-items:end;border:1px solid var(--customer-border);padding:16px;border-radius:8px;margin-bottom:18px}.client-domain-filters label{display:grid;gap:5px;flex:1;min-width:130px}.customer-content .customer-primary,.client-domain-modal .customer-primary{background:var(--customer-accent);color:var(--color-on-primary);border-color:var(--customer-accent)}.client-domain-list{padding:0!important;overflow:hidden}.client-domain-table-scroll{overflow:auto}.client-domain-list td{max-width:260px;overflow-wrap:anywhere}.client-domain-list td small{display:block;color:var(--customer-muted)}.customer-content .client-domain-row{padding:0;border:0;background:transparent;text-align:left}.client-domain-pagination{padding:16px;display:flex;justify-content:space-between;gap:12px;font-size:12px}.client-domain-pagination>div{display:flex;gap:20px}
.client-domain-modal{position:fixed;inset:0;margin:auto;box-sizing:border-box;width:94vw;max-width:1440px;min-width:0;height:fit-content;transform:none;max-height:90vh;max-height:90dvh;padding:20px;border:1px solid var(--customer-border);border-radius:12px;color:inherit;background:var(--customer-table-surface, var(--color-surface));overflow:auto}.client-domain-modal:not([open]){display:none}.client-domain-modal::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}.client-domain-modal header{display:flex;justify-content:space-between;align-items:center;gap:16px;border-bottom:1px solid var(--customer-border);padding-bottom:12px;margin-bottom:16px}.client-domain-modal :is(h2,h3,h4){font-weight:600;margin:10px 0}.client-domain-modal button{border:1px solid var(--customer-border);border-radius:6px;padding:8px 14px;color:var(--customer-accent);background:var(--customer-table-surface, var(--color-surface));cursor:pointer}.client-domain-modal button:disabled{opacity:.5;cursor:not-allowed}.client-domain-modal :is(input:not([type=checkbox]):not([type=hidden]),select){display:block;width:100%;padding:8px 10px;border:1px solid var(--customer-border);border-radius:6px;margin:6px 0 12px;font:inherit;color:inherit;background:var(--client-domain-field-surface, var(--color-surface))}.client-domain-modal form+form,.client-domain-modal details{border-top:1px solid var(--customer-border);padding-top:16px;margin-top:20px}.client-domain-modal label{font-size:13px}.client-domain-form-grid,.client-domain-facts{display:grid;grid-template-columns:1fr 1fr;gap:14px}.client-domain-facts dt{font-size:11px;color:var(--customer-muted)}.client-domain-facts dd{margin:4px 0;font-size:13px;overflow-wrap:anywhere}.client-domain-checkbox{display:flex;align-items:center;gap:8px;margin:14px 0}.client-domain-danger summary{color:var(--client-domain-danger-text, var(--color-danger));font-weight:600;cursor:pointer}.client-domain-danger p{font-size:13px}.client-domain-modal [data-dialog-message]{color:var(--client-domain-danger-text, var(--color-text));white-space:pre-line}.client-domain-modal [data-domain-modal-body]{font-size:14px}
#customer-global-loader{position:fixed;inset:0;z-index:300;background:color-mix(in srgb, var(--color-primary) 70%, transparent);display:grid;place-content:center;justify-items:center;gap:20px;color:var(--color-on-primary);font-size:16px;font-weight:600}#customer-global-loader[hidden]{display:none!important}.customer-loader-spinner{width:64px;height:64px;border:6px solid color-mix(in srgb, var(--color-on-primary) 33.33%, transparent);border-top-color:white;border-radius:50%;animation:client-domain-spin .8s linear infinite}.customer-loader-text::after{content:'…';display:inline-block;width:1.5em;overflow:hidden;vertical-align:bottom;animation:client-domain-type 1.5s steps(4,end) infinite}@keyframes client-domain-spin{to{transform:rotate(360deg)}}@keyframes client-domain-type{from{width:0}to{width:1.5em}}
@media(max-width:600px){.client-domain-form-grid,.client-domain-facts{grid-template-columns:1fr}.client-domain-modal{padding:16px}}@media(prefers-reduced-motion:reduce){.customer-loader-spinner,.customer-loader-text::after{animation:none}}
.client-create-preview-panel{display:grid;gap:7px;padding:16px;background:var(--customer-soft);border:1px solid var(--customer-border);border-radius:8px;margin:10px 0 18px}.client-create-preview-panel>span{font-size:11px;color:var(--customer-muted)}.client-create-preview-panel>span:not(:first-child){margin-top:10px}.client-create-preview-panel>strong{font-size:14px;color:var(--customer-accent);overflow-wrap:anywhere}.client-create-preview-panel>code{font-size:13px;overflow-wrap:anywhere}.client-create-preview-panel .client-domain-note{margin:6px 0 0}.client-create-scope-note{font-size:12px;color:var(--client-domain-warning-text, var(--color-text));background:var(--client-domain-warning-surface, var(--color-warning-bg));border:1px solid var(--client-domain-warning-border, var(--color-border));border-radius:8px;padding:12px;margin:16px 0}.client-create-actions{display:flex;gap:10px;flex-wrap:wrap}
.client-domain-form-grid>[data-addon-field]{grid-column:1/-1}

.customer-content .client-domain-filters{display:grid;grid-template-columns:minmax(0,2.9fr) repeat(4,minmax(0,1fr)) auto;gap:12px;align-items:end}.customer-content .client-domain-filters label{min-width:0;gap:6px;font-size:12px}.customer-content .client-domain-filters :is(input,select){box-sizing:border-box;width:100%;min-width:0;height:38px;margin:0;padding:8px 10px;font-size:13px;border:1px solid var(--color-border);border-radius:6px}.customer-content .client-domain-filters .client-domain-filter-reset{box-sizing:border-box;display:inline-flex;align-items:center;justify-content:center;height:38px;padding:8px 14px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:var(--customer-accent);font-size:13px;text-decoration:none;white-space:nowrap}.client-domain-filter-reset:hover{background:var(--customer-soft)}.client-domain-filter-reset:focus-visible{outline:2px solid var(--customer-accent);outline-offset:2px}@media(max-width:700px){.customer-content .client-domain-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.customer-content .client-domain-filters>label:first-of-type{grid-column:1/-1}}

.client-domain-list tr[data-domain-detail]{cursor:pointer}.client-domain-list tr[data-domain-detail]:hover{background:var(--customer-soft)}.client-domain-list tr[data-domain-detail]:focus-visible{outline:2px solid var(--customer-accent);outline-offset:-2px}
@media(max-width:640px){.client-domain-modal{width:96vw;max-height:94vh;max-height:94dvh}}

.client-domain-bulk-toolbar{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin:0 0 16px;padding:16px;border:1px solid var(--customer-border);border-radius:8px}.client-domain-bulk-toolbar small{color:var(--customer-muted)}.client-domain-bulk-toolbar label{margin:0}.client-domain-bulk-toolbar button:disabled{opacity:.45;cursor:not-allowed}.client-domain-bulk-list{padding-left:20px;max-height:40vh;overflow:auto}.client-domain-bulk-list li{padding:6px 0;overflow-wrap:anywhere}.client-domain-bulk-actions{display:flex;gap:12px;margin-top:18px}
.client-domain-bulk-progress-panel{display:grid;grid-template-columns:minmax(0,1fr) 18px;align-items:center;gap:10px 12px;margin:12px 0}.client-domain-bulk-progress-panel [data-bulk-progress-label]{grid-column:1/-1;margin:0;color:var(--customer-muted)}.client-domain-bulk-progress-panel progress{display:block;width:100%;height:10px;accent-color:var(--customer-accent)}.client-domain-bulk-spinner{width:16px;height:16px;border:2px solid var(--customer-border);border-top-color:var(--customer-accent);border-radius:50%;animation:client-domain-bulk-spin .8s linear infinite}.client-domain-bulk-spinner[hidden]{display:none}@keyframes client-domain-bulk-spin{to{transform:rotate(360deg)}}@media(prefers-reduced-motion:reduce){.client-domain-bulk-spinner{animation:none}}

.customer-content .client-domain-bulk-toolbar{gap:12px;padding:14px 16px;font-size:13px;line-height:20px}.customer-content .client-domain-bulk-toolbar label{display:inline-flex;flex:0 0 auto;align-items:center}.customer-content .client-domain-bulk-toolbar :is(select,button){box-sizing:border-box;height:34px;min-height:34px;margin:0;font-size:13px;line-height:20px;padding:6px 12px;border-radius:6px}.customer-content .client-domain-bulk-toolbar [data-client-domain-review]{font-weight:600}.customer-content .client-domain-bulk-toolbar [data-client-domain-clear]{padding:0;border:0;background:transparent;color:var(--customer-muted);font-weight:400}.customer-content .client-domain-bulk-toolbar [data-client-domain-clear]:hover{color:var(--customer-accent);filter:none}.customer-content .client-domain-bulk-toolbar small{font-size:11px;line-height:16px}

.client-domain-result-message{line-height:1.6;white-space:pre-line}.client-domain-result-actions{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:10px;border-top:1px solid var(--customer-border);padding-top:14px;margin-top:18px}.client-domain-result-details{white-space:pre-line;padding:12px;background:var(--customer-soft);border:1px solid var(--customer-border);border-radius:6px;margin-top:14px;font-size:13px}.client-domain-result-stage{display:flex;gap:8px;align-items:center;font-size:14px;color:var(--customer-accent)}.client-domain-result-stage::before{content:'';width:14px;height:14px;border:2px solid var(--color-border);border-top-color:var(--customer-accent);border-radius:50%;animation:client-domain-result-spin .9s linear infinite}@keyframes client-domain-result-spin{to{transform:rotate(360deg)}}@media(prefers-reduced-motion:reduce){.client-domain-result-stage::before{animation:none}}

[data-client-redirects]{border:1px solid var(--customer-border);border-radius:10px;padding:20px}
[data-redirect-progress]{display:block;width:min(100%,38rem);height:10px;margin:10px 0 16px;accent-color:var(--color-primary)}
[data-redirect-progress][hidden]{display:none}
.client-redirect-picker{max-width:38rem;margin:16px 0}.client-redirect-picker label{display:grid;gap:6px;min-width:0}
[data-client-redirects] label{font-size:13px}[data-client-redirects] label>select{margin-top:6px}
[data-client-redirects] :is(input:not([type=checkbox]),select){width:100%;min-width:0;box-sizing:border-box;padding:8px 10px;border:1px solid var(--color-border);border-radius:6px;font:inherit;font-size:13px;height:38px}
[data-client-redirects] [data-redirect-website]{margin-top:0;min-height:38px;height:auto}
[data-client-redirects] button{height:36px;border:1px solid var(--customer-border);border-radius:6px;padding:7px 12px;color:var(--customer-accent);background:var(--color-surface);font-size:13px;white-space:nowrap}
[data-client-redirects] button.customer-primary{background:var(--customer-accent);color:var(--color-on-primary);border-color:var(--customer-accent)}
[data-client-redirects] :is(button,fieldset):disabled{opacity:.55}
.client-redirect-rule{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr) 155px auto;gap:12px;align-items:end;margin:12px 0}
.client-redirect-actions{display:flex;flex-wrap:wrap;gap:10px;margin:16px 0}
@media(max-width:640px){.client-redirect-rule{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}}
html[data-client-theme="dark"] .client-domain-modal {
    --client-domain-field-surface: var(--color-surface-subtle);
    --client-domain-warning-text: var(--color-warning);
    --client-domain-warning-surface: var(--color-surface-subtle);
    --client-domain-warning-border: var(--color-border);
    --client-domain-danger-text: var(--color-danger);
}
html[data-client-theme="dark"] body[data-customer-role="client"] :is([data-client-domains], .client-domain-modal) button.customer-primary {
    background-color: var(--color-primary) !important;
    border-color: var(--color-border) !important;
    color: var(--color-on-primary) !important;
}
.client-domain-modal input[type=checkbox] {
    accent-color: var(--customer-accent);
}
@supports (appearance: base-select) and selector(::picker(select)) {
    [data-client-redirects] select,
    .client-domain-modal select:not([multiple]):is(:not([size]), [size="1"]) {
        display: inline-flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
    }
}

.customer-content .client-dns-zone-filters{grid-template-columns:minmax(0,1fr) auto auto auto;align-items:end}
.client-dns-zone-list tbody tr:nth-child(even){background:var(--color-surface-subtle)}
.client-dns-zone-list tbody th,.client-dns-zone-list tbody td{background:transparent;text-align:left}
.client-dns-zone-list tr[data-client-dns-zone-row]{cursor:pointer}
.client-dns-zone-list tr[data-client-dns-zone-row]:hover,.client-dns-zone-list tr[data-client-dns-zone-row]:focus-within{background:var(--color-row-hover)}
@media(max-width:700px){.customer-content .client-dns-zone-filters{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
