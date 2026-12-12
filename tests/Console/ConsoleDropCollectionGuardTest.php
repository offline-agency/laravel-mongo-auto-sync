<?php

use Illuminate\Support\Facades\Artisan;
use Tests\ConsoleFixtures\Catalog\Nested\Widget;

beforeEach(function () {
    config()->set('laravel-mongo-auto-sync.model_path', __DIR__.'/../ConsoleFixtures/Catalog');
    config()->set('laravel-mongo-auto-sync.model_namespace', 'Tests\ConsoleFixtures\Catalog');
    Widget::truncate();
    foreach (['a', 'b'] as $code) {
        $widget = new Widget;
        $widget->code = $code;
        $widget->save();
    }
});

afterEach(function () {
    Widget::truncate();
});

test('drop:collection refuses to run outside local and testing without --force', function (string $environment) {
    app()->detectEnvironment(fn () => $environment);

    expect(Artisan::call('drop:collection', ['collection_name' => 'widget']))->toBe(1)
        ->and(Artisan::output())->toContain('--force')->toContain($environment)
        ->and(Widget::count())->toBe(2);
})->with(['production', 'staging']);

test('drop:collection runs outside local and testing with --force', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(Artisan::call('drop:collection', ['collection_name' => 'widget', '--force' => true]))->toBe(0)
        ->and(Widget::count())->toBe(0);
});

test('drop:collection runs without --force in the local and testing environments', function (string $environment) {
    app()->detectEnvironment(fn () => $environment);

    expect(Artisan::call('drop:collection', ['collection_name' => 'widget']))->toBe(0)
        ->and(Widget::count())->toBe(0);
})->with(['local', 'testing']);
