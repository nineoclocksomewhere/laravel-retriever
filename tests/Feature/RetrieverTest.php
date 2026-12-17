<?php

namespace Nocs\Retriever\Tests\Feature;

use BadMethodCallException;
use Nocs\Retriever\Support\ClassFreeCache;
use Nocs\Retriever\Support\RetrieverManager;
use Nocs\Retriever\Tests\TestCase;
use UnexpectedValueException;

class RetrieverTest extends TestCase
{

    public function testDefaultRetrieverNamespace()
    {
        $manager = new RetrieverManager();
        $manager->loadRetrieversFrom(__DIR__.'/../Cache');

        $this->assertSame('red', $manager->get('app.cache::colors'));
    }

    /**
     * @todo: Test get
     *
     * @return void
     */
    public function testRetrieve()
    {

        $this->assertEquals('red', retriever('retriever::colors'));

    }

    public function testCamels()
    {

        $this->assertContains('dog', retriever('retriever::animals_of_the_world.mammals'));

    }

    public function testArgumentsAndForget(): void
    {
        $this->assertSame('purple', retriever()->get('retriever::colors.shade', ['purple']));
        $this->assertSame('orange', retriever()->get('retriever::colors.shade', ['orange']));
        $this->assertNull(retriever()->get('retriever::unknown'));

        retriever()->forget('retriever::colors.shade', ['purple']);
        $this->assertSame('purple', retriever()->get('retriever::colors.shade', ['purple']));
    }

    public function testLoadingRetrieversWithoutNamespaceDoesNotEmitDeprecations(): void
    {
        $deprecations = [];
        set_error_handler(static function ($severity, $message) use (&$deprecations) {
            if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
                $deprecations[] = $message;
            }

            return false;
        });

        try {
            $manager = retriever();
            $result = $manager->loadRetrieversFrom(__DIR__.'/../Cache');
        } finally {
            restore_error_handler();
        }

        $this->assertSame($manager, $result);
        $this->assertSame([], $deprecations);
    }

    public function testExceptions()
    {

        $this->expectException(BadMethodCallException::class);
        retriever()->thisMethodReallyDoesntExistWhatsoever();

    }

    public function testAllowlistedObjectGraphIsRestoredSafely()
    {
        $this->app->config->set('cache.serializable_classes', [RetrieverCacheWrapper::class, RetrieverCacheChild::class]);

        $wrapper = new RetrieverCacheWrapper();
        $wrapper->setChild(new RetrieverCacheChild('safe'));

        $cached = ClassFreeCache::remember('allowlisted-object', null, function () use ($wrapper) {
            return $wrapper;
        });

        $this->assertInstanceOf(RetrieverCacheWrapper::class, $cached);
        $this->assertInstanceOf(RetrieverCacheChild::class, $cached->child());
        $this->assertSame('safe', $cached->child()->value);
    }

    public function testAllowlistedObjectWithUnallowlistedSerializedChildIsRejected()
    {
        $this->app->config->set('cache.serializable_classes', [RetrieverCacheWrapper::class]);

        $wrapper = new RetrieverCacheWrapper();
        $wrapper->setChild(new RetrieverCacheChild('unsafe'));

        $this->expectException(UnexpectedValueException::class);

        ClassFreeCache::remember('allowlisted-object-with-child', null, function () use ($wrapper) {
            return $wrapper;
        });
    }

    public function testUnallowlistedInheritedPrivateObjectIsRejected()
    {
        $this->app->config->set('cache.serializable_classes', [RetrieverCacheInheritedWrapper::class]);

        $wrapper = new RetrieverCacheInheritedWrapper();
        $wrapper->setChild(new RetrieverCacheChild('unsafe'));

        $this->expectException(UnexpectedValueException::class);

        ClassFreeCache::remember('allowlisted-inherited-object-with-child', null, function () use ($wrapper) {
            return $wrapper;
        });
    }

    public function testCyclicStdClassCacheValueIsRejected()
    {
        $value = new \stdClass();
        $value->self = $value;

        $this->expectException(UnexpectedValueException::class);

        ClassFreeCache::remember('cyclic-object', null, function () use ($value) {
            return $value;
        });
    }

}

class RetrieverCacheWrapper
{
    private $storedChild;

    public function setChild(RetrieverCacheChild $child): void
    {
        $this->storedChild = $child;
    }

    public function child(): RetrieverCacheChild
    {
        return $this->storedChild;
    }

    public function __serialize(): array
    {
        return ['hidden_child' => $this->storedChild];
    }

    public function __unserialize(array $data): void
    {
        $this->storedChild = $data['hidden_child'];
    }
}

class RetrieverCacheChild
{
    public $value;

    public function __construct(string $value)
    {
        $this->value = $value;
    }
}

class RetrieverCacheParentWrapper
{
    private $storedChild;

    public function setChild(RetrieverCacheChild $child): void
    {
        $this->storedChild = $child;
    }
}

class RetrieverCacheInheritedWrapper extends RetrieverCacheParentWrapper
{
}
