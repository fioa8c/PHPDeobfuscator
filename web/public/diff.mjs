// Anchor on unique, unchanged lines in order, then pair nearby changes.
export function compareLines(original, decoded) {
    const left = original.map(line => line.trim());
    const right = decoded.map(line => line.trim());
    const rows = [];

    function appendChunk(a, aEnd, b, bEnd) {
        while (a < aEnd && b < bEnd && left[a] === right[b]) {
            rows.push([a++, b++]);
        }
        let suffix = 0;
        while (a < aEnd - suffix && b < bEnd - suffix && left[aEnd - suffix - 1] === right[bEnd - suffix - 1]) {
            suffix++;
        }
        while (a < aEnd - suffix || b < bEnd - suffix) {
            rows.push([a < aEnd - suffix ? a++ : null, b < bEnd - suffix ? b++ : null]);
        }
        for (let index = 0; index < suffix; index++) {
            rows.push([aEnd - suffix + index, bEnd - suffix + index]);
        }
    }

    let a = 0;
    let b = 0;
    for (const [anchorA, anchorB] of anchors(left, right)) {
        appendChunk(a, anchorA, b, anchorB);
        rows.push([anchorA, anchorB]);
        a = anchorA + 1;
        b = anchorB + 1;
    }
    appendChunk(a, left.length, b, right.length);
    return rows;
}

function uniqueLines(lines) {
    const index = new Map();
    for (const [position, line] of lines.entries()) {
        if (line) index.set(line, index.has(line) ? -1 : position);
    }
    return index;
}

function anchors(left, right) {
    const rightIndex = uniqueLines(right);
    const pairs = [];
    for (const [line, position] of uniqueLines(left)) {
        const other = rightIndex.get(line);
        if (position >= 0 && other >= 0) pairs.push([position, other]);
    }

    // Longest increasing sequence of matching positions in the decoded pane.
    const tails = [];
    const previous = [];
    for (const [index, [, position]] of pairs.entries()) {
        let low = 0;
        let high = tails.length;
        while (low < high) {
            const middle = (low + high) >> 1;
            if (pairs[tails[middle]][1] < position) low = middle + 1;
            else high = middle;
        }
        previous[index] = low > 0 ? tails[low - 1] : -1;
        tails[low] = index;
    }

    const result = [];
    for (let index = tails.at(-1) ?? -1; index >= 0; index = previous[index]) {
        result.push(pairs[index]);
    }
    return result.reverse();
}

// The common prefix and suffix stay unmarked. Each returned index is in the
// original JavaScript string, including when the differing text is non-ASCII.
export function changedSpan(left, right) {
    const a = Array.from(left);
    const b = Array.from(right);
    const shortest = Math.min(a.length, b.length);
    let prefix = 0;
    let suffix = 0;
    while (prefix < shortest && a[prefix] === b[prefix]) prefix++;
    while (prefix + suffix < shortest && a[a.length - suffix - 1] === b[b.length - suffix - 1]) suffix++;
    const start = a.slice(0, prefix).join('').length;
    const endA = suffix ? left.length - a.slice(-suffix).join('').length : left.length;
    const endB = suffix ? right.length - b.slice(-suffix).join('').length : right.length;
    return [[start, endA], [start, endB]];
}
