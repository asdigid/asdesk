'use strict';

const { spawn } = require('node:child_process');
const { timingSafeEqual } = require('node:crypto');
const http = require('node:http');

const header = 'x-asdig-mongoadmin-key';
const key = process.env.ASDIG_MONGOADMIN_KEY ?? '';
if (!/^[a-f0-9]{64}$/.test(key)) {
    throw new Error('Missing Mongoadmin gateway credential');
}
const expected = Buffer.from(key);

if (process.argv[2] === '--healthcheck') {
    fetch('http://127.0.0.1:8082/mongoadmin/api/ready', {
        headers: { [header]: key },
        signal: AbortSignal.timeout(3000),
    }).then(response => process.exit(response.ok ? 0 : 1)).catch(() => process.exit(1));
} else {
    const environment = { ...process.env, HOSTNAME: '127.0.0.1', PORT: '8081' };
    delete environment.ASDIG_MONGOADMIN_KEY;
    const mongonaut = spawn(process.execPath, ['server.js'], {
        env: environment,
        stdio: 'inherit',
    });

    const proxy = http.createServer((request, response) => {
        const supplied = Buffer.from(request.headers[header] ?? '');
        if (supplied.length !== expected.length || !timingSafeEqual(supplied, expected)) {
            response.writeHead(403, { 'Cache-Control': 'no-store', Connection: 'close' });
            response.end();
            return;
        }

        const headers = { ...request.headers, connection: 'close' };
        delete headers[header];
        const upstream = http.request({
            hostname: '127.0.0.1',
            port: 8081,
            method: request.method,
            path: request.url,
            headers,
        }, result => {
            response.writeHead(result.statusCode, result.headers);
            result.pipe(response);
        });
        upstream.on('error', () => {
            if (response.headersSent) {
                response.destroy();
                return;
            }
            response.writeHead(502, { 'Cache-Control': 'no-store' });
            response.end();
        });
        response.on('close', () => upstream.destroy());
        request.on('error', () => upstream.destroy());
        request.pipe(upstream);
    });

    mongonaut.on('error', error => {
        console.error('Could not start Mongonaut:', error.code);
        process.exit(1);
    });
    mongonaut.on('exit', code => process.exit(code ?? 1));
    for (const signal of ['SIGTERM', 'SIGINT']) {
        process.on(signal, () => mongonaut.kill(signal));
    }
    proxy.listen(8082, '0.0.0.0');
}
