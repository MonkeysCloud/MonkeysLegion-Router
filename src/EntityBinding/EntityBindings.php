<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\EntityBinding;

use LogicException;
use MonkeysLegion\Router\Attributes\BindEntity;
use MonkeysLegion\Router\MatchResult;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionNamedType;
use ReflectionParameter;

/** @internal Resolves the explicitly declared binding graph for one request. */
final class EntityBindings
{
    /**
     * @param list<ReflectionParameter> $parameters
     * @return array<string, object|null>|null Null when an entity or required parent was not found.
     */
    public static function resolve(
        array $parameters,
        MatchResult $match,
        ServerRequestInterface $request,
        ?ContainerInterface $container,
    ): ?array {
        $bindings = [];
        foreach ($parameters as $parameter) {
            $attribute = $parameter->getAttributes(BindEntity::class)[0] ?? null;
            if ($attribute === null) {
                continue;
            }
            $name = $parameter->getName();
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin() || $parameter->isVariadic()
                || enum_exists($type->getName()) || is_a($type->getName(), ServerRequestInterface::class, true)) {
                throw new LogicException("#[BindEntity] requires a named entity type on \${$name}.");
            }
            if (!in_array($name, $match->route->paramNames, true)) {
                throw new LogicException("#[BindEntity] requires a route placeholder named {{$name}}.");
            }
            $bindings[$name] = [$attribute->newInstance(), $type->getName(), $parameter->allowsNull()];
        }

        if ($bindings === []) {
            return [];
        }

        // Check the whole graph before calling any resolver, even when keys are absent.
        $order = [];
        $visiting = [];
        $visit = static function (string $name) use (&$visit, &$order, &$visiting, $bindings): void {
            if (isset($order[$name])) {
                return;
            }
            if (isset($visiting[$name]) || !isset($bindings[$name])) {
                throw new LogicException("Invalid #[BindEntity] parent chain at \${$name}.");
            }
            $visiting[$name] = true;
            $parent = $bindings[$name][0]->parent;
            if ($parent !== null) {
                $visit($parent);
            }
            unset($visiting[$name]);
            $order[$name] = true;
        };
        foreach (array_keys($bindings) as $name) {
            $visit($name);
        }

        $entities = [];
        foreach ($order as $name => $_) {
            [$binding, $class, $nullable] = $bindings[$name];
            $key = $match->param($name);
            if ($key === null && $nullable) {
                $entities[$name] = null;
                continue;
            }
            $parent = $binding->parent === null ? null : $entities[$binding->parent];
            if ((!is_string($key) && !is_int($key)) || ($binding->parent !== null && $parent === null)) {
                return null;
            }
            if ($container === null || !$container->has($binding->resolver)) {
                throw new LogicException("#[BindEntity] resolver {$binding->resolver} must be registered in the container.");
            }
            $resolver = $container->get($binding->resolver);
            if (!$resolver instanceof EntityResolverInterface) {
                throw new LogicException("#[BindEntity] resolver {$binding->resolver} must implement EntityResolverInterface.");
            }
            $entity = $resolver->resolve($class, (string) $key, $parent, $request);
            if ($entity === null) {
                return null;
            }
            if (!$entity instanceof $class) {
                throw new LogicException("#[BindEntity] resolver returned the wrong type for \${$name}; expected {$class}.");
            }
            $entities[$name] = $entity;
        }
        return $entities;
    }
}
