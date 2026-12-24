(() => {
    'use strict';
    const fields = ['memory_limit', 'upload_max_filesize', 'post_max_size', 'max_execution_time', 'max_input_time', 'max_input_vars', 'display_errors', 'log_errors', 'expose_php'];
    window.asdigPhpIni = {
        format(settings) {
            return '; ASDIG managed PHP defaults\n; Supported directives only. Size values use M.\n' + fields.map(key => key + ' = ' + settings[key]).join('\n') + '\n';
        },
        parse(text) {
            if (typeof text !== 'string' || text.length > 16384) throw Error('INI text must be at most 16 KB.');
            const settings = {};
            for (const [index, original] of text.split(/\r?\n/).entries()) {
                const line = original.trim();
                if (!line || line.startsWith(';') || line.startsWith('#')) continue;
                const match = /^([a-z_]+)\s*=\s*(?:"([^"\r\n]*)"|'([^'\r\n]*)'|([^;#"'\r\n]*?))\s*(?:[;#].*)?$/.exec(line);
                if (!match || !fields.includes(match[1])) throw Error('Unsupported directive or syntax on line ' + (index + 1) + '. Use only the listed managed settings.');
                const key = match[1];
                if (Object.hasOwn(settings, key)) throw Error('Duplicate directive on line ' + (index + 1) + ': ' + key);
                let value = (match[2] ?? match[3] ?? match[4]).trim();
                if (['display_errors', 'log_errors', 'expose_php'].includes(key)) {
                    if (/^(on|1|true|yes)$/i.test(value)) value = 'On';
                    else if (/^(off|0|false|no)$/i.test(value)) value = 'Off';
                    else throw Error('Use On or Off for ' + key + '.');
                }
                settings[key] = value;
            }
            const missing = fields.filter(key => !Object.hasOwn(settings, key));
            if (missing.length) throw Error('Missing directives: ' + missing.join(', '));
            return settings;
        }
    };
})();
