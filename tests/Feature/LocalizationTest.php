<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Follows\Tests\Feature;

use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Pharaonic\Laravel\Follows\FollowsServiceProvider;
use Pharaonic\Laravel\Follows\Tests\Fixtures\Post;
use Pharaonic\Laravel\Follows\Tests\Fixtures\User;
use Pharaonic\Laravel\Follows\Tests\TestCase;

class LocalizationTest extends TestCase
{
    public function test_messages_follow_the_application_locale(): void
    {
        $user = User::create();

        $this->assertStringContainsString('The followable ['.Post::class.'] is not saved', $this->failure($user, new Post));

        $this->app->setLocale('ar');
        $this->assertStringContainsString('النموذج المُتابَع ['.Post::class.'] غير محفوظ', $this->failure($user, new Post));

        $this->app->setLocale('en');
        $this->assertStringContainsString('The followable ['.Post::class.'] is not saved', $this->failure($user, new Post));
    }

    public function test_every_english_message_has_an_arabic_translation(): void
    {
        $english = require __DIR__.'/../../resources/lang/en/messages.php';
        $arabic = require __DIR__.'/../../resources/lang/ar/messages.php';

        $this->assertSame(array_keys($english), array_keys($arabic));
        $this->assertSame(array_keys($english['sides']), array_keys($arabic['sides']));
    }

    public function test_the_application_can_override_a_message(): void
    {
        // Load the package lines first, as a published override in lang/vendor/follows is merged over them.
        $this->app['translator']->get('follows::messages.unsaved');
        $this->app['translator']->addLines(['messages.unsaved' => 'Save the :side first.'], 'en', 'follows');

        $this->assertSame('Save the followable first.', $this->failure(User::create(), new Post));
    }

    public function test_the_translations_are_published_to_lang_vendor_follows(): void
    {
        $source = realpath(__DIR__.'/../../resources/lang');

        foreach (['pharaonic', 'laravel-follows', 'pharaonic-translations', 'follows-translations'] as $tag) {
            $published = [];

            foreach (ServiceProvider::pathsToPublish(FollowsServiceProvider::class, $tag) as $from => $to) {
                $published[realpath($from) ?: $from] = $to;
            }

            $this->assertArrayHasKey($source, $published, $tag);
            $this->assertSame($this->app->resourcePath('lang/vendor/follows'), $published[$source]);
        }
    }

    private function failure(User $user, Post $post): string
    {
        try {
            $user->follow($post);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        $this->fail('The unsaved followable was accepted.');
    }
}
