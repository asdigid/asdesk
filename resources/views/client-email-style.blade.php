<style>
.client-mail-heading{display:flex;justify-content:space-between;align-items:center;gap:16px}.client-mail h1{font-size:20px;font-weight:600;margin:0}.client-mail h2{font-size:16px;font-weight:600}.client-mail-heading p,.client-mail-note,.client-mail-tool-grid p{font-size:13px;color:var(--customer-muted)}.client-mail-tabs{display:flex;flex-wrap:wrap;gap:8px;border-bottom:1px solid var(--customer-border);margin:18px 0}.client-mail-tabs a{padding:10px 14px;text-decoration:none}.client-mail-tabs a[aria-current]{border-bottom:2px solid var(--customer-accent);font-weight:600;background:var(--customer-soft)}.client-mail-filters{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1.4fr) minmax(0,.7fr) auto;gap:12px;align-items:end;border:1px solid var(--customer-border);border-radius:8px;padding:16px;margin:20px 0}.client-mail-filters label{display:grid;gap:6px;min-width:0;font-size:12px}.customer-content .client-mail-filters :is(input,select),.customer-content .client-mail-reset{box-sizing:border-box;min-width:0;width:100%;height:38px;margin:0;padding:8px 12px;border:1px solid var(--color-border);border-radius:6px;font-size:13px}.customer-content .client-mail-reset{display:inline-flex;align-items:center;justify-content:center;text-decoration:none}.client-mail-table{padding:0!important;overflow:hidden}.client-mail-table>div{overflow-x:auto}.client-mail-table table{width:100%;text-align:left;border-collapse:collapse}.client-mail-table :is(td,th){padding:12px 16px;overflow-wrap:anywhere}.client-mail-table th{background:var(--color-surface-subtle);font-size:12px}.client-mail-table tbody tr:nth-child(even){background:var(--color-surface-subtle)}.client-mail-table tbody tr:hover{background:var(--customer-soft)}.client-mail-table footer{display:flex;justify-content:space-between;padding:16px;font-size:12px;border-top:1px solid var(--customer-border)}.client-mail-table footer>div{display:flex;gap:20px}.client-mail-tool-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px;margin-top:24px}.client-mail-tool-grid section{border:1px solid var(--customer-border);border-radius:8px;padding:20px}.client-mail-badge{display:inline-block;padding:3px 8px;background:var(--color-surface-subtle);border-radius:4px;font-size:12px}
.client-mail-dialog{position:fixed;inset:0;margin:auto;width:min(960px,94vw);box-sizing:border-box;max-height:90dvh;padding:20px;border:1px solid var(--customer-border);border-radius:12px;color:var(--color-text);background:var(--color-surface);overflow:auto}.client-mail-dialog:not([open]){display:none}.client-mail-dialog::backdrop{background:color-mix(in srgb, var(--color-overlay) 45%, transparent)}.client-mail-dialog header{display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--customer-border);padding-bottom:12px;margin-bottom:16px}.client-mail-dialog h2{font-weight:600}.client-mail-dialog button{padding:8px 14px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:var(--customer-accent)}.client-mail-dialog .customer-primary,.customer-content .client-mail .customer-primary{background:var(--customer-accent);color:var(--color-on-primary);border-color:var(--customer-accent)}.client-mail-form-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin:18px 0}.client-mail-dialog label{display:grid;gap:6px;font-size:13px}.client-mail-dialog :is([data-mail-field="local_part"],[data-mail-field="destination"]){align-content:start;grid-template-rows:auto 38px auto}.client-mail-dialog [data-mail-field="quota_mb"]{align-self:start}
.client-mail-dialog :is([data-mail-field="local_part"],[data-mail-field="destination"],[data-mail-field="quota_mb"]) input{box-sizing:border-box;height:38px;min-height:38px;margin:0;line-height:20px;padding:8px 12px}.client-mail-dialog :is(input,select){width:100%;min-width:0;padding:9px 12px;border:1px solid var(--color-border);border-radius:6px;font:inherit}.client-mail-dialog button:disabled{opacity:.5}.client-mail-form-actions{display:flex;gap:12px;margin-top:16px}.client-mail-dialog [data-mail-message]{white-space:pre-line;font-size:13px}.client-mail-password-fields{grid-column:1/-1}.client-mail-password-row{display:grid;grid-template-columns:1fr 1fr;gap:16px}.client-mail-dialog [data-mail-message]:not(:empty){padding:12px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface-subtle)}.client-mail-dialog [data-mail-message][data-failed="true"]{border-color:var(--color-danger);color:var(--color-danger);background:var(--color-danger-bg)}.client-mail-dialog [hidden]{display:none!important}
#client-email-loader{position:fixed;top:var(--mail-loader-y,50vh);left:var(--mail-loader-x,50vw);transform:translate(-50%,-50%);z-index:2147483000;display:grid;justify-items:center;gap:16px;width:min(200px,calc(100vw - 32px));padding:24px;border:1px solid var(--color-border);border-radius:12px;background:color-mix(in srgb, var(--color-primary) 70%, transparent);color:var(--color-on-primary);box-shadow:0 8px 30px color-mix(in srgb, var(--color-shadow) 12.16%, transparent);pointer-events:none;font-size:14px;font-weight:600}#client-email-loader[hidden]{display:none!important}.client-mail-spinner{width:64px;height:64px;border:4px solid color-mix(in srgb, var(--color-on-primary) 34.9%, transparent);border-top-color:white;border-radius:50%;animation:client-mail-spin .9s linear infinite}.client-mail-loader-label{font-family:ui-monospace,monospace;white-space:nowrap;animation:none}@keyframes client-mail-spin{to{transform:rotate(360deg)}}@keyframes client-mail-type{0%{clip-path:inset(0 100% 0 0)}25%,100%{clip-path:inset(0)}}@media(max-width:700px){.client-mail-filters{grid-template-columns:1fr 1fr}.client-mail-filters label:first-of-type{grid-column:1/-1}.client-mail-password-row,.client-mail-tool-grid,.client-mail-form-grid{grid-template-columns:1fr}.client-mail-heading{flex-wrap:wrap}}@media(prefers-reduced-motion:reduce){.client-mail-spinner,.client-mail-loader-label{animation:none}}
.client-mail-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}.client-mail-cards article{padding:16px;background:var(--customer-soft);border:1px solid var(--customer-border);border-radius:8px}.client-mail-cards strong{display:block;font-size:22px}.client-mail-record details{padding:12px;border-top:1px solid var(--customer-border)}.client-mail-record code{display:block;overflow-wrap:anywhere;white-space:pre-wrap}.client-mail-dialog textarea{min-height:100px;width:100%;padding:10px;border:1px solid var(--color-border);border-radius:6px}.client-mail-dialog .client-mail-checkbox{display:flex;align-items:center;gap:8px}.client-mail-dialog input[type=checkbox]{width:auto}.client-mail-note{white-space:pre-line}@media(max-width:700px){.client-mail-cards{grid-template-columns:1fr 1fr}}.client-mail [data-mail-list-operation] label{display:grid;gap:6px;font-size:13px}.client-mail [data-mail-list-operation] :is(input,select){padding:8px 12px;border:1px solid var(--color-border);border-radius:6px;width:100%;font:inherit}.client-mail-pagination{display:flex;gap:20px;padding:16px;font-size:12px}.client-mail-result-actions{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:10px;border-top:1px solid var(--customer-border);padding-top:14px;margin-top:18px}.client-mail-result-details{white-space:pre-line;padding:12px;background:var(--customer-soft);border:1px solid var(--customer-border);border-radius:6px;margin-top:14px;font-size:13px}.client-mail-result-stage{display:flex;gap:8px;align-items:center;font-size:14px;color:var(--customer-accent)}.client-mail-result-stage::before{content:'';width:14px;height:14px;border:2px solid var(--color-border);border-top-color:var(--customer-accent);border-radius:50%;animation:client-mail-spin .9s linear infinite}.client-mail-progress{width:100%;height:10px;margin:14px 0;accent-color:var(--customer-accent)}.client-mail-result-message{line-height:1.6;white-space:pre-line}.client-mail-result-message[data-failed="true"]{color:var(--color-danger)}@media(prefers-reduced-motion:reduce){.client-mail-result-stage::before{animation:none}}
.client-mail-section-title{margin:18px 0 12px}.client-mail-filters{background:var(--color-surface);border-radius:12px;grid-template-columns:repeat(3,minmax(0,1fr));padding:20px}.client-mail-filters .client-mail-reset{border:0;width:auto;justify-self:start;height:auto;padding:0;color:var(--customer-accent)}.client-mail-toolbar{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin:16px 0}.client-mail-toolbar:empty{display:none}.client-mail-export{margin-left:auto;padding:8px 12px;border:1px solid var(--customer-border);border-radius:6px;text-decoration:none;font-size:13px}.client-mail-table td{font-size:13px;border-top:1px solid var(--customer-border)}.client-mail-table td:first-child{min-width:160px}.client-mail-table td:nth-child(5){white-space:nowrap;font-size:12px}.client-mail-table td:last-child button{white-space:nowrap;font-size:12px;padding:6px 10px}.client-mail-pagination{display:flex;flex-wrap:wrap;gap:16px;margin-top:14px;padding:8px 12px;font-size:12px}@media(max-width:700px){.client-mail-filters{grid-template-columns:1fr 1fr}.client-mail-toolbar{align-items:stretch}.client-mail-export{margin-left:0}}
.client-forward-table tbody tr:nth-child(odd) > :is(th,td){background:var(--color-surface)}
.client-forward-table tbody tr:nth-child(even) > :is(th,td){background:var(--color-surface-subtle)}
.client-forward-table [data-client-forward-row]{cursor:pointer}
.client-forward-table [data-client-forward-row]:is(:hover,:focus-within) > :is(th,td){background:var(--color-row-hover)}
.customer-content .client-mail .client-forward-table button[data-client-forward-edit]{
    min-height:0;padding:0;border:0;border-radius:0;background:transparent;box-shadow:none;
    color:var(--color-link);text-align:left;overflow-wrap:anywhere
}
.customer-content .client-mail .client-forward-table button[data-client-forward-edit]:is(:hover,:focus-visible){text-decoration:underline}
.client-mail-table [data-mail-row]{cursor:pointer}.client-mail-table [data-mail-row]:focus-visible{outline:2px solid var(--customer-accent);outline-offset:-2px}
.customer-content .client-mail .client-mail-toolbar{display:flex;width:100%;justify-content:space-between;align-items:center;gap:12px}.customer-content .client-mail .client-mail-toolbar .client-mail-export{display:inline-flex;margin-left:auto;align-items:center;justify-content:center}.customer-content .client-mail .client-mail-filters .client-mail-reset{width:auto;height:auto;padding:0;border:0;justify-content:flex-start}
.client-mail-webmail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px;margin-top:18px}.customer-content .client-mail-webmail-card{padding:24px;border:1px solid var(--customer-border);border-radius:12px;background:var(--color-surface);display:flex;flex-direction:column;align-items:flex-start;gap:14px}.customer-content .client-mail-webmail-primary{border-color:var(--color-border)}.client-mail-webmail-card h3{font-size:16px;font-weight:600;margin:0}.client-mail-webmail-card p{margin:0;line-height:1.7}.client-mail-webmail-card a{display:inline-flex;margin:4px 0 0;padding:8px 12px;border-radius:6px;font-size:13px;text-decoration:none}@media(max-width:700px){.client-mail-webmail-grid{grid-template-columns:1fr}}
.customer-content .client-mail .client-mail-filters{grid-template-columns:minmax(0,1.4fr) minmax(0,1.2fr) minmax(0,1fr) minmax(0,.7fr) auto;align-items:end;gap:12px}.customer-content .client-mail .client-mail-filters .client-mail-reset{white-space:nowrap;min-height:38px;align-items:center}@media(max-width:640px){.customer-content .client-mail .client-mail-filters{grid-template-columns:repeat(2,minmax(0,1fr))}}
.customer-content .client-mail .client-mail-webmail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px}.customer-content .client-mail .client-mail-webmail-grid>section{display:flex;flex-direction:column;align-items:flex-start;gap:14px;padding:24px;margin:0;border-radius:12px}.customer-content .client-mail .client-mail-webmail-grid a{display:inline-flex;padding:8px 12px;border-radius:6px;text-decoration:none}.customer-content .client-mail .client-mail-webmail-grid a.customer-primary{background:var(--customer-accent);color:var(--color-on-primary)}@media(max-width:600px){.customer-content .client-mail .client-mail-webmail-grid{grid-template-columns:1fr!important}}

.customer-content .client-mail :is(button,.client-mail-export,.client-mail-webmail-card>a),.client-mail-dialog button{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:34px;padding:7px 12px;border:1px solid var(--customer-border);border-radius:6px;background:var(--color-surface);color:var(--customer-accent);font-size:13px;line-height:18px;font-weight:600;text-decoration:none;cursor:pointer;transition:background-color .15s,border-color .15s,box-shadow .15s;box-shadow:0 1px 2px color-mix(in srgb, var(--color-shadow) 4%, transparent)}
.customer-content .client-mail button.customer-primary,.customer-content .client-mail .client-mail-webmail-card>a.customer-primary,.client-mail-dialog button.customer-primary{background:var(--customer-accent);border-color:var(--customer-accent);color:var(--color-on-primary);box-shadow:0 2px 3px color-mix(in srgb, var(--color-shadow) 12%, transparent)}
.customer-content .client-mail :is(button,.client-mail-export,.client-mail-webmail-card>a):hover,.client-mail-dialog button:hover{filter:none;background:var(--customer-soft);border-color:var(--customer-accent)}
.customer-content .client-mail button.customer-primary:hover,.customer-content .client-mail .client-mail-webmail-card>a.customer-primary:hover,.client-mail-dialog button.customer-primary:hover{background:var(--customer-accent);filter:brightness(.94);color:var(--color-on-primary)}
.customer-content .client-mail button:disabled,.client-mail-dialog button:disabled{opacity:.5;cursor:not-allowed;box-shadow:none}
.customer-content .client-mail :is(button,.client-mail-export,.client-mail-webmail-card>a):focus-visible,.client-mail-dialog button:focus-visible{outline:2px solid var(--customer-accent);outline-offset:2px}
.customer-content .client-mail .client-mail-webmail-grid a{padding:7px 12px;font-size:13px;margin-top:4px}.client-mail-dialog .client-mail-form-actions,.client-mail-dialog .client-mail-result-actions{gap:10px}
@media(prefers-reduced-motion:reduce){.customer-content .client-mail :is(button,a),.client-mail-dialog button{transition:none}}
.client-mail-dialog .client-mail-sharing{margin:10px 0 4px}
.client-mail-dialog .asdig-mail-resource-overview {
    padding: 14px !important;
    margin: 14px 0;
    border: 1px solid var(--customer-border);
    border-radius: 8px;
    background-color: var(--color-surface-subtle);
    color: inherit;
}
html[data-client-theme="dark"] .client-mail-dialog .asdig-mail-resource-overview {
    background-color: var(--customer-table-surface, var(--color-surface));
}
.asdig-mail-resource-overview h3,.asdig-mail-resource-overview h4{font-size:14px;font-weight:600;margin:0 0 10px}
.asdig-mail-resource-overview h4{margin-top:16px}
.asdig-mail-resource-overview dl{display:grid;grid-template-columns:auto 1fr;gap:6px 16px;font-size:13px}
.asdig-mail-resource-overview dt{color:var(--customer-muted)}
.asdig-mail-resource-overview dd{margin:0;overflow-wrap:anywhere}
.asdig-mail-delegate-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;border-top:1px solid var(--customer-border);padding:10px 0}
.asdig-mail-delegate-row p{flex:1;min-width:160px;font-size:13px}
.asdig-mail-resource-overview button{margin-top:6px}
.client-mail-dialog .client-mail-search-results{margin:18px 0;padding:16px;border:1px solid var(--customer-border);border-radius:8px}.client-mail-search-results h3{font-weight:600;margin:0 0 8px}.client-mail-search-results p{margin:8px 0;font-size:13px}.client-mail-search-table{overflow-x:auto;margin-top:14px}.client-mail-search-table table{width:100%;min-width:680px;border-collapse:collapse;text-align:left;font-size:13px}.client-mail-search-table caption{text-align:left;color:var(--customer-muted);padding-bottom:10px}.client-mail-search-table :is(th,td){padding:10px 12px;border-bottom:1px solid var(--customer-border);vertical-align:top;overflow-wrap:anywhere;max-width:260px}.client-mail-search-table th{background:var(--color-surface-subtle);white-space:nowrap;font-weight:600}.client-mail-search-table tbody tr:nth-child(even){background:var(--color-surface-subtle)}
</style>

<style>
.client-mail-dialog .asdig-mail-overview-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 8px;
    margin-top: 6px;
}
.client-mail-dialog .asdig-mail-overview-actions button {
    margin-top: 0;
}
.client-mail-dialog .asdig-mail-webmail-button {
    box-sizing: border-box;
    display: inline-flex;
    align-items: center;
    min-height: 34px;
    padding: 7px 12px;
    border: 1px solid var(--customer-border);
    border-radius: 6px;
    background: var(--mail-dialog-surface, var(--color-surface));
    color: var(--mail-dialog-text, var(--color-text));
    font-size: 13px;
    font-weight: 600;
    line-height: 18px;
    text-decoration: none;
}
.client-mail-dialog .asdig-mail-webmail-button:hover {
    background: var(--customer-soft);
    color: var(--customer-accent);
}
.client-mail-dialog .asdig-mail-webmail-button:focus-visible {
    outline: 2px solid var(--customer-accent);
    outline-offset: 2px;
}
</style>

<style data-client-mail-density>
.customer-content .client-mail .client-mail-tabs{flex-wrap:nowrap;gap:0;overflow-x:auto;max-width:100%;margin:14px 0;scrollbar-width:thin}
.customer-content .client-mail .client-mail-tabs>a{flex:none;white-space:nowrap;padding:8px 10px;font-size:13px;gap:7px}
.customer-content .client-mail .client-mail-heading{gap:12px}
.customer-content .client-mail .client-mail-heading p{margin-top:4px}
.customer-content .client-mail .client-mail-filters{margin:14px 0;padding:12px;gap:10px}
.customer-content .client-mail .client-mail-filters label{gap:5px}
.customer-content .client-mail .client-mail-filters :is(input,select),.customer-content .client-mail .client-mail-reset{height:32px;min-height:32px;padding:5px 10px}
.customer-content .client-mail .client-mail-toolbar{margin:12px 0;gap:10px}
.customer-content .client-mail .client-mail-toolbar :is(button,a),.customer-content .client-mail .client-mail-heading button{padding:6px 10px;min-height:30px}
.customer-content .client-mail .client-mail-table :is(td,th){padding:8px 12px;font-size:13px;line-height:1.4}
.customer-content .client-mail .client-mail-table th{font-size:12px}
.customer-content .client-mail .client-mail-pagination{padding:10px 12px;font-size:12px}
.customer-content .client-mail .client-mail-tool-grid{gap:14px;margin-top:16px}
.customer-content .client-mail .client-mail-tool-grid section{padding:14px}
@media(min-width:901px){
body[data-customer-role="client"]:not([data-sidebar-collapsed]) .customer-sidebar{width:208px}
body[data-customer-role="client"]:not([data-sidebar-collapsed]) .customer-content{margin-left:208px}
}
@media(max-width:700px){
.customer-content .client-mail .client-mail-tabs>a{padding:9px 10px}
.customer-content .client-mail .client-mail-filters :is(input,select),.customer-content .client-mail .client-mail-reset{height:36px}
}
</style>

<style data-client-mail-timestamp>
body[data-customer-role="client"] .customer-content .client-mail .client-mail-table [data-mail-row]>td:nth-child(5){font-size:12px!important;font-weight:400;line-height:1.25rem;color:var(--customer-muted);white-space:nowrap;font-variant-numeric:tabular-nums}
</style>

<style>
body[data-customer-role="client"] .client-mail-dialog {
    --mail-dialog-surface: var(--color-surface);
    --mail-dialog-text: var(--color-text);
    --mail-dialog-primary-text: var(--color-on-primary);
    color-scheme: light;
    background-color: var(--mail-dialog-surface);
    color: var(--mail-dialog-text);
}
html[data-client-theme="dark"] body[data-customer-role="client"] .client-mail-dialog {
    --mail-dialog-surface: var(--customer-table-surface, var(--color-surface));
    --mail-dialog-text: var(--color-text);
    --mail-dialog-primary-text: var(--color-text);
    color-scheme: dark;
}
body[data-customer-role="client"] .client-mail-dialog :is(select, input, textarea, button) {
    background-color: var(--mail-dialog-surface);
    border-color: var(--customer-border);
    color: var(--mail-dialog-text);
}
body[data-customer-role="client"] .client-mail-dialog select option {
    background-color: var(--mail-dialog-surface);
    color: var(--mail-dialog-text);
}
body[data-customer-role="client"] .client-mail-dialog select option:is(:checked, :hover, :focus-visible):enabled,
body[data-customer-role="client"] .client-mail-dialog button:not(.customer-primary):enabled:hover {
    background-color: var(--customer-soft);
    color: var(--customer-accent);
}
body[data-customer-role="client"] .client-mail-dialog :is(select, input, textarea):focus-visible {
    outline: 2px solid var(--customer-accent);
    outline-offset: 2px;
}
body[data-customer-role="client"] .client-mail-dialog button.customer-primary {
    background-color: var(--customer-accent);
    border-color: var(--customer-accent);
    color: var(--mail-dialog-primary-text);
}
body[data-customer-role="client"] .client-mail-dialog [data-mail-message]:not(:empty):not([data-failed="true"]) {
    background-color: var(--customer-soft);
    border-color: var(--customer-border);
}
html[data-client-theme="dark"] body[data-customer-role="client"] .client-mail-dialog [data-mail-message][data-failed="true"] {
    background-color: var(--color-surface-subtle);
    border-color: var(--color-border);
    color: var(--color-text);
}
@supports selector(::picker(select)) {
    body[data-customer-role="client"] .client-mail-dialog select::picker(select) {
        background-color: var(--mail-dialog-surface);
        border-color: var(--customer-border);
        color: var(--mail-dialog-text);
    }
}
[data-mail-operation][data-operation="alias_update"] .client-mail-form-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
}
[data-mail-operation][data-operation="alias_update"] :is([data-client-mail-action-field], [data-mail-field="destination"]) {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
}
[data-mail-operation][data-operation="alias_update"] :is(select[name="action"], input[name="destination"]) {
    box-sizing: border-box;
    width: 100%;
    height: 42px;
    margin: 0;
}
@media (max-width: 640px) {
    [data-mail-operation][data-operation="alias_update"] .client-mail-form-grid { grid-template-columns: minmax(0, 1fr); }
}
.client-mail-password-row { align-items: start; }
.client-mail-password-row input { box-sizing: border-box; height: 38px; min-height: 38px; }
.client-mail-confirm-password { position: relative; }
.client-mail-dialog .client-mail-confirm-password input { padding-inline-end: 2.5rem; }
.client-mail-confirm-password [data-mail-password-mark] {
    position: absolute;
    inset-inline-end: .875rem;
    top: 50%;
    transform: translateY(-50%);
    font-weight: 700;
    pointer-events: none;
}
.client-mail-confirm-password [data-match="true"] { color: var(--color-text-green); }
.client-mail-confirm-password [data-match="false"] { color: var(--color-danger); }
.client-mail-dialog .client-mail-confirm-password input[aria-invalid="true"] { border-color: var(--color-danger); }
.client-email-overview-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin-top:22px}.client-email-overview-card{display:flex;min-height:220px;flex-direction:column;align-items:flex-start;padding:22px;border:1px solid var(--customer-border);border-radius:10px;background:var(--color-surface);color:var(--color-text);text-decoration:none;box-shadow:0 1px 2px color-mix(in srgb,var(--color-shadow) 2.35%,transparent);transition:border-color .15s ease,transform .15s ease,box-shadow .15s ease}.client-email-overview-card:hover{border-color:var(--customer-accent);transform:translateY(-2px);box-shadow:0 8px 20px color-mix(in srgb,var(--color-shadow) 7%,transparent)}.client-email-overview-card:focus-visible{outline:2px solid var(--customer-accent);outline-offset:3px}.client-email-overview-card h2{margin:16px 0 6px}.client-email-overview-card p{margin:0;color:var(--customer-muted);font-size:13px;line-height:1.6}.client-email-overview-icon{display:grid;width:40px;height:40px;place-items:center;border-radius:10px;background:var(--customer-soft);color:var(--customer-accent);font-size:20px}.client-email-overview-link{display:flex;gap:8px;align-items:center;margin-top:auto;padding-top:20px;color:var(--customer-accent);font-size:13px;font-weight:600}@media(max-width:900px){.client-email-overview-grid{grid-template-columns:1fr 1fr}}@media(max-width:600px){.client-email-overview-grid{grid-template-columns:1fr}.client-email-overview-card{min-height:180px}}
</style>
