<?php

namespace PHPDeobfuscator\Analysis;

use PHPDeobfuscator\Utils;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** Evidence about callable names and selected behaviors in one source view. */
final class CallFindings
{
    private const WORDPRESS_HOOKS = [
        'wp_head' => 'page_head',
        'wp_footer' => 'page_footer',
        'pre_user_query' => 'user_query',
        'all_plugins' => 'plugin_list',
        'views_users' => 'user_counts',
    ];

    /** @return array{calls: array, behaviors: array} */
    public function inspect(array $tree, ?ReadableCode $readable = null): array
    {
        $facts = ['calls' => [], 'behaviors' => []];
        $finder = new NodeFinder();
        // This model has no namespace or import resolution.
        foreach ($tree as $node) {
            if ($node instanceof Stmt\Namespace_ || $node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
                return $facts;
            }
        }

        $values = new StaticValues($tree);
        $printedCalls = [];
        foreach ($finder->findInstanceOf($tree, Stmt\Echo_::class) as $echo) {
            foreach ($echo->exprs as $expr) {
                if ($expr instanceof Expr\FuncCall) {
                    $printedCalls[spl_object_id($expr)] = true;
                }
            }
        }
        foreach ($finder->findInstanceOf($tree, Expr\FuncCall::class) as $call) {
            if ($call->isFirstClassCallable()) {
                continue;
            }
            $indirect = !$call->name instanceof Node\Name;
            $target = $indirect ? $values->infer($call->name) : $call->name->toString();
            if (!is_string($target) || !preg_match('/^\\\\?[a-z_][a-z_0-9]*(?:\\\\[a-z_][a-z_0-9]*)*$/iD', $target)) {
                continue;
            }
            $target = strtolower(ltrim($target, '\\'));
            $line = $call->getStartLine();
            if ($indirect) {
                $facts['calls'][$target][] = $line;
                if ($readable !== null) {
                    $readable->nameCall($call, $target);
                    $literal = $values->infer($call);
                    if (is_string($literal)) {
                        $readable->reduceValue($call, $literal);
                    }
                }
            }
            $behavior = $this->wordpressBehavior($target, $call, $values, $finder);
            if ($behavior !== null) {
                if ($behavior['kind'] === 'remote_body' && isset($printedCalls[spl_object_id($call)])) {
                    $behavior['kind'] = 'remote_body_output';
                }
                $facts['behaviors'][] = $behavior + ['line' => $line, 'target' => $target, 'inferred' => $indirect];
            }
        }
        if ($readable !== null) {
            foreach ($finder->findInstanceOf($tree, Expr\CallLike::class) as $call) {
                if ($values->isDeclaredHelper($call)) {
                    $literal = $values->infer($call);
                    if (is_string($literal)) {
                        $readable->reduceValue($call, $literal);
                    }
                }
            }
        }
        return $facts;
    }

    private function wordpressBehavior(string $target, Expr\FuncCall $call, StaticValues $values, NodeFinder $finder): ?array
    {
        $api = [
            'get_user_meta' => 'user_meta',
            'get_option' => 'option_read',
            'wp_remote_get' => 'remote_get',
            'wp_remote_retrieve_body' => 'remote_body',
        ];
        if (isset($api[$target])) {
            return ['kind' => $api[$target]];
        }
        if (!in_array($target, ['add_action', 'add_filter'], true) || !Utils::hasPositionalArguments($call)
            || !isset($call->args[1])) {
            return null;
        }
        $hook = $values->infer($call->args[0]->value);
        if (!is_string($hook) || !preg_match('/^[a-z_][a-z_0-9-]{0,100}$/iD', $hook)) {
            return null;
        }
        $callback = $call->args[1]->value;
        $kind = self::WORDPRESS_HOOKS[$hook] ?? 'hook';
        if ($callback instanceof Expr\Closure) {
            $parameter = $callback->params[0]->var->name ?? null;
            $isParameter = static fn(Expr $expr): bool => is_string($parameter)
                && $expr instanceof Expr\Variable && $expr->name === $parameter;
            $isParameterElement = static fn(Expr $expr): bool => $expr instanceof Expr\ArrayDimFetch
                && $isParameter($expr->var);
            $kind = match ($kind) {
                'page_head', 'page_footer' => $finder->findFirstInstanceOf($callback->stmts, Stmt\Echo_::class) ? 'page_output' : $kind,
                'user_query' => $finder->findFirst($callback->stmts, static function (Node $node) use ($isParameter): bool {
                    return $node instanceof Expr\AssignOp\Concat && $node->var instanceof Expr\PropertyFetch
                        && $isParameter($node->var->var) && $node->var->name instanceof Node\Identifier
                        && $node->var->name->name === 'query_where';
                }) ? 'user_query_write' : $kind,
                'plugin_list' => $finder->findFirst($callback->stmts, static function (Node $node) use ($isParameterElement): bool {
                    return $node instanceof Stmt\Unset_ && (bool) array_filter($node->vars, $isParameterElement);
                }) ? 'plugin_list_remove' : $kind,
                'user_counts' => $finder->findFirst($callback->stmts, static function (Node $node) use ($isParameterElement): bool {
                    return $node instanceof Expr\Assign && $isParameterElement($node->var);
                }) ? 'user_counts_write' : $kind,
                default => $kind,
            };
        }
        return ['kind' => $kind, 'hook' => $hook];
    }
}
