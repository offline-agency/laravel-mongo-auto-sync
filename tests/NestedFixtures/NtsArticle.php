<?php

namespace Tests\NestedFixtures;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Source of the nested-targets tests: its mini model is copied at 'articles' of NtsCategory (methodOnTarget) and at
 * the nested paths of $nestedTargets ('categories', EmbedsMany) / $mainNestedTargets ('main', EmbedsOne).
 */
class NtsArticle extends MDModel
{
    public const PATHS = ['highlights', 'sections.articles', 'sections.lead', 'meta.pick', 'sections.rows.articles', 'meta.blocks.pick'];

    /**
     * @var mixed the nestedTargets of 'categories' (null = not declared)
     */
    public static mixed $nestedTargets = self::PATHS;

    /**
     * @var mixed the nestedTargets of 'main' (null = not declared)
     */
    public static mixed $mainNestedTargets = null;

    protected $table = 'nts_articles';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'categories' => [
            'type' => 'EmbedsMany',
            'model' => NtsMiniCategory::class,
            'modelTarget' => NtsCategory::class,
            'methodOnTarget' => 'articles',
            'modelOnTarget' => NtsMiniArticle::class,
            'typeOnTarget' => 'EmbedsMany',
        ],
        'main' => [
            'type' => 'EmbedsOne',
            'model' => NtsMiniCategory::class,
            'modelTarget' => NtsCategory::class,
            'methodOnTarget' => 'main_article',
            'modelOnTarget' => NtsMiniArticle::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function getMongoRelation(): array
    {
        $relations = parent::getMongoRelation();
        if (static::$nestedTargets !== null) {
            $relations['categories']['nestedTargets'] = static::$nestedTargets;
        }
        if (static::$mainNestedTargets !== null) {
            $relations['main']['nestedTargets'] = static::$mainNestedTargets;
        }

        return $relations;
    }

    public function categories()
    {
        return $this->embedsMany(NtsMiniCategory::class);
    }

    public function main()
    {
        return $this->embedsOne(NtsMiniCategory::class);
    }
}
