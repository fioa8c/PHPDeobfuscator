import { build } from 'esbuild';
import { copyFile, mkdir, readFile, readdir, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { basename, dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';

const here = dirname(fileURLToPath(import.meta.url));
const repo = resolve(here, '../..');
const output = process.argv[2] ? resolve(process.argv[2]) : join(repo, 'dist');
const browser = join(output, 'browser');
const endpoint = process.env.PHPRY_API_URL?.trim() ?? '';
if (endpoint) {
    const url = new URL(endpoint);
    if (url.protocol !== 'https:' || !url.hostname || url.username || url.password
        || url.search || url.hash || !url.pathname.endsWith('/analyze.php')) {
        throw new Error('PHPRY_API_URL must be an HTTPS URL ending in /analyze.php');
    }
}
const require = createRequire(import.meta.url);
const runtimePackage = dirname(require.resolve('@php-wasm/web-8-4/package.json'));
const loader = join(runtimePackage, 'asyncify/php_8_4.js');
const wasmPath = (await readFile(loader, 'utf8')).match(/new URL\('\.\/([^']+\.wasm)', import\.meta\.url\)/)?.[1];
if (!wasmPath) throw new Error('Could not locate the pinned PHP WebAssembly binary');

const sources = [];
async function packagePhp(path) {
    const absolute = join(repo, path);
    if (path.endsWith('.php')) {
        sources.push([path, await readFile(absolute, 'utf8')]);
        return;
    }
    for (const entry of await readdir(absolute, { withFileTypes: true })) {
        const child = join(absolute, entry.name);
        if (entry.isDirectory() || entry.name.endsWith('.php')) {
            await packagePhp(relative(repo, child));
        }
    }
}

for (const path of ['src', 'vendor', 'web/analyze-source.php', 'web/report.php', 'web/browser/analyze.php']) {
    await packagePhp(path);
}

await mkdir(browser, { recursive: true });
const publicDir = join(repo, 'web/public');
for (const name of ['style.css', 'app.js', 'diff.mjs', 'messages.mjs']) {
    await copyFile(join(publicDir, name), join(output, name));
}
const html = (await readFile(join(publicDir, 'index.html'), 'utf8'))
    .replace('name="phpry-browser-worker" content=""', 'name="phpry-browser-worker" content="./browser/worker.mjs"')
    .replace('name="phpry-api" content="./analyze.php"', () => (
        'name="phpry-api" content="' + endpoint.replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;') + '"'
    ));
await writeFile(join(output, 'index.html'), html);
await Promise.all([
    writeFile(join(browser, 'runtime.wasm.gz'), gzipSync(await readFile(join(dirname(loader), wasmPath)))),
    writeFile(join(browser, 'analyzer.json.gz'), gzipSync(JSON.stringify(sources))),
    copyFile(join(runtimePackage, 'LICENSE'), join(browser, 'PHP-Wasm-LICENSE.txt')),
    build({
        entryPoints: [join(here, 'worker.mjs')],
        outfile: join(browser, 'worker.mjs'),
        bundle: true,
        format: 'esm',
        platform: 'browser',
        external: ['events', 'worker_threads'],
        alias: { 'phpry-wasm-loader': loader },
        legalComments: 'eof',
    }),
]);
console.log('Packaged ' + sources.length + ' PHP sources and the browser runtime in ' + basename(output));
