<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Tests\Feature;

use Illuminate\Support\ServiceProvider;
use Pharaonic\Laravel\Follows\FollowsServiceProvider;
use Pharaonic\Laravel\Follows\Tests\TestCase;

class ServiceProviderTest extends TestCase
{
    public function test_the_provider_is_registered(): void
    {
        $this->assertNotEmpty($this->app->getProviders(FollowsServiceProvider::class));
    }

    public function test_the_configuration_defaults_are_merged(): void
    {
        $this->assertSame('follows', $this->app['config']->get('pharaonic.follows.table'));
        $this->assertTrue($this->app['config']->get('pharaonic.follows.cleanup_on_delete'));
    }

    public function test_the_configuration_is_published_to_config_pharaonic(): void
    {
        $source = (string) realpath(__DIR__.'/../../config/follows.php');

        foreach (['pharaonic', 'laravel-follows', 'pharaonic-config', 'follows-config'] as $tag) {
            $paths = ServiceProvider::pathsToPublish(FollowsServiceProvider::class, $tag);
            $published = [];

            foreach ($paths as $from => $to) {
                $published[self::normalizedPath(realpath($from) ?: $from)] = self::normalizedPath($to);
            }

            $this->assertArrayHasKey(self::normalizedPath($source), $published, $tag);
            $this->assertSame(self::normalizedPath($this->app->configPath('pharaonic/follows.php')), $published[self::normalizedPath($source)], $tag);
        }
    }

    public function test_the_migrations_are_published_to_database_migrations(): void
    {
        $source = (string) realpath(__DIR__.'/../../database/migrations');

        foreach (['pharaonic', 'laravel-follows', 'pharaonic-migrations', 'follows-migrations'] as $tag) {
            $published = [];

            foreach (ServiceProvider::pathsToPublish(FollowsServiceProvider::class, $tag) as $from => $to) {
                $published[self::normalizedPath(realpath($from) ?: $from)] = self::normalizedPath($to);
            }

            $this->assertArrayHasKey(self::normalizedPath($source), $published, $tag);
            $this->assertSame(self::normalizedPath($this->app->databasePath('migrations')), $published[self::normalizedPath($source)], $tag);
        }
    }

    public function test_the_configuration_survives_config_cache(): void
    {
        // What config:cache does: var_export the whole repository and require it back.
        $file = tempnam(sys_get_temp_dir(), 'follows-config-');
        $this->assertIsString($file);
        file_put_contents($file, '<?php return '.var_export($this->app['config']->all(), true).';'.PHP_EOL);
        $cached = require $file;
        unlink($file);

        $this->assertSame(['table' => 'follows', 'cleanup_on_delete' => true, 'events' => true], $cached['pharaonic']['follows']);
    }

    /**
     * The path with forward slashes, so Windows paths compare equal.
     */
    private static function normalizedPath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
