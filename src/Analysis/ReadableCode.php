<?php

namespace PHPDeobfuscator\Analysis;

use PHPDeobfuscator\ExtendedPrettyPrinter;
use PHPDeobfuscator\Utils;
use PhpParser\Lexer\Emulative;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/** Source edits for the analysis view, with stable line numbers for findings. */
final class ReadableCode
{
    private Parser $parser;
    private array $edits = [];

    public function __construct(private string $source)
    {
        $lexer = new Emulative(['usedAttributes' => ['startLine', 'endLine', 'startFilePos', 'endFilePos']]);
        $this->parser = (new ParserFactory())->create(ParserFactory::PREFER_PHP7, $lexer);
    }

    public function parse(): array
    {
        return $this->parser->parse($this->source) ?? [];
    }

    public function nameCall(Expr\FuncCall $call, string $target): void
    {
        $start = $call->getStartFilePos();
        $nameStart = $call->name->getStartFilePos();
        $end = $call->name->getEndFilePos() + 1;
        $prefix = substr($this->source, $start, $nameStart - $start);
        if (!preg_match('/^[\s(]*$/D', $prefix)) {
            return;
        }

        // The parser excludes wrapping parentheses from the name expression.
        // Remove the matching wrappers while keeping the actual argument list.
        $wrappers = substr_count($prefix, '(');
        if ($wrappers > 32) {
            return;
        }
        if ($wrappers > 0) {
            $tail = substr($this->source, $end, $call->getEndFilePos() + 1 - $end);
            $pattern = '/\A(?:\s*\)){' . $wrappers . '}/';
            if (!preg_match($pattern, $tail, $match)) {
                return;
            }
            $end += strlen($match[0]);
        }
        $this->addEdit($start, $end, '\\' . $target, $call->getStartLine(), 'call');
    }

    public function reduceValue(Node $node, string $value): void
    {
        // Keep data-heavy or binary strings in their existing representation.
        if (strlen($value) > 240 || preg_match('/[^\x20-\x7e]/', $value)) {
            return;
        }
        $literal = (new ExtendedPrettyPrinter())->prettyPrintExpr(Utils::scalarToNode($value));
        $this->addEdit($node->getStartFilePos(), $node->getEndFilePos() + 1, $literal, $node->getStartLine(), 'value');
    }

    private function addEdit(int $start, int $end, string $replacement, int $line, string $kind): void
    {
        $old = substr($this->source, $start, $end - $start);
        // Skip commented expressions. The preview should retain analyst notes.
        if (str_contains($old, '/*') || str_contains($old, '//') || str_contains($old, '#')) {
            foreach (token_get_all('<?php ' . $old) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    return;
                }
            }
        }
        if ($start > 0) {
            $previous = $this->source[$start - 1];
            if (ctype_alnum($previous) || $previous === '_' || $previous === '\\' || ord($previous) >= 128) {
                $replacement = ' ' . $replacement;
            }
        }
        $lineBreaks = substr_count($old, "\n");
        $this->edits[] = [$start, $end, $replacement . str_repeat("\n", $lineBreaks), $line, $kind];
    }

    /** @return array{code: string, changes: array} */
    public function render(): array
    {
        usort($this->edits, static fn(array $a, array $b): int => [$a[0], -$a[1]] <=> [$b[0], -$b[1]]);
        $offset = 0;
        $code = '';
        $changes = [];
        foreach ($this->edits as [$start, $end, $replacement, $line, $kind]) {
            if ($start < $offset) {
                continue;
            }
            $code .= substr($this->source, $offset, $start - $offset) . $replacement;
            $offset = $end;
            $changes[] = ['line' => $line, 'kind' => $kind];
        }
        if (!$changes) {
            return ['code' => $this->source, 'changes' => []];
        }

        $code .= substr($this->source, $offset);
        try {
            $this->parser->parse($code);
        } catch (\PhpParser\Error $error) {
            return ['code' => $this->source, 'changes' => []];
        }
        return compact('code', 'changes');
    }
}
