<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Pharaonic\Laravel\Follows\FollowsServiceProvider;

test('the provider is registered', function () {
    $this->assertNotEmpty($this->app->getProviders(FollowsServiceProvider::class));
});

test('the configuration defaults are merged', function () {
    $this->assertSame('follows', $this->app['config']->get('pharaonic.follows.table'));
    $this->assertTrue($this->app['config']->get('pharaonic.follows.cleanup_on_delete'));
});

test('the configuration is published to config pharaonic', function () {
    $source = (string) realpath(__DIR__.'/../../config/follows.php');

    foreach (['pharaonic', 'laravel-follows', 'pharaonic-config', 'follows-config'] as $tag) {
        $paths = ServiceProvider::pathsToPublish(FollowsServiceProvider::class, $tag);
        $published = [];

        foreach ($paths as $from => $to) {
            $published[followsNormalizedPath(realpath($from) ?: $from)] = followsNormalizedPath($to);
        }

        $this->assertArrayHasKey(followsNormalizedPath($source), $published, $tag);
        $this->assertSame(followsNormalizedPath($this->app->configPath('pharaonic/follows.php')), $published[followsNormalizedPath($source)], $tag);
    }
});

test('the migrations are published to database migrations', function () {
    $source = (string) realpath(__DIR__.'/../../database/migrations');

    foreach (['pharaonic', 'laravel-follows', 'pharaonic-migrations', 'follows-migrations'] as $tag) {
        $published = [];

        foreach (ServiceProvider::pathsToPublish(FollowsServiceProvider::class, $tag) as $from => $to) {
            $published[followsNormalizedPath(realpath($from) ?: $from)] = followsNormalizedPath($to);
        }

        $this->assertArrayHasKey(followsNormalizedPath($source), $published, $tag);
        $this->assertSame(followsNormalizedPath($this->app->databasePath('migrations')), $published[followsNormalizedPath($source)], $tag);
    }
});

test('the configuration survives config cache', function () {
    // What config:cache does: var_export the whole repository and require it back.
    $file = tempnam(sys_get_temp_dir(), 'follows-config-');
    $this->assertIsString($file);
    file_put_contents($file, '<?php return '.var_export($this->app['config']->all(), true).';'.PHP_EOL);
    $cached = require $file;
    unlink($file);

    $this->assertSame(['table' => 'follows', 'cleanup_on_delete' => true, 'events' => true], $cached['pharaonic']['follows']);
});

/**
 * The path with forward slashes, so Windows paths compare equal.
 */
function followsNormalizedPath(string $path): string
{
    return str_replace('\\', '/', $path);
}
