<?php

declare(strict_types=1);

namespace Patchlevel\Hydrator\Metadata;

use Patchlevel\Hydrator\Attribute\Ignore;
use Patchlevel\Hydrator\Attribute\Lazy;
use Patchlevel\Hydrator\Attribute\NormalizedName;
use Patchlevel\Hydrator\Guesser\BuiltInGuesser;
use Patchlevel\Hydrator\Guesser\Guesser;
use Patchlevel\Hydrator\Normalizer\ArrayNormalizer;
use Patchlevel\Hydrator\Normalizer\ArrayShapeNormalizer;
use Patchlevel\Hydrator\Normalizer\Normalizer;
use Patchlevel\Hydrator\Normalizer\ObjectMapNormalizer;
use Patchlevel\Hydrator\Normalizer\ObjectNormalizer;
use Patchlevel\Hydrator\Normalizer\TypeAwareNormalizer;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\TemplateType;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

use function array_key_exists;
use function array_values;
use function in_array;

final class AttributeMetadataFactory implements MetadataFactory
{
    private readonly TypeResolver $typeResolver;

    private readonly Guesser $guesser;

    public function __construct(
        TypeResolver|null $typeResolver = null,
        Guesser|null $guesser = null,
    ) {
        $this->typeResolver = $typeResolver ?: TypeResolver::create();
        $this->guesser = $guesser ?: new BuiltInGuesser();
    }

    /**
     * @param class-string<T> $class
     *
     * @return ClassMetadata<T>
     *
     * @template T of object
     */
    public function metadata(string $class): ClassMetadata
    {
        try {
            $reflectionClass = new ReflectionClass($class);
        } catch (ReflectionException) {
            throw new ClassNotFound($class);
        }

        return $this->getClassMetadata($reflectionClass);
    }

    /**
     * @param ReflectionClass<T> $reflectionClass
     *
     * @return ClassMetadata<T>
     *
     * @template T of object
     */
    private function getClassMetadata(ReflectionClass $reflectionClass): ClassMetadata
    {
        $metadata = new ClassMetadata(
            $reflectionClass,
            $this->getNormalizerOnClass($reflectionClass),
            $this->getPropertyMetadataList($reflectionClass),
            $this->getLazy($reflectionClass),
        );

        $parentMetadataClass = $reflectionClass->getParentClass();

        if ($parentMetadataClass) {
            $metadata = $this->mergeMetadata(
                $metadata,
                $this->getClassMetadata($parentMetadataClass),
            );
        }

        return $metadata;
    }

    /**
     * @param ReflectionClass<object> $reflectionClass
     *
     * @return list<PropertyMetadata>
     */
    private function getPropertyMetadataList(ReflectionClass $reflectionClass): array
    {
        $properties = [];

        /** @var array<string, string> $names field name or alias => property name */
        $names = [];

        foreach ($reflectionClass->getProperties() as $reflectionProperty) {
            if ($reflectionProperty->isStatic()) {
                continue;
            }

            if ($this->hasIgnore($reflectionProperty)) {
                continue;
            }

            if ($reflectionProperty->getDeclaringClass()->getName() !== $reflectionClass->getName()) {
                continue;
            }

            [$fieldName, $aliases] = $this->getFieldName($reflectionProperty);

            // aliases share the namespace of the field names, otherwise a field could belong to two properties
            foreach ([$fieldName, ...$aliases] as $name) {
                if (array_key_exists($name, $names)) {
                    throw DuplicatedFieldNameInMetadata::inClass(
                        $name,
                        $reflectionClass->getName(),
                        $names[$name],
                        $reflectionProperty->getName(),
                    );
                }

                $names[$name] = $reflectionProperty->getName();
            }

            $type = $this->typeResolver->resolve($reflectionProperty);

            $properties[$fieldName] = new PropertyMetadata(
                $reflectionProperty,
                $type,
                $fieldName,
                $this->getNormalizer($reflectionProperty, $type),
                aliases: $aliases,
            );
        }

        return array_values($properties);
    }

    /** @param ReflectionClass<object> $reflection */
    private function getLazy(ReflectionClass $reflection): bool|null
    {
        $attributeReflectionList = $reflection->getAttributes(Lazy::class);

        if ($attributeReflectionList === []) {
            return null;
        }

        return $attributeReflectionList[0]->newInstance()->enabled;
    }

    /** @return array{string, list<string>} field name and its aliases */
    private function getFieldName(ReflectionProperty $reflectionProperty): array
    {
        $attributeReflectionList = $reflectionProperty->getAttributes(NormalizedName::class);

        if ($attributeReflectionList === []) {
            return [$reflectionProperty->getName(), []];
        }

        $attribute = $attributeReflectionList[0]->newInstance();

        return [$attribute->name(), $attribute->aliases()];
    }

    private function hasIgnore(ReflectionProperty $reflectionProperty): bool
    {
        return $reflectionProperty->getAttributes(Ignore::class) !== [];
    }

    /**
     * @param ClassMetadata<T> $child
     *
     * @return ClassMetadata<T>
     *
     * @template T of object
     */
    private function mergeMetadata(ClassMetadata $child, ClassMetadata $parent): ClassMetadata
    {
        $properties = [];

        /** @var list<string> $names field names and aliases of $child */
        $names = [];

        foreach ($child->properties as $property) {
            $properties[$property->fieldName] = $property;
            $names = [...$names, $property->fieldName, ...$property->aliases];
        }

        foreach ($parent->properties as $property) {
            foreach ([$property->fieldName, ...$property->aliases] as $name) {
                if (in_array($name, $names, true)) {
                    throw DuplicatedFieldNameInMetadata::byInheritance(
                        $name,
                        $child->className,
                        $parent->className,
                    );
                }
            }

            $properties[$property->fieldName] = $property;
        }

        return new ClassMetadata(
            $child->reflection,
            $child->normalizer ?? $parent->normalizer,
            array_values($properties),
            $child->lazy ?? $parent->lazy,
        );
    }

    private function getNormalizer(ReflectionProperty $reflectionProperty, Type $type): Normalizer|null
    {
        $normalizer = $this->findNormalizerOnProperty($reflectionProperty);

        if (!$normalizer) {
            $normalizer = $this->inferNormalizerByType($type);
        }

        if ($normalizer instanceof TypeAwareNormalizer) {
            $normalizer->handleType($type);
        }

        return $normalizer;
    }

    /** @param ReflectionClass<object> $reflectionClass */
    private function getNormalizerOnClass(ReflectionClass $reflectionClass): Normalizer|null
    {
        // Build the type like the type resolver does for a property of this class,
        // so enums get an enum type and the guesser can offer the EnumNormalizer.
        $className = $reflectionClass->getName();
        $type = $reflectionClass->isEnum() ? Type::enum($className) : Type::object($className);
        $normalizer = $this->inferNormalizerByType($type);

        // Both hand the object back to the hydrator. As class normalizer of a mapped class they
        // would end in a recursion, and a map is only meant for properties typed as the
        // interface or parent class that declares it.
        if ($normalizer instanceof ObjectNormalizer || $normalizer instanceof ObjectMapNormalizer) {
            return null;
        }

        if ($normalizer instanceof TypeAwareNormalizer) {
            $normalizer->handleType($type);
        }

        return $normalizer;
    }

    private function findNormalizerOnProperty(ReflectionProperty $reflectionProperty): Normalizer|null
    {
        /** @var list<ReflectionAttribute<Normalizer>> $attributeReflectionList */
        $attributeReflectionList = $reflectionProperty->getAttributes(
            Normalizer::class,
            ReflectionAttribute::IS_INSTANCEOF,
        );

        if ($attributeReflectionList !== []) {
            return $attributeReflectionList[0]->newInstance();
        }

        return null;
    }

    private function inferNormalizerByType(Type $type): Normalizer|null
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof TemplateType) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof GenericType) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof ObjectType) {
            $normalizer = $this->findNormalizerOnClass($type->getClassName());

            if ($normalizer) {
                return $normalizer;
            }

            return $this->guesser->guess($type);
        }

        if ($type instanceof ArrayShapeType) {
            $shape = $type->getShape();

            $normalizers = [];

            foreach ($shape as $field => $fieldInfo) {
                $normalizer = $this->inferNormalizerByType($fieldInfo['type']);

                if ($normalizer === null) {
                    continue;
                }

                $normalizers[$field] = $normalizer;
            }

            if ($normalizers === []) {
                return null;
            }

            return new ArrayShapeNormalizer($normalizers);
        }

        if ($type instanceof CollectionType) {
            $normalizer = $this->inferNormalizerByType($type->getCollectionValueType());

            if ($normalizer) {
                return new ArrayNormalizer($normalizer);
            }

            return null;
        }

        return null;
    }

    /** @param class-string $class */
    private function findNormalizerOnClass(string $class): Normalizer|null
    {
        $reflectionClass = new ReflectionClass($class);

        /** @var list<ReflectionAttribute<Normalizer>> $attributes */
        $attributes = $reflectionClass->getAttributes(
            Normalizer::class,
            ReflectionAttribute::IS_INSTANCEOF,
        );

        if ($attributes !== []) {
            return $attributes[0]->newInstance();
        }

        $parent = $reflectionClass->getParentClass();

        if ($parent) {
            $normalizer = $this->findNormalizerOnClass($parent->getName());

            if ($normalizer !== null) {
                return $normalizer;
            }
        }

        foreach ($reflectionClass->getInterfaces() as $interface) {
            $normalizer = $this->findNormalizerOnClass($interface->getName());

            if ($normalizer !== null) {
                return $normalizer;
            }
        }

        return null;
    }
}
