<?php

declare(strict_types=1);

namespace Patchlevel\Hydrator\Normalizer;

use Attribute;
use Closure;
use TypeError;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_CLASS)]
final class InlineNormalizer implements Normalizer
{
    /**
     * @param Closure(O): N $normalize
     * @param Closure(N): O $denormalize
     *
     * @template O of mixed
     * @template N of mixed
     */
    public function __construct(
        private readonly Closure $normalize,
        private readonly Closure $denormalize,
        private readonly bool $passNull = false,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws InvalidArgument
     */
    public function normalize(mixed $value, array $context): mixed
    {
        if (!$this->passNull && $value === null) {
            return null;
        }

        try {
            return ($this->normalize)($value);
        } catch (TypeError $e) {
            throw new InvalidType(previous: $e);
        }
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws InvalidArgument
     */
    public function denormalize(mixed $value, array $context): mixed
    {
        if (!$this->passNull && $value === null) {
            return null;
        }

        try {
            return ($this->denormalize)($value);
        } catch (TypeError $e) {
            throw new InvalidType(previous: $e);
        }
    }
}
