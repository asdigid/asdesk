(() => {
    'use strict';
    function presentation(record) {
        const details = record.details || {};
        const facts = [['Name', record.name], ['Type', record.kind], ['Status', record.status]];
        if (record.kind === 'domain') facts.push(['Routing', details.routing || record.status]);
        if (record.kind === 'mailbox') facts.push(['Domain', details.domain || record.name.split('@')[1]], ['Quota', Math.ceil(Number(record.quota_bytes || 0) / 1048576) + ' MiB']);
        if (record.kind === 'alias') facts.push(['Forward to', details.destination || 'Not recorded']);
        return {facts, delegates: Array.isArray(details.delegates) ? details.delegates.filter(entry => entry && typeof entry.delegate === 'string').map(entry => ({delegate: entry.delegate, folders: Array.isArray(entry.folders) ? entry.folders : [], access: entry.access === 'write' ? 'write' : 'read', send_as: entry.send_as === true})) : []};
    }
    function render(record, choose, editable, webmailUrl) {
        const view = presentation(record), section = document.createElement('section');
        section.className = 'asdig-mail-resource-overview';
        const heading = document.createElement('h3');heading.textContent = 'Current settings';section.append(heading);
        const facts = document.createElement('dl');
        for (const [label, value] of view.facts) {const term = document.createElement('dt'), description = document.createElement('dd');term.textContent = label;description.textContent = String(value ?? 'Not recorded');facts.append(term, description);}
        section.append(facts);
        if (record.kind === 'domain') {
            const details=document.createElement('details'),summary=document.createElement('summary'),facts=document.createElement('dl');
            summary.textContent='Resource details';
            for(const [label,value] of [['Resource ID',record.id],['Domain',record.details?.domain||record.name]]){
                const term=document.createElement('dt'),description=document.createElement('dd');
                term.textContent=label;description.textContent=String(value??'Not recorded');facts.append(term,description);
            }
            details.append(summary,facts);section.append(details);
        }
        if (record.kind === 'mailbox') {
            const title = document.createElement('h4');title.textContent = 'Shared access';section.append(title);
            if (!view.delegates.length) {const empty = document.createElement('p');empty.textContent = 'No panel-managed delegates.';section.append(empty);}
            for (const entry of view.delegates) {
                const row = document.createElement('div'), text = document.createElement('p');row.className = 'asdig-mail-delegate-row';
                text.textContent = entry.delegate + ' · ' + (entry.folders || []).join(', ') + ' · ' + entry.access + (entry.send_as ? ' · Send as' : '');row.append(text);
                if (editable) for (const [label, action] of [['Update', 'mailbox_delegate_update'], ['Revoke', 'mailbox_delegate_revoke']]) {const button = document.createElement('button');button.type = 'button';button.textContent = label;button.addEventListener('click', () => choose(action, entry));row.append(button);}
                section.append(row);
            }
            const actions = document.createElement('div');
            actions.className = 'asdig-mail-overview-actions';
            if (editable && record.status === 'active') {
                const grant = document.createElement('button');
                grant.type = 'button';
                grant.textContent = 'Grant access';
                grant.addEventListener('click', () => choose('mailbox_delegate_update', null));
                actions.append(grant);
            }
            if (webmailUrl && record.status === 'active') {
                const webmail = document.createElement('a');
                webmail.href = webmailUrl;
                webmail.target = '_blank';
                webmail.rel = 'noopener noreferrer';
                webmail.className = 'asdig-mail-webmail-button';
                webmail.textContent = 'Open Webmail';
                actions.append(webmail);
            }
            if (actions.childElementCount) section.append(actions);
        }
        return section;
    }
    function renderSearchResults(data) {
        const section = document.createElement('section');section.className = 'client-mail-search-results';
        const title = document.createElement('h3');title.textContent = 'Search results';section.append(title);
        const rows = Array.isArray(data.messages) ? data.messages.filter(Array.isArray).slice(0, 50) : [];
        const summary = document.createElement('p');summary.textContent = (data.mailbox || 'Selected mailbox') + (data.folder ? ' · ' + data.folder : '') + ' · ' + rows.length + ' matching message' + (rows.length === 1 ? '' : 's');section.append(summary);
        if (!rows.length) {const empty = document.createElement('p');empty.textContent = 'No messages match these filters. Try another folder, a longer date range, or fewer filters.';section.append(empty);return section;}
        const wrapper = document.createElement('div');wrapper.className = 'client-mail-search-table';
        const table = document.createElement('table'), caption = document.createElement('caption'), head = document.createElement('thead'), heading = document.createElement('tr'), body = document.createElement('tbody');
        caption.textContent = 'Message metadata only · up to 50 results';table.append(caption);
        for (const label of ['UID', 'Received', 'Bytes', 'From', 'To', 'Subject']) {const cell = document.createElement('th');cell.scope = 'col';cell.textContent = label;heading.append(cell);}
        head.append(heading);table.append(head);
        for (const row of rows) {const entry = document.createElement('tr');for (let column = 0; column < 6; column++) {const cell = document.createElement('td');cell.textContent = String(row[column] ?? '—').slice(0, 500);entry.append(cell);}body.append(entry);}
        table.append(body);wrapper.append(table);section.append(wrapper);return section;
    }
    if (typeof module !== 'undefined' && module.exports) module.exports = {presentation, render, renderSearchResults};
    if (typeof window !== 'undefined') window.asdigMailOverview = {presentation, render, renderSearchResults};
})();
