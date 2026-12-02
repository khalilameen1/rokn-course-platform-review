<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/** Inspect direct service calls in a single PHP method without executing the action. */
final class ApplicationMapCalls
{
    private Parser $parser;

    private NodeFinder $finder;

    private array $methodsByFile = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
        $this->finder = new NodeFinder;
    }

    /** @return array<string, list<string>> */
    public function inMethod(string $class, string $method): array
    {
        $reflection = new ReflectionMethod($class, $method);
        $file = $reflection->getFileName();
        if (! $file || ! str_starts_with($reflection->getDeclaringClass()->getName(), 'App\\')) {
            return [];
        }
        if (! isset($this->methodsByFile[$file])) {
            $tree = (new NodeTraverser(new NameResolver))->traverse($this->parser->parse(file_get_contents($file)) ?? []);
            foreach ($this->finder->findInstanceOf($tree, Node\Stmt\ClassMethod::class) as $node) {
                $this->methodsByFile[$file][$node->getStartLine()] = $node;
            }
        }

        $body = $this->methodsByFile[$file][$reflection->getStartLine()]->stmts ?? [];
        $parameters = [];
        foreach ($reflection->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter->getType();
        }

        $result = [];
        foreach ($this->finder->findInstanceOf($body, Node\Expr\MethodCall::class) as $call) {
            if (! $call->name instanceof Node\Identifier) {
                continue;
            }
            $receiver = $call->var;
            $service = null;
            if ($receiver instanceof Node\Expr\PropertyFetch && $receiver->var instanceof Node\Expr\Variable
                && $receiver->var->name === 'this' && $receiver->name instanceof Node\Identifier) {
                $owner = $reflection->getDeclaringClass();
                $property = $receiver->name->toString();
                $type = $owner->hasProperty($property) ? $owner->getProperty($property)->getType() : null;
                $service = $type instanceof ReflectionNamedType ? $type->getName() : null;
            } elseif ($receiver instanceof Node\Expr\Variable && is_string($receiver->name)) {
                $type = $parameters[$receiver->name] ?? null;
                $service = $type instanceof ReflectionNamedType ? $type->getName() : null;
            } elseif ($receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name
                && $receiver->name->toString() === 'app') {
                $argument = $receiver->args[0]->value ?? null;
                if ($argument instanceof Node\Expr\ClassConstFetch && $argument->class instanceof Node\Name
                    && $argument->name instanceof Node\Identifier && $argument->name->toString() === 'class') {
                    $service = $argument->class->toString();
                }
            }

            $name = $call->name->toString();
            if ($service && str_starts_with($service, 'App\\Services\\') && method_exists($service, $name)) {
                $result[$service][] = $name;
            }
        }

        return $result;
    }
}
