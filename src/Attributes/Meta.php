<?php
declare(strict_types=1);

namespace MonkeysLegion\Router\Attributes;

use Attribute;
use InvalidArgumentException;
use ReflectionReference;

/**
 * Adds user data to a discovered route's nested `meta` map.
 *
 * For duplicate keys, the last declaration on a class or method wins.
 * Method values replace class values for the same key, without merging arrays.
 * Values must be null, scalars, or arrays recursively containing those types.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class Meta
{
    public function __construct(
        public string $key,
        public mixed $value,
    ) {
        $this->validateValue($value);
    }

    private function validateValue(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                // References can introduce cycles or change the value after validation.
                if (ReflectionReference::fromArrayElement($value, $key) !== null) {
                    throw new InvalidArgumentException("#[Meta] value for '{$this->key}' must not contain references.");
                }
                $this->validateValue($item);
            }
        } elseif ($value !== null && !is_scalar($value)) {
            throw new InvalidArgumentException("#[Meta] value for '{$this->key}' must contain only null, scalars, or arrays.");
        }
    }
}
