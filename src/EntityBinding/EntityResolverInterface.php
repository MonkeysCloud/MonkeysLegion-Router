<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\EntityBinding;

use Psr\Http\Message\ServerRequestInterface;

interface EntityResolverInterface
{
    /**
     * Resolve one entity by its route key. If $parent is non-null, query within
     * that parent only and return null if no child exists in that scope.
     * This is lookup, not authorization; enforce access separately.
     *
     * @param class-string $entityClass
     */
    public function resolve(string $entityClass, string $key, ?object $parent, ServerRequestInterface $request): ?object;
}
