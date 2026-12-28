import { PHP, loadPHPRuntime, setPhpIniEntries } from '@php-wasm/universal';
import * as loader from 'phpry-wasm-loader';

const asset = name => new URL(name, import.meta.url);

async function unpack(name) {
    const response = await fetch(asset(name));
    if (!response.ok || !response.body) throw new Error('Browser analyzer asset unavailable');
    return new Response(response.body.pipeThrough(new DecompressionStream('gzip')));
}

self.addEventListener('message', async ({ data: { source, largeInput } }) => {
    try {
        const [wasmBinary, files] = await Promise.all([
            unpack('runtime.wasm.gz').then(response => response.arrayBuffer()),
            unpack('analyzer.json.gz').then(response => response.json()),
        ]);
        const php = new PHP(await loadPHPRuntime(loader, { wasmBinary }));
        await setPhpIniEntries(php, {
            allow_url_fopen: '0',
            allow_url_include: '0',
            display_errors: '0',
            log_errors: '0',
            memory_limit: largeInput ? '512M' : '192M',
            output_buffering: '0',
            short_open_tag: '0',
        });
        for (const [path, content] of files) {
            php.mkdirTree('/phpry/' + path.slice(0, path.lastIndexOf('/')));
            php.writeFile('/phpry/' + path, content);
        }
        php.writeFile('/phpry/input.txt', source);

        self.postMessage({ type: 'ready' });
        const result = await php.runStream({ scriptPath: '/phpry/web/browser/analyze.php' });
        const reader = result.stdout.getReader();
        let total = 0;
        while (true) {
            const { done, value } = await reader.read();
            if (done) break;
            total += value.byteLength;
            if (total > 8 * 1024 * 1024) {
                self.postMessage({ type: 'error', error: 'output_limit' });
                return;
            }
            self.postMessage({ type: 'stdout', value });
        }
        if (await result.exitCode) throw new Error('Browser analyzer exited');
        self.postMessage({ type: 'end' });
    } catch (error) {
        console.error(error);
        self.postMessage({ type: 'error', error: 'browser_failed' });
    }
}, { once: true });
