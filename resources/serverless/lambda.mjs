// ServerOS: runs a Next.js standalone server inside AWS Lambda. The server
// starts once per instance on a local port; each request from the function
// URL (or CloudFront in front of it) is passed to it and the answer back.
import http from 'node:http';
import net from 'node:net';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const port = Number(process.env.SERVEROS_PORT ?? 3000);
process.env.PORT = String(port);
process.env.HOSTNAME = '127.0.0.1';

const listening = () =>
    new Promise((resolve) => {
        const socket = net.connect(port, '127.0.0.1');
        socket.once('connect', () => {
            socket.destroy();
            resolve(true);
        });
        socket.once('error', () => resolve(false));
    });

const started = (async () => {
    process.chdir(dirname(fileURLToPath(import.meta.url)));
    await import('./server.js');
    for (let i = 0; i < 400; i++) {
        if (await listening()) return;
        await new Promise((r) => setTimeout(r, 25));
    }
    throw new Error('The Next.js server didn’t start within 10 seconds.');
})();

const SKIP = new Set(['connection', 'keep-alive', 'transfer-encoding']);

export const handler = async (event) => {
    await started;
    const headers = { ...event.headers };
    if (event.cookies?.length) headers.cookie = event.cookies.join('; ');
    headers['x-forwarded-proto'] ??= 'https';
    headers['x-forwarded-host'] ??= headers.host;
    const body = event.body
        ? Buffer.from(event.body, event.isBase64Encoded ? 'base64' : 'utf8')
        : null;
    if (body) headers['content-length'] = String(body.length);
    const path =
        (event.rawPath ?? '/') +
        (event.rawQueryString ? `?${event.rawQueryString}` : '');

    const response = await new Promise((resolve, reject) => {
        const request = http.request(
            {
                host: '127.0.0.1',
                port,
                method: event.requestContext?.http?.method ?? 'GET',
                path,
                headers,
            },
            resolve,
        );
        request.on('error', reject);
        if (body) request.write(body);
        request.end();
    });
    const chunks = [];
    for await (const chunk of response) chunks.push(chunk);

    const out = {};
    const cookies = [];
    for (const [name, value] of Object.entries(response.headers)) {
        if (name === 'set-cookie') cookies.push(...[].concat(value));
        else if (!SKIP.has(name) && value !== undefined)
            out[name] = [].concat(value).join(', ');
    }

    return {
        statusCode: response.statusCode,
        headers: out,
        cookies,
        body: Buffer.concat(chunks).toString('base64'),
        isBase64Encoded: true,
    };
};
