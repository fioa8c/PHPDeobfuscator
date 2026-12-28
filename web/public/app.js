import { changedSpan, compareLines } from './diff.mjs';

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
    browser: { bytes: 2 * 1024 * 1024, lines: 120000, label: '2 MiB e 120.000 linhas' },
    server: { bytes: 256 * 1024, lines: 20001, label: '256 KiB e 20.001 linhas' },
};
const originalPreviewLines = 20001;
const apiEndpoint = document.querySelector('meta[name="phpry-api"]').content;
const browserWorker = document.querySelector('meta[name="phpry-browser-worker"]')?.content;
const mode = document.querySelector('#analysis-mode');
const browserAvailable = Boolean(browserWorker && globalThis.Worker && globalThis.WebAssembly && globalThis.DecompressionStream);
mode.value = browserAvailable ? 'browser' : 'server';
mode.hidden = !(browserAvailable && apiEndpoint);
let localFile;

function readyMessage() {
    if (mode.value === 'browser') {
        const encoding = localFile?.notUtf8 ? ' A visualização substitui bytes inválidos em UTF-8.' : '';
        return 'A análise roda neste navegador. Limite de ' + inputLimits.browser.label + '.' + encoding;
    }
    return apiEndpoint
        ? 'O código será enviado à API. Limite de 256 KiB por arquivo.'
        : 'A API de análise ainda está aguardando configuração.';
}

function inputLimitMessage(limits) {
    return 'Use até ' + limits.label + ' por análise.';
}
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

const categories = {
    code_exec: ['Execução de PHP', 'Verifique a origem do código passado para execução.', 3],
    os_exec: ['Comando do sistema', 'Revise como o comando e seus argumentos são construídos.', 3],
    dynamic_inc: ['Inclusão dinâmica', 'Verifique se o caminho vem de uma lista de arquivos permitidos.', 2],
    dispatch: ['Chamada dinâmica', 'Identifique quais funções ou métodos podem ser chamados.', 2],
    deser: ['Desserialização', 'Verifique se os dados têm origem confiável e se classes precisam ser instanciadas.', 2],
    file_write: ['Alteração de arquivo', 'Revise quem pode acionar a operação e quais caminhos podem ser alterados.', 2],
    network: ['Conexão de rede', 'Confirme os destinos possíveis e quais dados podem ser enviados.', 2],
    mail: ['Envio de e-mail', 'Confirme os destinatários e a origem dos campos da mensagem.', 2],
    header_inj: ['Cabeçalho dinâmico', 'Verifique como a aplicação valida o valor do cabeçalho.', 2],
    obfusc: ['Transformação de dados', 'Leia o conteúdo decodificado e como ele é usado.', 1],
};
const behaviorLabels = {
    user_meta: 'Lê metadados de usuário',
    option_read: 'Lê uma opção do site',
    remote_get: 'Faz uma requisição HTTP',
    remote_post: 'Envia uma requisição HTTP',
    http_request: 'Faz uma requisição HTTP',
    curl_transfer: 'Executa uma transferência cURL',
    network_connect: 'Abre uma conexão de rede',
    file_write: 'Grava dados em um arquivo',
    stream_write: 'Grava dados em um fluxo',
    file_delete: 'Remove um arquivo',
    file_move: 'Move ou renomeia um arquivo',
    file_copy: 'Copia um arquivo',
    file_permissions: 'Altera permissões de um arquivo',
    remote_body: 'Lê o corpo da resposta HTTP',
    remote_body_output: 'Escreve o corpo da resposta HTTP na página',
    page_head: 'Registra um callback no cabeçalho da página',
    page_footer: 'Registra um callback no rodapé da página',
    page_output: 'Escreve conteúdo na página',
    user_query: 'Intercepta a consulta de usuários',
    user_query_write: 'Altera a consulta de usuários',
    plugin_list: 'Filtra a lista de plugins',
    plugin_list_remove: 'Remove um item da lista de plugins',
    plugin_updates: 'Filtra informações de atualização de plugins',
    plugin_updates_remove: 'Remove entradas da lista de atualizações de plugins',
    user_counts: 'Filtra as visualizações da lista de usuários',
    user_counts_write: 'Altera valores nas visualizações da lista de usuários',
    hook: 'Registra um hook do WordPress',
};
const errors = {
    empty: 'Cole um trecho ou abra um arquivo PHP.',
    output_limit: 'O código decodificado excedeu o limite de saída. Analise um trecho menor.',
    timeout: 'A análise excedeu o limite de tempo. Tente um trecho menor.',
    analysis_failed: 'Não foi possível concluir a análise do código.',
    connection: browserAvailable
        ? 'A API não respondeu. O modo No navegador analisa o trecho localmente.'
        : 'Não foi possível acessar o serviço de análise.',
    blocked: 'A hospedagem recusou o envio antes da análise.',
    browser_failed: 'Não foi possível iniciar ou concluir a análise no navegador.',
    encoding: 'Abra um arquivo de texto com codificação UTF-8.',
    no_php: 'Inclua uma tag de abertura PHP no trecho.',
};

function setStatus(message, isError = false) {
    status.textContent = message;
    status.classList.toggle('error', isError);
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
        setStatus(steps[current].textContent + '…');
    }
}

function resetResults() {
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
    riskStatus.textContent = 'As sugestões de revisão aparecem após a análise estática.';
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
    filename.textContent = name;
    setStatus(readyMessage());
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
    const callsReplaced = changes.filter(change => change.kind === 'call').length;
    const valuesSimplified = changes.length - callsReplaced;
    const parts = [];
    if (callsReplaced) parts.push(callsReplaced + (callsReplaced === 1 ? ' chamada explicitada' : ' chamadas explicitadas'));
    if (valuesSimplified) parts.push(valuesSimplified + (valuesSimplified === 1 ? ' valor simplificado' : ' valores simplificados'));
    inferredChanges.textContent = parts.length ? parts.join(' · ') + ' por inferência estática' : '';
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
    setStatus(readyMessage());
    source.focus();
});

function describe(finding) {
    const [category, suggestion, base] = categories[finding.category] ?? ['Revisão manual', 'Revise o trecho e seus argumentos.', 2];
    const tainted = finding.note?.match(/(?:^|; )tainted by (.+)$/)?.[1];
    const priority = tainted && base === 2 ? 3 : base;
    return { category, suggestion, tainted, priority };
}

function groupCount(total, shown) {
    return shown < total ? shown + ' de ' + total : String(total);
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
        level.textContent = ['', 'Informativo', 'Revisar', 'Prioridade alta'][priority];
        summary.append(level);
    }

    const counts = [];
    if (group.views.original) counts.push(group.views.original + ' no original');
    if (group.views.decoded) counts.push(group.views.decoded + ' no decodificado');
    if (group.views.unlocated) counts.push(group.views.unlocated + ' sem linha');
    const count = document.createElement('span');
    count.className = 'occurrences';
    count.textContent = counts.join(' · ');
    summary.append(count);
    details.append(summary);

    const note = document.createElement('p');
    note.className = 'risk-note';
    note.textContent = description;
    if (group.inferred) note.append(' Destino inferido a partir dos valores de inicialização.');
    if (group.omittedLocations) note.append(' Mais ' + group.omittedLocations + ' locais omitidos.');
    if (note.textContent.trim()) details.append(note);

    const roles = { handle: 'abre conexão ou fluxo', configuration: 'configura a transferência', callback: 'operação no callback' };
    for (const { panel, line, context, role } of group.locations) {
        if (!Number.isInteger(line) || line < 1 || line > lineCounts[panel]) continue;
        const jump = document.createElement('button');
        jump.type = 'button';
        jump.className = 'jump';
        jump.textContent = (panel === 'decoded' ? 'Decodificado' : 'Original') + ' · linha ' + line;
        if (roles[role]) jump.textContent += ' · ' + roles[role];
        if (context) {
            jump.title = context === 'auto-exec' ? 'Escopo principal' : 'Em ' + context.replace(/^in-function:/, '');
        }
        jump.addEventListener('click', () => goToLine(panel, line));
        details.append(jump);
    }
    row.append(details);
    return row;
}

function renderAlert(finding, lineCounts) {
    const { category, suggestion, tainted, priority } = describe(finding);
    const evidence = tainted ? ' Possível fluxo de entrada externa via ' + tainted + '.' : '';
    return renderGroup(finding, lineCounts, category, finding.label, suggestion + evidence, priority);
}

function renderBehavior(group, lineCounts) {
    const destinations = {
        literal: 'Destino determinável pela análise estática.',
        dynamic: 'Destino calculado pelo código.',
        unknown: 'Destino indeterminado neste trecho.',
        stderr: 'O fluxo de destino é a saída de erros.',
        stdout: 'O fluxo de destino é a saída padrão.',
    };
    const modes = {
        append: 'Acrescenta dados ao final.',
        replace: 'Pode substituir o conteúdo existente.',
        create: 'Solicita a criação de um novo arquivo.',
    };
    const notes = [
        group.hook ? 'Registrado com ' + group.target + '().' : '',
        destinations[group.destination],
        group.method ? 'Método configurado como ' + group.method + '.' : '',
        group.body ? 'Configura dados para o corpo da requisição.' : '',
        group.conditional_body ? 'O corpo da requisição é configurado condicionalmente.' : '',
        modes[group.mode],
    ].filter(Boolean);
    return renderGroup(group, lineCounts, behaviorLabels[group.kind], group.hook ?? group.target, notes.join(' '));
}

function renderResult(result) {
    decoded = result.code;
    const original = localFile?.text ?? source.value;
    const lineCounts = renderComparison(original, decoded, result.changes ?? []);
    copy.disabled = Boolean(result.codeTruncated);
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
        riskStatus.textContent = 'A inspeção de riscos foi omitida porque o código excedeu o limite de análise.';
    } else if (result.inspectionPartial) {
        const messages = [result.inspectionFlowLimited === undefined
            ? 'Inspeção parcial. Foram verificadas chamadas e construções de risco, sem rastrear fluxos de dados.'
            : 'Inspeção parcial com rastreamento estático de possíveis fluxos de dados.'];
        if (result.inspectionBudgetReached) messages.push('O limite de análise deixou trechos sem inspeção.');
        if (result.inspectionFlowLimited) messages.push('O limite de rastreamento deixou alguns fluxos sem verificação.');
        if (result.alertCount === 0) messages.push('Nenhum alerta nos trechos inspecionados.');
        if (result.alertCount > ordered.length) messages.push('Exibindo ' + ordered.length + ' grupos de alertas.');
        riskStatus.textContent = messages.join(' ');
    } else if (result.alertCount === 0) {
        riskStatus.textContent = result.limitedLocations
            ? 'A análise do código decodificado teve cobertura limitada.'
            : 'Nenhum alerta identificado pelas regras estáticas.';
    } else {
        const messages = [];
        if (result.limitedLocations) messages.push('Alguns trechos decodificados podem aparecer sem uma linha clicável.');
        if (result.alertCount > ordered.length) messages.push('Exibindo ' + ordered.length + ' grupos de alertas.');
        riskStatus.textContent = messages.join(' ');
        riskStatus.hidden = messages.length === 0;
    }
    showProgress('done');
    const messages = [result.codeTruncated ? 'Prévia parcial do código decodificado.' : 'Análise concluída.'];
    if (original.split('\n', originalPreviewLines + 1).length > originalPreviewLines) {
        messages.push('A comparação mostra as primeiras 20.001 linhas do original.');
    }
    if (localFile?.notUtf8) messages.push('A análise usou os bytes originais do arquivo.');
    setStatus(messages.join(' '));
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
    setStatus(readyMessage());
});

form.addEventListener('submit', async event => {
    event.preventDefault();
    if (submit.disabled) return;
    resetResults();
    const inBrowser = mode.value === 'browser';
    const limits = inputLimits[mode.value];
    if (!inBrowser && localFile?.notUtf8) {
        setStatus(errors.encoding, true);
        return;
    }
    const code = localFile?.text ?? source.value;
    const bytes = localFile?.bytes.slice() ?? new TextEncoder().encode(code);
    const lines = code.split('\n', limits.lines + 1).length;
    const empty = code.trim() === '';
    if (empty || bytes.length > limits.bytes || lines > limits.lines) {
        setStatus(empty ? errors.empty : inputLimitMessage(limits), true);
        return;
    }

    lockInput(true);
    const largeInput = bytes.length > inputLimits.server.bytes || lines > inputLimits.server.lines;
    setStatus(inBrowser ? 'Preparando o analisador no navegador…' : 'Enviando código…');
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
            const syntax = terminal?.line > 0 ? 'Erro de sintaxe na linha ' + terminal.line + '.' : 'Erro de sintaxe no código PHP.';
            const failure = terminal?.error === 'input_limit' ? inputLimitMessage(limits) : errors[terminal?.error];
            setStatus(terminal?.error === 'syntax' ? syntax : (failure ?? errors.analysis_failed), true);
        }
    } catch {
        showProgress(null);
        setStatus(errors[inBrowser ? 'browser_failed' : 'connection'], true);
    } finally {
        lockInput(false);
    }
});

example.addEventListener('click', () => {
    replaceSource("<?php\n\n$name = base64_decode('cmV2aWV3LnR4dA==');\n$note = $_POST['note'];\nfile_put_contents($name, $note);\n", 'Exemplo PHP');
});
chooseFile.addEventListener('click', () => file.click());
file.addEventListener('change', async () => {
    const selected = file.files[0];
    file.value = '';
    if (!selected) return;
    const limits = inputLimits[mode.value];
    if (selected.size > limits.bytes) {
        setStatus(inputLimitMessage(limits), true);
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
        setStatus(errors.encoding, true);
    } finally {
        lockInput(false);
    }
});
source.addEventListener('input', () => {
    localFile = undefined;
    filename.textContent = 'Trecho PHP';
    resetResults();
    setStatus(readyMessage());
});
copy.addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(decoded);
        setStatus('Código decodificado copiado.');
    } catch {
        setStatus('Não foi possível copiar automaticamente. Selecione o código para copiá-lo.', true);
    }
});

lockInput(false);
setStatus(readyMessage());
