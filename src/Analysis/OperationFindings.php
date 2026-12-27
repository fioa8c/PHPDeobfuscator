<?php

namespace PHPDeobfuscator\Analysis;

use PHPDeobfuscator\Utils;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;

/** Summarizes network and filesystem operations and tracks simple local handles. */
final class OperationFindings extends NodeVisitorAbstract
{
    private const OPERATIONS = [
        'wp_remote_get' => 'remote_get',
        'wp_remote_post' => 'remote_post',
        'wp_remote_request' => 'http_request',
        'curl_exec' => 'curl_transfer',
        'fsockopen' => 'network_connect',
        'pfsockopen' => 'network_connect',
        'stream_socket_client' => 'network_connect',
        'file_put_contents' => 'file_write',
        'fwrite' => 'stream_write',
        'fputs' => 'stream_write',
        'unlink' => 'file_delete',
        'rename' => 'file_move',
        'move_uploaded_file' => 'file_move',
        'copy' => 'file_copy',
        'chmod' => 'file_permissions',
    ];

    private array $handles = [];
    private array $scopes = [];
    private array $branches = [];
    private array $facts = [];

    /** @param array<int, array{0:string, 1:bool}> $targets */
    public function __construct(private array $targets, private StaticValues $values)
    {
    }

    public static function supports(string $target): bool
    {
        return isset(self::OPERATIONS[$target]) || in_array($target, [
            'curl_init', 'curl_setopt', 'curl_setopt_array', 'curl_reset', 'curl_close',
            'curl_getinfo', 'curl_errno', 'curl_error', 'fopen', 'fclose',
        ], true);
    }

    public function facts(): array
    {
        return $this->facts;
    }

    public function enterNode(Node $node)
    {
        if ($node instanceof Node\FunctionLike) {
            $this->scopes[] = $this->handles;
            $this->handles = [];
        } elseif ($node instanceof Stmt\If_ && !$node->elseifs && $node->else === null) {
            $this->branches[] = $this->handles;
        } elseif ($this->isControlBoundary($node)) {
            $this->handles = [];
        }
        return null;
    }

    public function leaveNode(Node $node)
    {
        if ($node instanceof Node\FunctionLike) {
            $this->handles = array_pop($this->scopes);
        } elseif ($node instanceof Stmt\If_ && !$node->elseifs && $node->else === null) {
            $this->joinBranch(array_pop($this->branches));
        } elseif ($this->isControlBoundary($node)) {
            $this->handles = [];
        } elseif ($node instanceof Expr\Assign) {
            $this->recordAssignment($node);
        } elseif ($node instanceof Expr\AssignOp || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec) {
            $this->forgetHandle($node->var);
        } elseif ($node instanceof Expr\AssignRef || $node instanceof Stmt\Global_
            || $node instanceof Stmt\Unset_ || $node instanceof Expr\Eval_ || $node instanceof Expr\Include_) {
            $this->handles = [];
        } elseif ($node instanceof Expr\CallLike) {
            $this->recordCall($node);
        }
        return null;
    }

    private function isControlBoundary(Node $node): bool
    {
        return $node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_
            || $node instanceof Stmt\For_ || $node instanceof Stmt\Foreach_ || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_ || $node instanceof Stmt\Switch_ || $node instanceof Stmt\Case_
            || $node instanceof Stmt\TryCatch || $node instanceof Stmt\Catch_ || $node instanceof Stmt\Finally_
            || $node instanceof Stmt\Goto_ || $node instanceof Stmt\Label
            || $node instanceof Expr\Ternary || $node instanceof Expr\Match_
            || $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\BooleanOr
            || $node instanceof Expr\BinaryOp\LogicalAnd || $node instanceof Expr\BinaryOp\LogicalOr
            || $node instanceof Expr\BinaryOp\Coalesce;
    }

    private function recordAssignment(Expr\Assign $assign): void
    {
        $name = $this->variable($assign->var);
        if ($name === null) {
            return;
        }
        unset($this->handles[$name]);
        if (!$assign->expr instanceof Expr\FuncCall || !Utils::hasPositionalArguments($assign->expr)) {
            return;
        }
        $call = $assign->expr;
        $target = $this->targets[spl_object_id($call)][0] ?? null;
        if ($target === 'curl_init' || $target === 'fopen') {
            $this->handles[$name] = [
                'identity' => spl_object_id($call),
                'type' => $target,
                'destination' => $this->destination($call->args[0]->value ?? null),
                'method' => null,
                'body' => false,
                'conditional_body' => false,
                'mode' => $target === 'fopen' ? $this->fileMode($call->args[1]->value ?? null) : null,
                'evidence' => [['line' => $call->getStartLine(), 'role' => 'handle']],
            ];
        }
    }

    private function joinBranch(array $before): void
    {
        foreach ($this->handles as $name => &$handle) {
            $previous = $before[$name] ?? null;
            if ($previous === null || $previous['identity'] !== $handle['identity']) {
                unset($this->handles[$name]);
                continue;
            }
            if ($handle['destination'] !== $previous['destination']) {
                $handle['destination'] = 'unknown';
            }
            if ($handle['method'] !== $previous['method']) {
                $handle['method'] = null;
            }
            if ($handle['body'] !== $previous['body'] || $previous['conditional_body']) {
                $handle['body'] = false;
                $handle['conditional_body'] = true;
            }
        }
        unset($handle);
    }

    private function recordCall(Expr\CallLike $call): void
    {
        if ($call->isFirstClassCallable()) {
            return;
        }
        [$target, $inferred] = $this->targets[spl_object_id($call)] ?? [null, false];
        $args = $call->getArgs();
        $first = $args[0]->value ?? null;
        $name = $this->variable($first);

        if (!Utils::hasPositionalArguments($call)) {
            // We have no stable argument positions for this call.
            $this->forgetPassedHandles($args);
            return;
        }
        if ($target === 'curl_setopt' || $target === 'curl_setopt_array') {
            if ($name !== null && ($this->handles[$name]['type'] ?? null) === 'curl_init') {
                $this->trackOptions($this->handles[$name], $target, $args, $call->getStartLine());
            }
            return;
        }
        if ($target === 'curl_close' || $target === 'curl_reset' || $target === 'fclose') {
            $this->forgetHandle($first);
            return;
        }

        if ($target !== null && isset(self::OPERATIONS[$target])) {
            $handle = $name === null ? [] : ($this->handles[$name] ?? []);
            $this->facts[] = $this->operation($target, $args, $handle)
                + ['line' => $call->getStartLine(), 'target' => $target, 'inferred' => $inferred];
        } elseif (!in_array($target, ['curl_init', 'fopen', 'curl_getinfo', 'curl_errno', 'curl_error'], true)) {
            $this->forgetPassedHandles($args);
        }
    }

    private function forgetPassedHandles(array $args): void
    {
        foreach ($args as $arg) {
            if ($arg->unpack || $arg->value instanceof Expr\Array_) {
                $this->handles = [];
                return;
            }
            $this->forgetHandle($arg->value);
        }
    }

    private function forgetHandle(?Expr $expr): void
    {
        $name = $this->variable($expr);
        if ($name !== null) {
            unset($this->handles[$name]);
        }
    }

    private function operation(string $target, array $args, array $handle): array
    {
        $kind = self::OPERATIONS[$target];
        $destinationArg = in_array($kind, ['file_copy', 'file_move'], true) ? 1 : 0;
        $destination = $this->destination($args[$destinationArg]->value ?? null);
        $details = ['kind' => $kind, 'destination' => $destination];

        if ($target === 'curl_exec') {
            $details['destination'] = ($handle['type'] ?? null) === 'curl_init' ? $handle['destination'] : 'unknown';
            if (($handle['type'] ?? null) === 'curl_init') {
                $details['method'] = $handle['method'];
                $details['body'] = $handle['body'];
                $details['conditional_body'] = $handle['conditional_body'];
                $details['evidence'] = $handle['evidence'];
            }
        } elseif ($target === 'fwrite' || $target === 'fputs') {
            $stream = $args[0]->value ?? null;
            $details['destination'] = $stream instanceof Expr\ConstFetch
                && in_array($stream->name->toString(), ['STDERR', 'STDOUT'], true)
                ? strtolower($stream->name->toString()) : 'unknown';
            if (($handle['type'] ?? null) === 'fopen') {
                $details['destination'] = $handle['destination'];
                $details['mode'] = $handle['mode'];
                $details['evidence'] = $handle['evidence'];
            }
        } elseif ($target === 'file_put_contents') {
            $flags = $args[2]->value ?? null;
            $details['mode'] = $flags === null ? 'replace' : $this->writeMode($flags);
        } elseif ($target === 'wp_remote_get' || $target === 'wp_remote_post') {
            $details['method'] = $target === 'wp_remote_get' ? 'GET' : 'POST';
        }
        return $details;
    }

    private function trackOptions(array &$handle, string $target, array $args, int $line): void
    {
        $option = $args[1]->value ?? null;
        if ($target === 'curl_setopt_array' && $option instanceof Expr\Array_) {
            foreach ($option->items as $item) {
                if ($item && !$item->unpack && $item->key instanceof Expr) {
                    $this->trackOption($handle, $item->key, $item->value, $line);
                } else {
                    $this->forgetOptions($handle);
                }
            }
        } elseif ($target === 'curl_setopt' && $option !== null && isset($args[2])) {
            $this->trackOption($handle, $option, $args[2]->value, $line);
        } else {
            $this->forgetOptions($handle);
        }
    }

    private function trackOption(array &$handle, Expr $key, Expr $value, int $line): void
    {
        $option = $key instanceof Expr\ConstFetch ? strtoupper($key->name->toString()) : null;
        if ($option === null) {
            // A reduced tree can hold numeric cURL options even though the
            // original tree retains the constant names. These are libcurl IDs.
            $literal = $this->values->infer($key);
            $option = match ($literal) {
                10002 => 'CURLOPT_URL', 10015 => 'CURLOPT_POSTFIELDS', 10036 => 'CURLOPT_CUSTOMREQUEST',
                47 => 'CURLOPT_POST', 80 => 'CURLOPT_HTTPGET', 44 => 'CURLOPT_NOBODY', 46 => 'CURLOPT_UPLOAD',
                default => is_int($literal) ? 'other' : null,
            };
        }
        if ($option === null) {
            $this->forgetOptions($handle);
        } elseif ($option === 'CURLOPT_URL') {
            $handle['destination'] = $this->destination($value);
        } elseif ($option === 'CURLOPT_POSTFIELDS') {
            $handle['body'] = !($value instanceof Expr\ConstFetch && $value->name->toLowerString() === 'null');
            $handle['conditional_body'] = false;
        } elseif ($option === 'CURLOPT_CUSTOMREQUEST') {
            $method = $this->values->infer($value);
            $handle['method'] = is_string($method) && in_array($method, ['GET','POST','HEAD','PUT','PATCH','DELETE','OPTIONS'], true)
                ? $method : null;
        } elseif (in_array($option, ['CURLOPT_POST', 'CURLOPT_HTTPGET', 'CURLOPT_NOBODY', 'CURLOPT_UPLOAD'], true)) {
            $handle['method'] = null;
        } else {
            return;
        }
        if (count($handle['evidence']) < 12) {
            $handle['evidence'][] = ['line' => $line, 'role' => 'configuration'];
        }
    }

    private function forgetOptions(array &$handle): void
    {
        $handle['method'] = null;
        $handle['destination'] = 'unknown';
        $handle['body'] = false;
        $handle['conditional_body'] = false;
    }

    private function fileMode(?Expr $expr): ?string
    {
        $mode = $expr === null ? null : $this->values->infer($expr);
        return is_string($mode) ? match ($mode[0] ?? '') {
            'a' => 'append', 'w' => 'replace', 'x' => 'create', default => null,
        } : null;
    }

    private function writeMode(Expr $flags): ?string
    {
        if ($flags instanceof Expr\ConstFetch) {
            return match ($flags->name->toString()) {
                'FILE_APPEND' => 'append', 'LOCK_EX', 'FILE_USE_INCLUDE_PATH' => 'replace', default => null,
            };
        }
        if ($flags instanceof Expr\BinaryOp\BitwiseOr) {
            $left = $this->writeMode($flags->left);
            $right = $this->writeMode($flags->right);
            return $left === 'append' || $right === 'append' ? 'append'
                : ($left === 'replace' && $right === 'replace' ? 'replace' : null);
        }
        $value = $this->values->infer($flags);
        return is_int($value) ? (($value & FILE_APPEND) ? 'append' : 'replace') : null;
    }

    private function destination(?Expr $expr): string
    {
        if ($expr === null) {
            return 'unknown';
        }
        return is_string($this->values->infer($expr)) ? 'literal' : 'dynamic';
    }

    private function variable(?Expr $expr): ?string
    {
        return $expr instanceof Expr\Variable && is_string($expr->name) ? $expr->name : null;
    }
}
