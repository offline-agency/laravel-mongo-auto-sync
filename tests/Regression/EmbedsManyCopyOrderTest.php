<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use Tests\Models\Article;
use Tests\Models\Category;

/*
 * Updating a target source (a category) rewrote its copy at the END of every EmbedsMany that holds it (the categories
 * of an article): the order the user chose was lost. Found by the laravel-mongodb-blog benchmark (#44). The copy now
 * keeps its position; duplicates after it are dropped; a source without a copy is still appended.
 */

beforeEach(function () {
    foreach (['articles', 'categories'] as $collection) {
        DB::connection('mongodb')->getCollection($collection)->drop();
    }
});

/**
 * @return list<string> the slugs of the article's categories, in stored order
 */
function copyOrderSlugs(string $articleId): array
{
    $article = DB::connection('mongodb')->getCollection('articles')
        ->findOne(['_id' => new ObjectId($articleId)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);

    return array_map(fn (array $mini) => is_array($mini['slug']) ? (string) reset($mini['slug']) : (string) $mini['slug'], $article['categories']);
}

/**
 * @return array{0: Article, 1: Category, 2: Category, 3: Category}
 */
function copyOrderArticle(object $test): array
{
    $first = $test->createCategory(['name' => 'first', 'slug' => 'first']);
    $second = $test->createCategory(['name' => 'second', 'slug' => 'second']);
    $third = $test->createCategory(['name' => 'third', 'slug' => 'third']);
    $test->createArticles([
        'primarycategory' => $test->getMiniCategory($first->id),
        'categories' => $test->getMiniCategory([$first->id, $second->id, $third->id]),
    ]);

    return [Article::query()->firstOrFail(), $first, $second, $third];
}

it('keeps the position of the copy when the target source is updated synchronously', function () {
    [$article, , $second] = copyOrderArticle($this);
    expect(copyOrderSlugs($article->id))->toBe(['first', 'second', 'third']);

    Category::findOrFail($second->id)->updateWithSync(new Request, ['slug' => 'second-renamed'], ['request_type' => 'partial']);

    expect(copyOrderSlugs($article->id))->toBe(['first', 'second-renamed', 'third']);
});

it('keeps the position of the copy when the target source is updated by a queued job', function () {
    [$article, $first] = copyOrderArticle($this);
    config(['laravel-mongo-auto-sync.use_background_sync' => true, 'queue.default' => 'mongodb', 'laravel-mongo-auto-sync.queue_connection' => 'mongodb']);

    Category::findOrFail($first->id)->updateWithSync(new Request, ['slug' => 'first-renamed'], ['request_type' => 'partial']);
    runQueueWorker();

    expect(copyOrderSlugs($article->id))->toBe(['first-renamed', 'second', 'third']);
});

it('drops the duplicates of a copy that follow its first position', function () {
    [$article, , $second] = copyOrderArticle($this);
    $articles = DB::connection('mongodb')->getCollection('articles');
    $stored = $articles->findOne(['_id' => new ObjectId($article->id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
    $articles->updateOne(['_id' => new ObjectId($article->id)], ['$push' => ['categories' => $stored['categories'][1]]]);
    expect(copyOrderSlugs($article->id))->toBe(['first', 'second', 'third', 'second']);

    Category::findOrFail($second->id)->updateWithSync(new Request, ['slug' => 'second-renamed'], ['request_type' => 'partial']);

    expect(copyOrderSlugs($article->id))->toBe(['first', 'second-renamed', 'third']);
});
