<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Models\Article;

beforeEach(function () {
    $this->modelsDir = sys_get_temp_dir().'/lmas-models-'.uniqid();
    File::makeDirectory($this->modelsDir, 0777, true);
});

afterEach(fn () => File::deleteDirectory($this->modelsDir));

it('generates documentation with plain fields and relationships', function () {
    expect(Artisan::call('model-doc:generate', ['collection_name' => 'Article']))->toBe(0);

    expect(Artisan::output())
        ->toContain('@property array $title')
        ->toContain('@property string $visibility')
        ->toContain('Relationships')
        ->toContain('@property Tests\Models\MiniCategory $primarycategory');
});

it('generates documentation without relationships', function () {
    expect(Artisan::call('model-doc:generate', ['collection_name' => 'MiniArticle']))->toBe(0);

    expect(Artisan::output())
        ->toContain('@property string $ref_id')
        ->not->toContain('Relationships');
});

it('generates documentation using other_models', function () {
    $emptyDir = $this->modelsDir.'/Empty';
    File::makeDirectory($emptyDir);
    config()->set('laravel-mongo-auto-sync.model_path', $emptyDir);
    config()->set('laravel-mongo-auto-sync.other_models', [
        'article' => ['model_path' => $emptyDir, 'model_namespace' => 'Tests\Models'],
    ]);

    $this->artisan('model-doc:generate', ['collection_name' => 'article'])
        ->expectsOutputToContain('@property array $title')
        ->assertExitCode(0);
});

it('fails to generate documentation for an unknown model', function () {
    $this->artisan('model-doc:generate', ['collection_name' => 'ModelThatDoesNotExist']);
})->throws(Exception::class, 'Error ModelThatDoesNotExist Model not found');

it('warns when dropping a collection without records', function () {
    Article::truncate();

    $this->artisan('drop:collection', ['collection_name' => 'Article'])
        ->expectsOutputToContain('No record found on collection article')
        ->assertExitCode(0);
});

it('fails to drop a collection when the models directory is missing', function () {
    config()->set('laravel-mongo-auto-sync.model_path', 'path_that_does_not_exist');

    $this->artisan('drop:collection', ['collection_name' => 'Article']);
})->throws(Exception::class, 'Error directory path_that_does_not_exist not found');

it('drops a collection using other_models', function () {
    Article::truncate();
    $emptyDir = $this->modelsDir.'/Empty';
    File::makeDirectory($emptyDir);
    config()->set('laravel-mongo-auto-sync.model_path', $emptyDir);
    config()->set('laravel-mongo-auto-sync.other_models', [
        'article' => ['model_path' => $emptyDir, 'model_namespace' => 'Tests\Models'],
    ]);

    $this->artisan('drop:collection', ['collection_name' => 'article'])
        ->expectsOutputToContain('No record found on collection article')
        ->assertExitCode(0);
});
