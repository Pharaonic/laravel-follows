<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;

const FOLLOWS_BOOST_ROOT = __DIR__.'/../../resources/boost';

test('the guideline exists and names the skill', function () {
    $guideline = (string) file_get_contents(FOLLOWS_BOOST_ROOT.'/guidelines/core.blade.php');

    expect($guideline)->toContain('pharaonic/laravel-follows')
        ->and($guideline)->toContain('follows-development')
        ->and(substr_count($guideline, '@verbatim'))->toBe(substr_count($guideline, '@endverbatim'));
});

test('the guideline renders through blade with its code intact', function () {
    // Boost compiles the guideline with Blade, with the package's provider loaded.
    $rendered = Blade::render((string) file_get_contents(FOLLOWS_BOOST_ROOT.'/guidelines/core.blade.php'));

    expect($rendered)->not->toContain('@verbatim')
        ->and($rendered)->not->toContain('@endverbatim')
        ->and($rendered)->toContain('<code-snippet name="Add the traits and follow" lang="php">')
        ->and($rendered)->toContain('$user->follow($post);        // true: created; false: it already existed')
        ->and($rendered)->toContain("'followers as followed_by_me' => fn (\$query) => \$query->whereFollower(\$request->user()),")
        ->and($rendered)->toContain('Follow::withoutFollowEvents(fn () => ...)')
        ->and($rendered)->toContain('`follows-development`');
});

test('every skill has frontmatter matching its folder', function () {
    $skills = glob(FOLLOWS_BOOST_ROOT.'/skills/*/SKILL.md') ?: [];
    expect(array_map(fn (string $path): string => basename(dirname($path)), $skills))->toBe(['follows-development']);

    foreach ($skills as $path) {
        $contents = str_replace("\r\n", "\n", (string) file_get_contents($path));
        expect(preg_match('/\A---\n(.*?)\n---\n/s', $contents, $match))->toBe(1);

        $fields = [];

        foreach (explode("\n", $match[1]) as $line) {
            if (preg_match('/^([a-z]+):\s*(.+)$/', $line, $field) === 1) {
                $fields[$field[1]] = $field[2];
            }
        }

        expect($fields['name'] ?? null)->toBe(basename(dirname($path)))
            ->and(trim($fields['description'] ?? ''))->not->toBe('');
    }
});

test('the boost resources ship in the package archive', function () {
    $attributes = (string) file_get_contents(__DIR__.'/../../.gitattributes');

    expect($attributes)->not->toContain('/resources');
});
