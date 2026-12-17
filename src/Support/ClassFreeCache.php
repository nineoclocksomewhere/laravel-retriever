<?php

namespace Nocs\Retriever\Support;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache as CacheFacade;
use UnexpectedValueException;

/**
 * Cache retriever data without storing common data classes in the cache backend.
 */
class ClassFreeCache
{
    private const MARKER = '__nocs_retriever_cache_value_v2__';
    private const MAX_DEPTH = 128;

    public static function remember(string $key, $ttl, Closure $callback)
    {
        $value = CacheFacade::remember($key, $ttl, function () use ($callback) {
            return self::encode($callback());
        });

        return self::decode($value);
    }

    public static function forget(string $key): void
    {
        if (substr($key, -1) === '*') {
            CacheFacade::forgetByWildcard($key);
        } else {
            CacheFacade::forget($key);
        }
    }

    private static function encode($value, int $depth = 0, ?\SplObjectStorage $seen = null)
    {
        $seen = $seen ?? new \SplObjectStorage();
        self::assertDepth($depth);

        if (is_object($value) && get_class($value) === EloquentCollection::class) {
            return self::encodeObject($value, 'eloquent_collection', $value->all(), $depth, $seen);
        }

        if (is_object($value) && get_class($value) === Collection::class) {
            return self::encodeObject($value, 'collection', $value->all(), $depth, $seen);
        }

        if (is_object($value) && get_class($value) === \stdClass::class) {
            return self::encodeObject($value, 'object', get_object_vars($value), $depth, $seen);
        }

        if (is_array($value)) {
            return self::node('array', self::encodeItems($value, $depth, $seen));
        }

        if (is_object($value)) {
            $allowedClasses = config('cache.serializable_classes');
            if ($allowedClasses === null || $allowedClasses === true) {
                return $value;
            }

            if (in_array(get_class($value), (array) $allowedClasses, true)) {
                $serialized = serialize($value);
                $serializedObject = unserialize($serialized, ['allowed_classes' => false]);
                self::assertAllowedObjectGraph($serializedObject, (array) $allowedClasses, $depth, new \SplObjectStorage());

                return self::node('serialized_object', ['serialized' => $serialized]);
            }

            throw new UnexpectedValueException(sprintf(
                'Retriever cannot safely cache %s. Convert it to arrays or explicitly allowlist the class.',
                get_class($value)
            ));
        }

        return $value;
    }

    private static function decode($value, int $depth = 0)
    {
        self::assertDepth($depth);

        if (! is_array($value) || ! isset($value[self::MARKER])) {
            return $value;
        }

        $data = $value['data'] ?? null;
        if (! is_array($data)) {
            return $value;
        }

        switch ($value[self::MARKER]) {
            case 'array':
                return self::decodeItems($data, $depth);
            case 'object':
                return (object) self::decodeItems($data, $depth);
            case 'collection':
                return new Collection(self::decodeItems($data, $depth));
            case 'eloquent_collection':
                return new EloquentCollection(self::decodeItems($data, $depth));
            case 'serialized_object':
                if (! isset($data['serialized']) || ! is_string($data['serialized'])) {
                    return $value;
                }

                $allowedClasses = config('cache.serializable_classes');
                $allowedClasses = ($allowedClasses === null || $allowedClasses === true)
                    ? true
                    : (array) $allowedClasses;
                $object = unserialize($data['serialized'], ['allowed_classes' => $allowedClasses]);

                if (self::containsIncompleteClass($object)) {
                    throw new UnexpectedValueException('Retriever cannot restore a cached object because its class graph is not fully allowlisted.');
                }

                return $object;
            default:
                return $value;
        }
    }

    private static function node(string $type, $data): array
    {
        return [
            self::MARKER => $type,
            'data' => $data,
        ];
    }

    private static function decodeItems(array $items, int $depth): array
    {
        foreach ($items as $key => $item) {
            $items[$key] = self::decode($item, $depth + 1);
        }

        return $items;
    }

    private static function encodeItems(array $items, int $depth, \SplObjectStorage $seen): array
    {
        foreach ($items as $key => $item) {
            $items[$key] = self::encode($item, $depth + 1, $seen);
        }

        return $items;
    }

    private static function encodeObject($object, string $type, array $items, int $depth, \SplObjectStorage $seen): array
    {
        if ($seen->contains($object)) {
            throw new UnexpectedValueException('Retriever cannot safely cache cyclic data objects.');
        }

        $seen->attach($object);
        try {
            return self::node($type, self::encodeItems($items, $depth, $seen));
        } finally {
            $seen->detach($object);
        }
    }

    private static function assertAllowedObjectGraph($value, array $allowedClasses, int $depth, \SplObjectStorage $seen): void
    {
        self::assertDepth($depth);

        if (is_array($value)) {
            foreach ($value as $item) {
                self::assertAllowedObjectGraph($item, $allowedClasses, $depth + 1, $seen);
            }

            return;
        }

        if (! is_object($value)) {
            return;
        }

        if ($seen->contains($value)) {
            return;
        }

        $className = get_class($value);
        if ($value instanceof \__PHP_Incomplete_Class) {
            $properties = get_object_vars($value);
            $className = $properties['__PHP_Incomplete_Class_Name'] ?? null;
        }

        if (! is_string($className) || ! in_array($className, $allowedClasses, true)) {
            throw new UnexpectedValueException(sprintf(
                'Retriever cannot safely cache nested %s. Convert the value to arrays or allowlist the class.',
                is_string($className) ? $className : get_class($value)
            ));
        }

        $seen->attach($value);
        foreach (self::objectPropertyValues($value) as $item) {
            self::assertAllowedObjectGraph($item, $allowedClasses, $depth + 1, $seen);
        }
    }

    private static function objectPropertyValues($object): array
    {
        // PHP 7.4+ exposes all properties directly; retain the package's PHP 7.3
        // support with a reflection fallback for inherited private properties.
        if (function_exists('get_mangled_object_vars')) {
            return array_values(get_mangled_object_vars($object));
        }

        $values = get_object_vars($object);
        $reflection = new \ReflectionObject($object);

        do {
            foreach ($reflection->getProperties() as $property) {
                if ($property->isStatic() || $property->isPublic()
                    || $property->getDeclaringClass()->getName() !== $reflection->getName()) {
                    continue;
                }

                if (method_exists($property, 'isInitialized') && ! $property->isInitialized($object)) {
                    continue;
                }

                $property->setAccessible(true);
                $values[] = $property->getValue($object);
            }

            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        return array_values($values);
    }

    private static function assertDepth(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new UnexpectedValueException('Retriever cache data is cyclic or exceeds the maximum nesting depth.');
        }
    }

    private static function containsIncompleteClass($value, int $depth = 0, ?\SplObjectStorage $seen = null): bool
    {
        $seen = $seen ?? new \SplObjectStorage();

        if ($value instanceof \__PHP_Incomplete_Class || $depth > self::MAX_DEPTH) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::containsIncompleteClass($item, $depth + 1, $seen)) {
                    return true;
                }
            }

            return false;
        }

        if (is_object($value)) {
            if ($seen->contains($value)) {
                return false;
            }

            $seen->attach($value);
            foreach (self::objectPropertyValues($value) as $item) {
                if (self::containsIncompleteClass($item, $depth + 1, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }
}
