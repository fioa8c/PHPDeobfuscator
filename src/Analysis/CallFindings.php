<?php

namespace PHPDeobfuscator\Analysis;

use PHPDeobfuscator\Utils;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;

/** Evidence about callable names and selected behaviors in one source view. */
final class CallFindings
{
    private const WORDPRESS_HOOKS = [
        'wp_head' => 'page_head',
        'wp_footer' => 'page_footer',
        'pre_user_query' => 'user_query',
        'all_plugins' => 'plugin_list',
        'views_users' => 'user_counts',
        'site_transient_update_plugins' => 'plugin_updates',
        'network_site_transient_update_plugins' => 'plugin_updates',
    ];

    public const CONTEXT_KINDS = [
        'hook', 'option_read', 'user_meta', 'remote_body', 'page_head', 'page_footer',
        'user_query', 'plugin_list', 'user_counts', 'plugin_updates',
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
        $functions = [];
        foreach ($tree as $statement) {
            if ($statement instanceof Stmt\Function_) {
                $name = $statement->name->toLowerString();
                $functions[$name] = array_key_exists($name, $functions) ? null : $statement;
            }
        }
        $targets = [];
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
            if (OperationFindings::supports($target)) {
                $targets[spl_object_id($call)] = [$target, $indirect];
            }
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
            $behavior = $this->wordpressBehavior($target, $call, $values, $finder, $functions);
            if ($behavior !== null) {
                if ($behavior['kind'] === 'remote_body' && isset($printedCalls[spl_object_id($call)])) {
                    $behavior['kind'] = 'remote_body_output';
                }
                $facts['behaviors'][] = $behavior + ['line' => $line, 'target' => $target, 'inferred' => $indirect];
            }
        }
        if ($targets) {
            $operations = new OperationFindings($targets, $values);
            $traverser = new NodeTraverser();
            $traverser->addVisitor($operations);
            $traverser->traverse($tree);
            array_push($facts['behaviors'], ...$operations->facts());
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

    private function wordpressBehavior(string $target, Expr\FuncCall $call, StaticValues $values, NodeFinder $finder, array $functions): ?array
    {
        $api = [
            'get_user_meta' => 'user_meta',
            'get_option' => 'option_read',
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
        if ($callback instanceof Node\Scalar\String_) {
            $callback = $functions[strtolower(ltrim($callback->value, '\\'))] ?? null;
        }
        $kind = self::WORDPRESS_HOOKS[$hook] ?? 'hook';
        $evidence = null;
        if ($callback instanceof Expr\Closure || $callback instanceof Stmt\Function_) {
            $parameter = $callback->params[0]->var->name ?? null;
            $isParameter = static fn(Expr $expr): bool => is_string($parameter)
                && $expr instanceof Expr\Variable && $expr->name === $parameter;
            $isParameterElement = static fn(Expr $expr): bool => $expr instanceof Expr\ArrayDimFetch
                && $isParameter($expr->var);
            $evidence = match ($kind) {
                'page_head', 'page_footer' => $finder->findFirstInstanceOf($callback->stmts, Stmt\Echo_::class),
                'user_query' => $finder->findFirst($callback->stmts, static function (Node $node) use ($isParameter): bool {
                    return $node instanceof Expr\AssignOp\Concat && $node->var instanceof Expr\PropertyFetch
                        && $isParameter($node->var->var) && $node->var->name instanceof Node\Identifier
                        && $node->var->name->name === 'query_where';
                }),
                'plugin_list' => $finder->findFirst($callback->stmts, static function (Node $node) use ($isParameterElement): bool {
                    return $node instanceof Stmt\Unset_ && (bool) array_filter($node->vars, $isParameterElement);
                }),
                'plugin_updates' => $finder->findFirst($callback->stmts, static function (Node $node) use ($isParameter): bool {
                    if (!$node instanceof Stmt\Unset_) {
                        return false;
                    }
                    foreach ($node->vars as $var) {
                        $map = $var instanceof Expr\ArrayDimFetch ? $var->var : null;
                        if ($map instanceof Expr\PropertyFetch && $isParameter($map->var)
                            && $map->name instanceof Node\Identifier
                            && in_array($map->name->name, ['response', 'no_update'], true)) {
                            return true;
                        }
                    }
                    return false;
                }),
                'user_counts' => $finder->findFirst($callback->stmts, static function (Node $node) use ($isParameterElement): bool {
                    return $node instanceof Expr\Assign && $isParameterElement($node->var);
                }),
                default => null,
            };
        }
        if ($evidence !== null) {
            $kind = match ($kind) {
                'page_head', 'page_footer' => 'page_output',
                'user_query' => 'user_query_write',
                'plugin_list' => 'plugin_list_remove',
                'plugin_updates' => 'plugin_updates_remove',
                'user_counts' => 'user_counts_write',
            };
            return ['kind' => $kind, 'hook' => $hook,
                'evidence' => [['line' => $evidence->getStartLine(), 'role' => 'callback']]];
        }
        return ['kind' => $kind, 'hook' => $hook];
    }
}
