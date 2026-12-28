import { changedSpan, compareLines } from './diff.mjs';
import { formatNumber, preferredLanguage, setLanguage, t } from './messages.mjs';

const languageSelect = document.querySelector('#language');
const form = document.querySelector('#analysis');
const source = document.querySelector('#source');
const submit = document.querySelector('#submit');
const chooseFile = document.querySelector('#choose-file');
const file = document.querySelector('#file');
const example = document.querySelector('#example');
const filename = document.querySelector('#filename');
const copy = document.querySelector('#copy');
const output = document.querySelector('#output');
const decodedCode = document.querySelector('#decoded-code');
const originalOutput = document.querySelector('#original-output');
const originalCode = document.querySelector('#original-code');
const editOriginal = document.querySelector('#edit-original');
const diffSummary = document.querySelector('#diff-summary');
const inferredChanges = document.querySelector('#inferred-changes');
const emptyOutput = document.querySelector('#empty-output');
const status = document.querySelector('#status');
const riskStatus = document.querySelector('#risk-status');
const alerts = document.querySelector('#alerts');
const alertCount = document.querySelector('#alert-count');
const steps = [...document.querySelectorAll('[data-stage]')];
const inputLimits = {
    browser: { bytes: 2 * 1024 * 1024, lines: 120000, size: '2 MiB' },
    server: { bytes: 256 * 1024, lines: 20001, size: '256 KiB' },
};
const originalPreviewLines = 20001;
const apiEndpoint = document.querySelector('meta[name="phpry-api"]').content;
const browserWorker = document.querySelector('meta[name="phpry-browser-worker"]')?.content;
const mode = document.querySelector('#analysis-mode');
const browserAvailable = Boolean(browserWorker && globalThis.Worker && globalThis.WebAssembly && globalThis.DecompressionStream);
mode.value = browserAvailable ? 'browser' : 'server';
mode.hidden = !(browserAvailable && apiEndpoint);
let localFile;

const behaviorPanel = document.querySelector('#behavior-panel');
const behaviors = document.querySelector('#behaviors');
const behaviorCount = document.querySelector('#behavior-count');
const contextPanel = document.querySelector('#context-panel');
const contextItems = document.querySelector('#context-items');
const contextCount = document.querySelector('#context-count');
const callPanel = document.querySelector('#call-panel');
const calls = document.querySelector('#calls');
const callCount = document.querySelector('#call-count');
let decoded = '';
let selectedLine;
let codeLines = {};

const categoryPriorities = {
    code_exec: 3,
    os_exec: 3,
    dynamic_inc: 2,
    dispatch: 2,
    deser: 2,
    file_write: 2,
    file_readback: 1,
    network: 2,
    mail: 2,
    header_inj: 2,
    obfusc: 1,
};
let currentReport;
let statusMessage = readyMessage;

function readyMessage() {
    if (mode.value === 'browser') {
        const messages = [t('browserReady', inputLimits.browser)];
        if (localFile?.notUtf8) messages.push(t('invalidPreview'));
        return messages.join(' ');
    }
    return apiEndpoint ? t('serverReady', inputLimits.server) : t('serverUnavailable');
}

function setStatus(message, isError = false) {
    statusMessage = message;
    renderStatus();
    status.classList.toggle('error', isError);
}

function renderStatus() {
    status.textContent = typeof statusMessage === 'function' ? statusMessage() : t(statusMessage);
}

function setFilename(name, fallback = 'snippetName') {
    if (name === undefined) {
        filename.dataset.i18n = fallback;
        filename.textContent = t(fallback);
    } else {
        delete filename.dataset.i18n;
        filename.textContent = name;
    }
}

function counted(key, count) {
    return t(key + (count === 1 ? 'One' : 'Many'), { count });
}

function showProgress(stage) {
    const current = stage === 'done' ? steps.length : steps.findIndex(step => step.dataset.stage === stage);
    for (const [index, step] of steps.entries()) {
        step.classList.toggle('done', index < current);
        if (index === current) {
            step.setAttribute('aria-current', 'step');
        } else {
            step.removeAttribute('aria-current');
        }
    }
    if (current >= 0 && current < steps.length) {
        setStatus(() => t(steps[current].dataset.i18n) + '…');
    }
}

function resetResults() {
    currentReport = undefined;
    decoded = '';
    selectedLine = null;
    codeLines = {};
    decodedCode.replaceChildren();
    originalCode.replaceChildren();
    originalOutput.hidden = true;
    source.hidden = false;
    editOriginal.hidden = true;
    diffSummary.hidden = true;
    output.hidden = true;
    emptyOutput.hidden = false;
    copy.disabled = true;
    alerts.replaceChildren();
    behaviors.replaceChildren();
    calls.replaceChildren();
    behaviorPanel.hidden = true;
    contextPanel.hidden = true;
    contextPanel.open = false;
    callPanel.hidden = true;
    callPanel.open = false;
    alertCount.textContent = '';
    riskStatus.textContent = t('riskReady');
    riskStatus.hidden = false;
    showProgress(null);
}

function lockInput(locked) {
    source.readOnly = locked;
    submit.disabled = locked || (mode.value === 'browser' ? !browserAvailable : !apiEndpoint);
    mode.disabled = locked;
    chooseFile.disabled = locked;
    example.disabled = locked;
}

function replaceSource(code, name, selectedLocalFile = undefined) {
    localFile = selectedLocalFile;
    resetResults();
    source.value = code;
    setFilename(name, 'exampleName');
    setStatus(readyMessage);
}

function goToLine(panel, number) {
    const line = codeLines[panel]?.[number - 1];
    if (!line) return;
    selectedLine?.classList.remove('selected');
    selectedLine = line;
    line.classList.add('selected');
    line.focus({ preventScroll: true });
    line.scrollIntoView({ block: 'nearest', inline: 'nearest' });
}

function makeLine(text, index, style, span, inferred) {
    const line = document.createElement('span');
    line.className = 'line';
    if (index === null) {
        line.classList.add('line-gap');
        line.setAttribute('aria-hidden', 'true');
        return line;
    }
    line.tabIndex = -1;
    const number = document.createElement('span');
    number.className = 'line-number';
    number.textContent = index + 1;
    number.setAttribute('aria-hidden', 'true');
    line.append(number);
    if (inferred) line.classList.add('line-inferred');
    if (style) line.classList.add(style);
    if (span && span[0] !== span[1]) {
        const mark = document.createElement('mark');
        mark.textContent = text.slice(span[0], span[1]);
        line.append(text.slice(0, span[0]), mark, text.slice(span[1]));
    } else {
        line.append(text);
    }
    return line;
}

function renderComparison(original, rewritten, changes) {
    const before = original.split(/\r?\n/, originalPreviewLines);
    const after = rewritten.split(/\r?\n/);
    const inferred = new Set(changes.map(change => change.line));
    const fragments = [document.createDocumentFragment(), document.createDocumentFragment()];
    codeLines = { original: [], decoded: [] };

    for (const [left, right] of compareLines(before, after)) {
        const originalText = before[left] ?? '';
        const decodedText = after[right] ?? '';
        const changed = left === null || right === null || originalText.trim() !== decodedText.trim();
        const [spanBefore, spanAfter] = changed ? changedSpan(originalText, decodedText) : [];
        const wasInferred = inferred.has(right + 1) && right !== null;
        const beforeLine = makeLine(originalText, left, changed ? 'line-before' : null, spanBefore, wasInferred);
        const afterLine = makeLine(decodedText, right, changed ? 'line-after' : null, spanAfter, wasInferred);
        if (left !== null) codeLines.original[left] = beforeLine;
        if (right !== null) codeLines.decoded[right] = afterLine;
        fragments[0].append(beforeLine);
        fragments[1].append(afterLine);
    }

    originalCode.replaceChildren(fragments[0]);
    decodedCode.replaceChildren(fragments[1]);
    source.hidden = true;
    originalOutput.hidden = false;
    output.hidden = false;
    editOriginal.hidden = false;
    emptyOutput.hidden = true;
    copy.disabled = false;
    diffSummary.hidden = false;
    originalOutput.scrollTop = 0;
    output.scrollTop = 0;
    return { original: before.length, decoded: after.length };
}

for (const [from, to] of [[originalOutput, output], [output, originalOutput]]) {
    from.addEventListener('scroll', () => {
        if (matchMedia('(min-width: 661px)').matches && to.scrollTop !== from.scrollTop) {
            to.scrollTop = from.scrollTop;
        }
    });
}

editOriginal.addEventListener('click', () => {
    resetResults();
    setStatus(readyMessage);
    source.focus();
});

function describe(finding) {
    const category = Object.hasOwn(categoryPriorities, finding.category) ? finding.category : 'manual';
    const base = categoryPriorities[category] ?? 2;
    const tainted = finding.note?.match(/(?:^|; )tainted by (.+)$/)?.[1];
    const priority = tainted && base === 2 ? 3 : base;
    return { category, tainted, priority };
}

function groupCount(total, shown) {
    return shown < total ? t('groupCount', { shown, total }) : formatNumber(total);
}

function renderGroup(group, lineCounts, title, labelText, description = '', priority = null) {
    const row = document.createElement('li');
    const details = document.createElement('details');
    const summary = document.createElement('summary');
    const label = document.createElement('code');
    label.textContent = labelText;
    summary.append(title ? title + ' · ' : '', label);

    if (priority !== null) {
        const level = document.createElement('span');
        level.className = 'level';
        level.dataset.priority = priority;
        level.textContent = t('priority_' + priority);
        summary.append(level);
    }

    const counts = [];
    if (group.views.original) counts.push(t('occurrences_original', { count: group.views.original }));
    if (group.views.decoded) counts.push(t('occurrences_decoded', { count: group.views.decoded }));
    if (group.views.unlocated) counts.push(t('occurrences_unlocated', { count: group.views.unlocated }));
    const count = document.createElement('span');
    count.className = 'occurrences';
    count.textContent = counts.join(' · ');
    summary.append(count);
    details.append(summary);

    const note = document.createElement('p');
    note.className = 'risk-note';
    const notes = [description];
    if (group.inferred) notes.push(t('inferredTarget'));
    if (group.omittedLocations) notes.push(counted('omittedLocations', group.omittedLocations));
    note.textContent = notes.filter(Boolean).join(' ');
    if (note.textContent) details.append(note);

    for (const { panel, line, context, role } of group.locations) {
        if (!Number.isInteger(line) || line < 1 || line > lineCounts[panel]) continue;
        const jump = document.createElement('button');
        jump.type = 'button';
        jump.className = 'jump';
        const roleLabel = t('role_' + role);
        jump.textContent = t('line_' + panel, { line });
        if (roleLabel) jump.textContent += ' · ' + roleLabel;
        if (context) {
            jump.title = context === 'auto-exec' ? t('mainScope') : t('inContext', { context: context.replace(/^in-function:/, '') });
        }
        jump.addEventListener('click', () => goToLine(panel, line));
        details.append(jump);
    }
    row.append(details);
    return row;
}

function renderAlert(finding, lineCounts) {
    const { category, tainted, priority } = describe(finding);
    const readback = category === 'file_readback' && tainted?.includes('file transfer ');
    const notes = [t(readback ? 'suggestion_transfer_readback' : 'suggestion_' + category)];
    if (finding.note?.split('; ').includes('source and destination use concatenated paths')) {
        notes.push(t('concatenatedFilePaths'));
    }
    const directSources = [];
    for (const source of tainted?.split(', ') ?? []) {
        const persisted = source.match(/^persisted file ([a-z0-9_.-]+) from (.+)$/i);
        const dynamic = source.match(/^dynamic file (\$_(?:GET|POST)\[[a-z0-9_]+\]) from (.+)$/i);
        const transfer = source.match(/^file transfer (copy|rename|write)( temporary)? from (.+)$/);
        if (persisted) {
            notes.push(t('taintPersistedFile', {
                file: persisted[1],
                source: persisted[2] === 'request body (php://input)' ? t('taintRequestBody') : persisted[2],
            }));
        } else if (dynamic) {
            notes.push(t('taintDynamicFile', { selector: dynamic[1], source: dynamic[2] }));
        } else if (transfer) {
            const selection = transfer[3].match(/^request-selected file \((.+)\)$/);
            notes.push(t(transfer[2] ? 'taintTemporaryTransfer' : 'taintFileTransfer', {
                operation: t('taintFileOperation_' + transfer[1]),
                source: selection ? t('taintFileSelection', { input: selection[1] }) : transfer[3],
            }));
        } else {
            directSources.push(source);
        }
    }
    if (directSources.length) notes.push(t('taintEvidence', { source: directSources.join(', ') }));
    return renderGroup(finding, lineCounts, t('category_' + category), finding.label, notes.join(' '), priority);
}

function renderBehavior(group, lineCounts) {
    const notes = [
        group.hook && t('hookRegistration', { target: group.target }),
        t('destination_' + group.destination),
        group.method && t('configuredMethod', { method: group.method }),
        group.body && t('requestBody'),
        group.conditional_body && t('conditionalBody'),
        t('mode_' + group.mode),
    ].filter(Boolean);
    return renderGroup(group, lineCounts, t('behavior_' + group.kind), group.hook ?? group.target, notes.join(' '));
}

function renderReport({ result, lineCounts }) {
    const changes = result.changes ?? [];
    const callsReplaced = changes.filter(change => change.kind === 'call').length;
    const valuesSimplified = changes.length - callsReplaced;
    const parts = [];
    if (callsReplaced) parts.push(counted('callsReplaced', callsReplaced));
    if (valuesSimplified) parts.push(counted('valuesSimplified', valuesSimplified));
    inferredChanges.textContent = parts.length ? t('inferenceSummary', { summary: parts.join(' · ') }) : '';

    const ordered = [...result.alerts].sort((a, b) => describe(b).priority - describe(a).priority);
    alerts.replaceChildren(...ordered.map(finding => renderAlert(finding, lineCounts)));
    alertCount.textContent = groupCount(result.alertCount, ordered.length);

    behaviorPanel.hidden = result.behaviors.length === 0;
    behaviorCount.textContent = groupCount(result.behaviorCount, result.behaviors.length);
    behaviors.replaceChildren(...result.behaviors.map(group => renderBehavior(group, lineCounts)));
    const context = result.context ?? [];
    contextPanel.hidden = context.length === 0;
    contextCount.textContent = groupCount(result.contextCount ?? 0, context.length);
    contextItems.replaceChildren(...context.map(group => renderBehavior(group, lineCounts)));

    callPanel.hidden = result.calls.length === 0;
    callCount.textContent = groupCount(result.callCount, result.calls.length);
    calls.replaceChildren(...result.calls.map(group => renderGroup(group, lineCounts, '', group.target)));
    if (result.inspectionSkipped) {
        riskStatus.textContent = t('inspectionSkipped');
    } else if (result.inspectionPartial) {
        const messages = [t(result.inspectionFlowLimited === undefined ? 'inspectionPartial' : 'inspectionPartialWithFlow')];
        if (result.inspectionBudgetReached) messages.push(t('inspectionBudgetReached'));
        if (result.inspectionFlowLimited) messages.push(t('inspectionFlowLimited'));
        if (result.alertCount === 0) messages.push(t('noPartialAlerts'));
        if (result.alertCount > ordered.length) messages.push(t('visibleAlerts', { count: ordered.length }));
        riskStatus.textContent = messages.join(' ');
    } else if (result.alertCount === 0) {
        riskStatus.textContent = result.limitedLocations
            ? t('limitedCoverage')
            : t('noAlerts');
    } else {
        const messages = [];
        if (result.limitedLocations) messages.push(t('limitedLocations'));
        if (result.alertCount > ordered.length) messages.push(t('visibleAlerts', { count: ordered.length }));
        riskStatus.textContent = messages.join(' ');
    }
    riskStatus.hidden = !riskStatus.textContent;
}

function renderResult(result) {
    decoded = result.code;
    const original = localFile?.text ?? source.value;
    const lineCounts = renderComparison(original, decoded, result.changes ?? []);
    copy.disabled = Boolean(result.codeTruncated);
    currentReport = { result, lineCounts };
    renderReport(currentReport);
    showProgress('done');
    const previewLimited = original.split('\n', originalPreviewLines + 1).length > originalPreviewLines;
    const usedOriginalBytes = localFile?.notUtf8;
    setStatus(() => {
        const messages = [t(result.codeTruncated ? 'truncatedResult' : 'analysisDone')];
        if (previewLimited) messages.push(t('limitedPreview', { lines: originalPreviewLines }));
        if (usedOriginalBytes) messages.push(t('originalBytes'));
        return messages.join(' ');
    });
}

function applyLanguage(value, remember = false) {
    setLanguage(value, remember);
    document.documentElement.lang = value;
    languageSelect.value = value;
    for (const element of document.querySelectorAll('[data-i18n]')) {
        element.textContent = t(element.dataset.i18n);
    }
    for (const element of document.querySelectorAll('[data-i18n-label]')) {
        element.setAttribute('aria-label', t(element.dataset.i18nLabel));
    }
    renderStatus();
    if (currentReport) {
        const expanded = [...document.querySelectorAll('.report-list details')].map(details => details.open);
        renderReport(currentReport);
        document.querySelectorAll('.report-list details').forEach((details, index) => {
            details.open = expanded[index];
        });
    } else {
        riskStatus.textContent = t('riskReady');
    }
}

function setError(error, limits, line) {
    if (error === 'input_limit') {
        setStatus(() => t('inputLimit', limits), true);
    } else if (error === 'syntax' && line > 0) {
        setStatus(() => t('syntaxLine', { line }), true);
    } else {
        const key = error === 'connection' && browserAvailable ? 'error_connectionWithBrowser' : 'error_' + error;
        setStatus(t(key) ? key : 'error_analysis_failed', true);
    }
}

async function* readEvents(stream) {
    const reader = stream.pipeThrough(new TextDecoderStream()).getReader();
    let pending = '';
    try {
        while (true) {
            const { value, done } = await reader.read();
            if (done) break;
            const records = (pending + value).split('\n');
            pending = records.pop();
            for (const record of records) {
                if (record) yield JSON.parse(record);
            }
        }
        if (pending) yield JSON.parse(pending);
    } finally {
        await reader.cancel();
    }
}

async function* serverEvents(bytes) {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 80000);
    try {
        const response = await fetch(apiEndpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/octet-stream' },
            body: bytes,
            cache: 'no-store',
            signal: controller.signal,
        });
        if (response.status === 403) {
            yield { error: 'blocked' };
        } else if (!response.body || !response.headers.get('Content-Type')?.startsWith('application/x-ndjson')) {
            yield { error: 'connection' };
        } else {
            yield* readEvents(response.body);
        }
    } catch {
        yield { error: controller.signal.aborted ? 'timeout' : 'connection' };
    } finally {
        clearTimeout(timeout);
    }
}

async function* browserEvents(bytes, largeInput) {
    const worker = new Worker(browserWorker, { type: 'module' });
    let failure;
    let timeout;
    const stream = new ReadableStream({
        start(controller) {
            let finished = false;
            const stop = error => {
                if (finished) return;
                finished = true;
                failure = error;
                controller.close();
                worker.terminate();
            };
            timeout = setTimeout(() => stop('timeout'), 80000);
            worker.onerror = () => stop('browser_failed');
            worker.onmessage = ({ data }) => {
                if (data.type === 'ready') {
                    clearTimeout(timeout);
                    timeout = setTimeout(() => stop('timeout'), largeInput ? 45000 : 12000);
                } else if (data.type === 'stdout') {
                    controller.enqueue(data.value);
                } else {
                    stop(data.error);
                }
            };
            worker.postMessage({ source: bytes, largeInput }, [bytes.buffer]);
        },
    });
    try {
        yield* readEvents(stream);
        if (failure) yield { error: failure };
    } finally {
        clearTimeout(timeout);
        worker.terminate();
    }
}

mode.addEventListener('change', () => {
    resetResults();
    lockInput(false);
    setStatus(readyMessage);
});

form.addEventListener('submit', async event => {
    event.preventDefault();
    if (submit.disabled) return;
    resetResults();
    const inBrowser = mode.value === 'browser';
    const limits = inputLimits[mode.value];
    if (!inBrowser && localFile?.notUtf8) {
        setError('encoding');
        return;
    }
    const code = localFile?.text ?? source.value;
    const bytes = localFile?.bytes.slice() ?? new TextEncoder().encode(code);
    const lines = code.split('\n', limits.lines + 1).length;
    const empty = code.trim() === '';
    if (empty || bytes.length > limits.bytes || lines > limits.lines) {
        setError(empty ? 'empty' : 'input_limit', limits);
        return;
    }

    lockInput(true);
    const largeInput = bytes.length > inputLimits.server.bytes || lines > inputLimits.server.lines;
    setStatus(inBrowser ? 'startingBrowser' : 'sendingCode');
    try {
        let terminal;
        for await (const record of inBrowser ? browserEvents(bytes, largeInput) : serverEvents(bytes)) {
            if (record.stage) {
                showProgress(record.stage);
            } else {
                terminal = record;
            }
        }
        if (terminal?.result) {
            renderResult(terminal.result);
        } else {
            showProgress(null);
            setError(terminal?.error, limits, terminal?.line);
        }
    } catch {
        showProgress(null);
        setError(inBrowser ? 'browser_failed' : 'connection');
    } finally {
        lockInput(false);
    }
});

example.addEventListener('click', () => {
    replaceSource("<?php\n\n$name = base64_decode('cmV2aWV3LnR4dA==');\n$note = $_POST['note'];\nfile_put_contents($name, $note);\n");
});
chooseFile.addEventListener('click', () => file.click());
file.addEventListener('change', async () => {
    const selected = file.files[0];
    file.value = '';
    if (!selected) return;
    const limits = inputLimits[mode.value];
    if (selected.size > limits.bytes) {
        setError('input_limit', limits);
        return;
    }
    lockInput(true);
    try {
        const bytes = new Uint8Array(await selected.arrayBuffer());
        const inBrowser = mode.value === 'browser';
        let text;
        let notUtf8 = false;
        try {
            text = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bytes);
        } catch (error) {
            if (!inBrowser) throw error;
            text = new TextDecoder('utf-8', { ignoreBOM: true }).decode(bytes);
            notUtf8 = true;
        }
        replaceSource(text, selected.name, inBrowser ? { text, bytes, notUtf8 } : undefined);
    } catch {
        setError('encoding');
    } finally {
        lockInput(false);
    }
});
source.addEventListener('input', () => {
    localFile = undefined;
    setFilename();
    resetResults();
    setStatus(readyMessage);
});
copy.addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(decoded);
        setStatus('copied');
    } catch {
        setStatus('copyFailed', true);
    }
});

applyLanguage(preferredLanguage());
lockInput(false);
languageSelect.hidden = false;
languageSelect.addEventListener('change', () => applyLanguage(languageSelect.value, true));
