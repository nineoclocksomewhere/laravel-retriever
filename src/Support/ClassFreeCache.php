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
    private const MARKER = '__nocs_retriever_cache_value_v1__';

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

    private static function encode($value)
    {
        if (is_object($value) && get_class($value) === EloquentCollection::class) {
            return self::node('eloquent_collection', self::encodeItems($value->all()));
        }

        if (is_object($value) && get_class($value) === Collection::class) {
            return self::node('collection', self::encodeItems($value->all()));
        }

        if ($value instanceof \stdClass) {
            return self::node('object', self::encodeItems(get_object_vars($value)));
        }

        if (is_array($value)) {
            return self::node('array', self::encodeItems($value));
        }

        if (is_object($value)) {
            $allowedClasses = config('cache.serializable_classes');
            if ($allowedClasses === null || $allowedClasses === true || in_array(get_class($value), (array) $allowedClasses, true)) {
                return $value;
            }

            throw new UnexpectedValueException(sprintf(
                'Retriever cannot safely cache %s. Convert it to arrays or explicitly allowlist the class.',
                get_class($value)
            ));
        }

        return $value;
    }

    private static function decode($value)
    {
        if (! is_array($value) || ! isset($value[self::MARKER])) {
            return $value;
        }

        $data = $value['data'] ?? null;
        if (! is_array($data)) {
            return $value;
        }

        switch ($value[self::MARKER]) {
            case 'array':
                return self::decodeItems($data);
            case 'object':
                return (object) self::decodeItems($data);
            case 'collection':
                return new Collection(self::decodeItems($data));
            case 'eloquent_collection':
                return new EloquentCollection(self::decodeItems($data));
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

    private static function decodeItems(array $items): array
    {
        foreach ($items as $key => $item) {
            $items[$key] = self::decode($item);
        }

        return $items;
    }

    private static function encodeItems(array $items): array
    {
        foreach ($items as $key => $item) {
            $items[$key] = self::encode($item);
        }

        return $items;
    }
}
