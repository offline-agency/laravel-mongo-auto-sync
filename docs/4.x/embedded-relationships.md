# Embedded relationships

How to declare the fields and the embedded relationships of a synced model, and what the request of `storeWithSync()` / `updateWithSync()` must contain. Sources: `src/Traits/MainMongoTrait.php`, `src/Traits/PlainMongoTrait.php`, `src/Traits/RelationshipMongoTrait.php`, `src/Helpers/SyncHelper.php`.

## The models

| Class | Extends | Role |
| --- | --- | --- |
| `Post`, `Tag` | `OfflineAgency\MongoAutoSync\Http\Models\MDModel` | Documents with their own collection. |
| `MiniTag`, `MiniPost` | `OfflineAgency\MongoAutoSync\Http\Models\DefaultMini` | Embedded copies. `DefaultMini` is an `MDModel` whose primary key is `ref_id`. |

```php
use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniTag extends DefaultMini
{
    protected $items = [
        'ref_id' => [],   // the _id of the tag, written by the package
        'name' => [],
        'slug' => [],
    ];
}
```

Each relationship of `$mongoRelation` also needs a relation method with the same name, `embedsMany()` or `embedsOne()` of the mini model (the package's own relation classes, `src/Eloquent/EmbedsRelationships.php`):

```php
class Post extends MDModel
{
    // ...

    public function tags()
    {
        return $this->embedsMany(MiniTag::class);
    }
}
```

## `$items`: the plain fields

Every key of `$items` is a field read from the request. The value is an array of options (all optional):

| Option | Default | Effect |
| --- | --- | --- |
| `is-ml` | `false` | Multi-language field: stored as a map of locales; a request value is stored under the current locale (`cl()`), merged with the stored map. In a relationship payload, a map of locales is stored as it is. |
| `is-md` | `false` | MongoDB date: the request value (a date string) is stored as `UTCDateTime`; `""` / `null` store `null`. |
| `is-editable` | `true` | `false`: the field is written by `storeWithSync()` only; `updateWithSync()` ignores the request value, and the targets receive the stored value. |
| `is-carbon-date` | `false` | On a mini model: the copied value is stored as `UTCDateTime` (a date string, a date or an integer timestamp in milliseconds). |
| `is-array` | `false` | On a mini model: the copied value must be an array (`null` becomes `[]`). |

In a full request every item must be present (`InvalidRequestException: Error - '<key>' attribute not found in the request.`); in a partial request missing items are left unchanged.

## `$mongoRelation`: the embedded relationships

| Key | Required | Meaning |
| --- | --- | --- |
| `type` | yes | `EmbedsMany` or `EmbedsOne` (`HasMany` / `HasOne`: see [referenced-relationships.md](referenced-relationships.md)). |
| `model` | yes | The mini model embedded in this document (`MiniTag::class`). |
| `has-target` | no, default `true` | `false`: an embedded copy with no inverse; nothing is written on other documents. |
| `modelTarget` | with a target | The model of the target documents (`Tag::class`). |
| `methodOnTarget` | with a target | The inverse relationship on the target (`'posts'`). |
| `modelOnTarget` | with a target | The mini model of this document stored on the target (`MiniPost::class`). |
| `typeOnTarget` | no, default `EmbedsMany` | The type of the inverse: `EmbedsMany` (a list of copies) or `EmbedsOne` (a single copy). |

The full list of keys, referenced ones included, is in [api-reference.md](api-reference.md#mongorelation-keys). `php artisan mongo-sync:check-config` reports a missing `type`, `model`, `modelTarget`, `methodOnTarget` or `modelOnTarget`.

An embedded copy without inverse, for example a "main tag" that only the post stores:

```php
class Post extends MDModel
{
    protected $mongoRelation = [
        // ...
        'main_tag' => [
            'type' => 'EmbedsOne',
            'model' => MiniTag::class,
            'has-target' => false,
        ],
    ];
}
```

## The request payload

A relationship is sent as a **JSON string** (as a form field carries it), holding a list of documents:

```json
{
    "title": "Hello MongoDB",
    "body": "First post",
    "tags": "[{\"ref_id\": \"TAG_ID\", \"name\": \"Laravel\", \"slug\": \"laravel\"}]",
    "main_tag": "[{\"ref_id\": \"TAG_ID\", \"name\": \"Laravel\", \"slug\": \"laravel\"}]"
}
```

- `EmbedsMany`: one JSON object per copy. `EmbedsOne`: a list with one object.
- Each object must contain **every item of the mini model** (`ref_id` included); a missing one throws `InvalidConfigurationException: Error - <key> attribute not found in relationship '<method>' of <mini model>.` before anything is written.
- `ref_id` is a string (a 24-hex string is matched against the `ObjectId` too) or an integer; any other type (an object, a list, an operator) throws `InvalidRequestException` before anything is written.
- An empty relationship is `null`, `""`, `"[]"` or `"null"`. Since 4.0 `"0"`, `"false"` and any string that is not valid JSON throw `InvalidRequestException`.
- From PHP, build it with `json_encode()`: `'tags' => json_encode([['ref_id' => $tag->id, 'name' => $tag->name, 'slug' => $tag->slug]])`.

The values of the request objects are what the **source** stores in its embedded copy: the package does not read `name` or `slug` from the tag, it stores what the client sent. Build the payload server-side from the stored targets when the client is not trusted ([security.md](security.md#what-the-package-does-not-guarantee)). What the **targets** receive is built from the source itself: see [inverse-sync.md](inverse-sync.md).

### Nested embedded relationships

A mini model can declare relationships of its own. Their payloads are separate request keys named `<method>-<nested method>` for an `EmbedsOne` and `<method>-<nested method>-<index>` for the item `<index>` of an `EmbedsMany` (for example `tags-aliases-0`). They are required for every embedded document the request sends, also in a partial request. Only the first level is synchronised with targets.

## Full and partial requests

`storeWithSync(Request $request, array $additionalData = [], array $options = [], array $target_additional_data = [])` merges `$additionalData` into the request (`Request::merge()`: a key present in both takes the `$additionalData` value, and the request object you passed is modified), then validates it **before anything is written**. Items and relationships can therefore come from the request, from `$additionalData`, or from both:

| Request | A relationship key is missing |
| --- | --- |
| full (default) | `InvalidRequestException: Missing relationship '<method>' in the request.` |
| full with `missing_relationships = keep` | the stored relationship is kept and its targets are refreshed (a new document stores it empty) |
| partial: `['request_type' => 'partial']` | the stored relationship is kept and its targets are refreshed; missing items are kept too |

```php
// update the tag's name only: its posts stay, and every post gets the new MiniTag
$tag->updateWithSync($request, [], ['request_type' => 'partial']);

// controller data merged into the request
$post = (new Post)->storeWithSync($request, ['tags' => json_encode($tags)]);
```

## Reading embedded copies

`$post->tags` returns the mini models. Collections of package models are `OfflineAgency\MongoAutoSync\Extensions\MongoCollection`, which adds `hasItem($model)` (a copy with `ref_id` equal to the model's id exists), `moveFirst($id)` and `exist()`.

## See also

- [inverse-sync.md](inverse-sync.md): what is written on the targets.
- [api-reference.md](api-reference.md): every option and key.
- [error-handling.md](error-handling.md): the validation exceptions.
