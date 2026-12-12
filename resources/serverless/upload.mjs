// ServerOS: uploads a build to S3 with the upload form the panel made for
// this deploy (SERVEROS_S3_POST). The form only lets files go under this
// deploy's own folder; the build never holds the account's keys.
//   node upload.mjs site <dir> <prefix>   every file, with pretty-URL copies
//   node upload.mjs file <path> <key>     one file
import { readdir, readFile } from 'node:fs/promises';
import { extname, join, relative, sep } from 'node:path';

const form = JSON.parse(process.env.SERVEROS_S3_POST ?? '{}');
const [mode, source, target] = process.argv.slice(2);
const TYPES = {
    '.html': 'text/html; charset=utf-8',
    '.htm': 'text/html; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.js': 'text/javascript; charset=utf-8',
    '.mjs': 'text/javascript; charset=utf-8',
    '.json': 'application/json',
    '.map': 'application/json',
    '.txt': 'text/plain; charset=utf-8',
    '.xml': 'application/xml',
    '.svg': 'image/svg+xml',
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.gif': 'image/gif',
    '.webp': 'image/webp',
    '.avif': 'image/avif',
    '.ico': 'image/x-icon',
    '.woff': 'font/woff',
    '.woff2': 'font/woff2',
    '.ttf': 'font/ttf',
    '.otf': 'font/otf',
    '.wasm': 'application/wasm',
    '.pdf': 'application/pdf',
    '.mp4': 'video/mp4',
    '.webm': 'video/webm',
    '.webmanifest': 'application/manifest+json',
    '.zip': 'application/zip',
};
// Cached for a year only when the name changes with the content: Next.js's
// and Astro's build folders, a Vite-style name-<8 character hash>.ext, or a
// hex hash in the name (webpack, Gatsby). Anything else can change in place
// (assets/logo.png), so browsers check back after an hour.
const IMMUTABLE = [
    /(^|\/)_next\/static\//,
    /(^|\/)_astro\/.+[.-][A-Za-z0-9_-]{8}\.[a-z0-9]+$/,
    /(^|\/)assets\/[^/]+-[A-Za-z0-9_-]{8}\.[a-z0-9]+$/,
    /[.-][0-9a-f]{8,}\.[a-z0-9]+$/,
];
const hashed = (name) => IMMUTABLE.some((pattern) => pattern.test(name));

const type = (name) =>
    TYPES[extname(name).toLowerCase()] ?? 'application/octet-stream';
const cacheFor = (name) =>
    name.endsWith('.html')
        ? 'public, max-age=0, must-revalidate'
        : hashed(name)
          ? 'public, max-age=31536000, immutable'
          : 'public, max-age=3600';

async function put(key, body, contentType, cacheControl) {
    if (!key.startsWith(form.prefix))
        throw new Error(`${key} is outside this deploy's folder`);
    for (let attempt = 1; ; attempt++) {
        const data = new FormData();
        data.append('key', key);
        data.append('Content-Type', contentType);
        data.append('Cache-Control', cacheControl);
        for (const [name, value] of Object.entries(form.fields))
            data.append(name, value);
        data.append('file', new Blob([body], { type: contentType }));
        const response = await fetch(form.url, { method: 'POST', body: data });
        if (response.ok) return;
        const said = (await response.text()).slice(0, 300);
        if (
            attempt >= 4 ||
            (response.status < 500 && response.status !== 429)
        ) {
            throw new Error(
                `S3 turned down ${key}: ${response.status} ${said}`,
            );
        }
        await new Promise((r) => setTimeout(r, 1000 * attempt));
    }
}

async function* walk(dir) {
    for (const entry of await readdir(dir, { withFileTypes: true })) {
        const path = join(dir, entry.name);
        if (entry.isDirectory()) yield* walk(path);
        else if (entry.isFile() || entry.isSymbolicLink()) yield path;
    }
}

async function pool(items, size, work) {
    let next = 0;
    await Promise.all(
        Array.from({ length: size }, async () => {
            while (next < items.length) await work(items[next++]);
        }),
    );
}

if (mode === 'file') {
    await put(target, await readFile(source), type(source), 'no-cache');
    console.log(`Uploaded ${relative(process.cwd(), source)}`);
} else if (mode === 'site') {
    const jobs = [];
    for await (const path of walk(source)) {
        const name = relative(source, path).split(sep).join('/');
        jobs.push([target + name, path, name]);
        // Pretty addresses without a function at the edge: /about and /about/
        // for about.html or about/index.html.
        if (name.endsWith('/index.html')) {
            const dir = name.slice(0, -'/index.html'.length);
            jobs.push(
                [target + dir, path, name],
                [target + dir + '/', path, name],
            );
        } else if (
            name.endsWith('.html') &&
            name !== 'index.html' &&
            name !== '404.html'
        ) {
            jobs.push([target + name.slice(0, -5), path, name]);
        }
    }
    let done = 0;
    await pool(jobs, 8, async ([key, path, name]) => {
        await put(key, await readFile(path), type(name), cacheFor(name));
        if (++done % 100 === 0)
            console.log(`Uploaded ${done} of ${jobs.length}`);
    });
    console.log(`Uploaded ${jobs.length} objects`);
} else {
    throw new Error('Use: upload.mjs site <dir> <prefix> | file <path> <key>');
}
