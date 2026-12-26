<?php

namespace PHPDeobfuscator;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor\NameResolver;

/**
 * Resolves direct call names and identifies context-dependent constant names
 * without changing their spelling. Registers functions before their declaration.
 */
class UserFunctionPrepass extends NameResolver
{
    private Resolver $resolver;
    private int $nestingDepth = 0;
    private bool $hasImports = false;

    public function __construct(Resolver $resolver)
    {
        parent::__construct(new \PhpParser\ErrorHandler\Collecting(), ['replaceNodes' => false]);
        $this->resolver = $resolver;
    }

    public function beforeTraverse(array $nodes)
    {
        $this->hasImports = false;
        return parent::beforeTraverse($nodes);
    }

    public function enterNode(Node $node)
    {
        if ($node instanceof Stmt\Namespace_) {
            $this->hasImports = false;
        } elseif ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
            $this->hasImports = true;
        }
        if ($node instanceof Stmt\Namespace_ || $node instanceof Stmt\Use_
            || $node instanceof Stmt\GroupUse || $node instanceof Expr\FuncCall
            || $node instanceof Expr\ConstFetch) {
            parent::enterNode($node);
        }

        $hasContext = $this->hasImports || $this->getNameContext()->getNamespace() !== null;
        if ($hasContext && ($node instanceof Expr\FuncCall || $node instanceof Expr\Closure
            || $node instanceof Stmt\Function_)) {
            $node->setAttribute(AttrName::FUNCTION_CONTEXT, true);
        }
        // Inlined bodies and the pure worker run without their lexical imports
        // or namespace. Only register declarations that can be moved there.
        if (!$hasContext && $node instanceof Stmt\Function_ && $this->nestingDepth === 0) {
            $this->resolver->registerUserFunction(
                $node->name->toString(),
                $node
            );
        }
        if ($this->changesScope($node)) {
            $this->nestingDepth++;
        }
        return null;
    }

    public function leaveNode(Node $node)
    {
        if ($this->changesScope($node)) {
            $this->nestingDepth--;
        }
        return null;
    }

    protected function resolveName(Node\Name $name, int $type): Node\Name
    {
        $resolved = $this->getNameContext()->getResolvedName($name, $type);
        if ($type === Stmt\Use_::TYPE_CONSTANT) {
            if ($resolved === null) {
                // With no alias, the literal names fall back to the builtins.
                $needsContext = !in_array($name->toLowerString(), ['null', 'true', 'false'], true);
            } else {
                $needsContext = $resolved->toString() !== $name->toString();
            }
            $name->setAttribute(AttrName::CONSTANT_CONTEXT, $needsContext);
        } else {
            $name->setAttribute(AttrName::RESOLVED_FUNCTION, $resolved === null ? null : $resolved->toLowerString());
        }
        return $name;
    }

    private function changesScope(Node $node): bool
    {
        return $node instanceof Expr\Closure
            || $node instanceof Stmt\Function_
            || $node instanceof Stmt\ClassMethod
            || $node instanceof Expr\ArrowFunction;
    }
}
