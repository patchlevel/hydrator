<?php

declare(strict_types=1);

namespace Patchlevel\Hydrator\Extension\Generated;

use Patchlevel\Hydrator\Metadata\ClassMetadata;

use function hash;
use function preg_replace;
use function serialize;
use function sprintf;
use function substr;

/**
 * Where the generated mapper of a class is stored. Shared by the runtime and the warmup, so both derive the same
 * name. The name contains the {@see ClassFingerprint}, so a changed class has no generated mapper until it is
 * warmed up again.
 *
 * @internal
 */
final class MapperFiles
{
    public const GENERATED_NAMESPACE = 'Patchlevel\\Hydrator\\Generated';

    /** Part of the name, bump it whenever the generated code changes. */
    public const VERSION = 11;

    public function __construct(
        public readonly string $cachePath,
    ) {
    }

    /**
     * @param ClassMetadata<T> $metadata
     *
     * @template T of object
     */
    public function className(ClassMetadata $metadata): string
    {
        $hash = hash('sha256', serialize([self::VERSION, $metadata->className, ClassFingerprint::of($metadata)]));

        return sprintf(
            '%sMapper_%s',
            preg_replace('/[^A-Za-z0-9_]/', '', $metadata->reflection->getShortName()),
            substr($hash, 0, 16),
        );
    }

    public function fqcn(string $className): string
    {
        return self::GENERATED_NAMESPACE . '\\' . $className;
    }

    public function path(string $className): string
    {
        return sprintf('%s/%s.php', $this->cachePath, $className);
    }
}
