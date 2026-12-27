<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Attributes;

use Attribute;

/** Opt in to lookup by the matched parameter's route key. */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class BindEntity
{
    /**
     * @param class-string<\MonkeysLegion\Router\EntityBinding\EntityResolverInterface> $resolver
     * @param non-empty-string|null $parent Another #[BindEntity] parameter in the same handler.
     */
    public function __construct(
        public string $resolver,
        public ?string $parent = null,
    ) {}
}
