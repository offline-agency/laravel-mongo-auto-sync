<?php

namespace Tests\NestedFixtures;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Target of NtsArticle: copies at 'articles' / 'main_article' and inside its embedded documents.
 */
class NtsCategory extends MDModel
{
    /**
     * @var (Closure(Builder<NtsCategory>): mixed)|null a global scope the tests configure
     */
    public static ?Closure $scope = null;

    /**
     * @var bool true = the target is written without updated_at
     */
    public static bool $untimed = false;

    protected $table = 'nts_categories';

    protected $items = [
        'name' => [],
    ];

    protected $mongoRelation = [
        'articles' => ['type' => 'EmbedsMany', 'model' => NtsMiniArticle::class, 'has-target' => false],
        'main_article' => ['type' => 'EmbedsOne', 'model' => NtsMiniArticle::class, 'has-target' => false],
        'highlights' => ['type' => 'EmbedsMany', 'model' => NtsMiniArticle::class, 'has-target' => false],
        'sections' => ['type' => 'EmbedsMany', 'model' => NtsSection::class, 'has-target' => false],
        'meta' => ['type' => 'EmbedsOne', 'model' => NtsMeta::class, 'has-target' => false],
        'related' => ['type' => 'EmbedsMany', 'model' => NtsMiniCategory::class, 'has-target' => false],
    ];

    public function usesTimestamps(): bool
    {
        return ! static::$untimed && parent::usesTimestamps();
    }

    protected static function booted(): void
    {
        static::addGlobalScope('nts', function (Builder $builder) {
            if (static::$scope !== null) {
                (static::$scope)($builder);
            }
        });
    }
}
