<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Pharaonic\Laravel\Follows\FollowsServiceProvider;
use Pharaonic\Laravel\Follows\Tests\Fixtures\Post;
use Pharaonic\Laravel\Follows\Tests\Fixtures\User;

test('messages follow the application locale', function () {
    $user = User::create();

    $this->assertStringContainsString('The followable ['.Post::class.'] is not saved', followsFailure($user, new Post));

    $this->app->setLocale('ar');
    $this->assertStringContainsString('النموذج المُتابَع ['.Post::class.'] غير محفوظ', followsFailure($user, new Post));

    $this->app->setLocale('en');
    $this->assertStringContainsString('The followable ['.Post::class.'] is not saved', followsFailure($user, new Post));
});

test('every english message has an arabic translation', function () {
    $english = require __DIR__.'/../../resources/lang/en/messages.php';
    $arabic = require __DIR__.'/../../resources/lang/ar/messages.php';

    $this->assertSame(array_keys($english), array_keys($arabic));
    $this->assertSame(array_keys($english['sides']), array_keys($arabic['sides']));
});

test('the application can override a message', function () {
    // Load the package lines first, as a published override in lang/vendor/follows is merged over them.
    $this->app['translator']->get('follows::messages.unsaved');
    $this->app['translator']->addLines(['messages.unsaved' => 'Save the :side first.'], 'en', 'follows');

    $this->assertSame('Save the followable first.', followsFailure(User::create(), new Post));
});

test('the translations are published to lang vendor follows', function () {
    $source = realpath(__DIR__.'/../../resources/lang');

    foreach (['pharaonic', 'laravel-follows', 'pharaonic-translations', 'follows-translations'] as $tag) {
        $published = [];

        foreach (ServiceProvider::pathsToPublish(FollowsServiceProvider::class, $tag) as $from => $to) {
            $published[realpath($from) ?: $from] = str_replace('\\', '/', $to);
        }

        // Windows mixes separators in the paths Laravel builds.
        $this->assertArrayHasKey($source, $published, $tag);
        $this->assertSame(str_replace('\\', '/', $this->app->resourcePath('lang/vendor/follows')), $published[$source]);
    }
});

function followsFailure(User $user, Post $post): string
{
    try {
        $user->follow($post);
    } catch (InvalidArgumentException $exception) {
        return $exception->getMessage();
    }

    test()->fail('The unsaved followable was accepted.');
}
