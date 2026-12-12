# EmbedsOne and EmbedsMany propagation on create, update and delete

An inverse relationship has two shapes on the target side: an **EmbedsMany** list (a team holds a copy of each of its players) or an **EmbedsOne** field (a player holds one copy of its team). This page states exactly what the package writes on each shape when the source is created, updated, moved and deleted, in both sync modes, with an example that the test suite runs.

Scope: inverse relationships declared in `$mongoRelation` with a target (`modelTarget`, `methodOnTarget`, `modelOnTarget`, optional `typeOnTarget`), written through `storeWithSync()`, `updateWithSync()` and `destroyWithSync()`, or in background mode by plain Eloquent saves and deletes. Referenced relationships (`HasOne` / `HasMany`) are covered in [referenced-relationships.md](referenced-relationships.md).

## What is written

| Operation on the source | `EmbedsMany` inverse (list) | `EmbedsOne` inverse (field) |
| --- | --- | --- |
| create | the copy is appended to each referenced target | the copy replaces the field of each referenced target |
| update of a copied field | the copy is rewritten in place on each referenced target | the field is rewritten |
| update that drops a target | the copy is pulled from the dropped target | synchronous mode: **not cleared**; background mode: cleared |
| delete (`destroyWithSync()`) | the copy is pulled from each target | synchronous mode: **not cleared**; background mode: cleared |

The source side always stores what its request sent (`EmbedsMany`: a list; `EmbedsOne`: one object).

## Example: teams and players

A player embeds its team (`EmbedsOne`); a team embeds a summary of each player (`EmbedsMany`).

<!-- example:team-players:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Team extends MDModel
{
    protected $items = ['name' => []];

    protected $mongoRelation = [
        'players' => [
            'type' => 'EmbedsMany',
            'model' => MiniPlayer::class,
            'modelTarget' => Player::class,
            'methodOnTarget' => 'team',
            'modelOnTarget' => MiniTeam::class,
            'typeOnTarget' => 'EmbedsOne',
        ],
    ];

    public function players()
    {
        return $this->embedsMany(MiniPlayer::class);
    }
}
```

<!-- example:team-players:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Player extends MDModel
{
    protected $items = ['name' => [], 'number' => []];

    protected $mongoRelation = [
        'team' => [
            'type' => 'EmbedsOne',
            'model' => MiniTeam::class,
            'modelTarget' => Team::class,
            'methodOnTarget' => 'players',
            'modelOnTarget' => MiniPlayer::class,
        ],
    ];

    public function team()
    {
        return $this->embedsOne(MiniTeam::class);
    }
}
```

<!-- example:team-players:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniTeam extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => []];
}
```

<!-- example:team-players:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniPlayer extends DefaultMini
{
    protected $items = ['ref_id' => [], 'name' => [], 'number' => []];
}
```

### Create

<!-- example:team-players:run -->
```php
use App\Models\Player;
use App\Models\Team;
use Illuminate\Http\Request;

$red = (new Team)->storeWithSync(new Request(['name' => 'Red', 'players' => null]));
$blue = (new Team)->storeWithSync(new Request(['name' => 'Blue', 'players' => null]));

$player = (new Player)->storeWithSync(new Request([
    'name' => 'Ada',
    'number' => 7,
    'team' => json_encode([['ref_id' => $red->id, 'name' => 'Red']]),
]));
```

Stored documents are shown without `created_at` / `updated_at` and, from the Unreleased version on, without the sync bookkeeping fields `_sync_revision`, `_sync_epoch` and `_sync_refs` ([concurrency](concurrency.md)).

<!-- example:team-players:stored teams -->
```json
{
    "_id": "RED_ID",
    "name": "Red",
    "players": [
        {"ref_id": "PLAYER_ID", "name": "Ada", "number": 7}
    ]
}
```

### Update and move

Changing the number rewrites the copy; sending another team moves the copy from the old team's list to the new one:

<!-- example:team-players:run -->
```php
Player::findOrFail($player->id)->updateWithSync(new Request([
    'name' => 'Ada',
    'number' => 10,
    'team' => json_encode([['ref_id' => $blue->id, 'name' => 'Blue']]),
]));
```

<!-- example:team-players:stored teams -->
```json
{
    "_id": "RED_ID",
    "name": "Red",
    "players": []
}
```

<!-- example:team-players:stored teams -->
```json
{
    "_id": "BLUE_ID",
    "name": "Blue",
    "players": [
        {"ref_id": "PLAYER_ID", "name": "Ada", "number": 10}
    ]
}
```

Renaming the team rewrites the `EmbedsOne` copy inside the player:

<!-- example:team-players:run -->
```php
Team::findOrFail($blue->id)->updateWithSync(new Request(['name' => 'Blue Wolves']), [], ['request_type' => 'partial']);
```

<!-- example:team-players:stored players -->
```json
{
    "_id": "PLAYER_ID",
    "name": "Ada",
    "number": 10,
    "team": {"ref_id": "BLUE_ID", "name": "Blue Wolves"}
}
```

### Delete

<!-- example:team-players:run -->
```php
$reserve = (new Player)->storeWithSync(new Request([
    'name' => 'Grace',
    'number' => 12,
    'team' => json_encode([['ref_id' => $blue->id, 'name' => 'Blue Wolves']]),
]));

Player::findOrFail($reserve->id)->destroyWithSync();
```

The deleted player's copy is pulled from the team's `EmbedsMany` list:

<!-- example:team-players:stored teams -->
```json
{
    "_id": "BLUE_ID",
    "name": "Blue Wolves",
    "players": [
        {"ref_id": "PLAYER_ID", "name": "Ada", "number": 10}
    ]
}
```

### Known limitation: EmbedsOne inverses on the synchronous path

Deleting the **team** removes a source whose copies live in `EmbedsOne` fields. In the default synchronous mode those fields are not cleared (the 3.x behaviour, kept in 4.x): the player still shows the deleted team.

<!-- example:team-players:run -->
```php
Team::findOrFail($blue->id)->destroyWithSync();
```

<!-- example:team-players:stored players -->
```json
{
    "_id": "PLAYER_ID",
    "name": "Ada",
    "number": 10,
    "team": {"ref_id": "BLUE_ID", "name": "Blue Wolves"}
}
```

Background mode clears them. With the same models and `MONGO_AUTO_SYNC_BACKGROUND_SYNC=true`:

<!-- example:team-players:env -->
```dotenv
MONGO_AUTO_SYNC_BACKGROUND_SYNC=true
MONGO_AUTO_SYNC_QUEUE_CONNECTION=redis
MONGO_AUTO_SYNC_QUEUE_NAME=mongo_auto_sync
```

<!-- example:team-players:run -->
```php
$green = (new Team)->storeWithSync(new Request(['name' => 'Green', 'players' => null]));

$rookie = (new Player)->storeWithSync(new Request([
    'name' => 'Linus',
    'number' => 4,
    'team' => json_encode([['ref_id' => $green->id, 'name' => 'Green']]),
]));
```

A worker adds the rookie to the team's `players` list; then the team is deleted and a second job clears the copies it finds there:

<!-- example:team-players:worker -->
```bash
php artisan queue:work redis --queue=mongo_auto_sync
```

<!-- example:team-players:run -->
```php
Team::findOrFail($green->id)->destroyWithSync();
```

<!-- example:team-players:worker -->
```bash
php artisan queue:work redis --queue=mongo_auto_sync
```

<!-- example:team-players:stored players -->
```json
{
    "_id": "ROOKIE_ID",
    "name": "Linus",
    "number": 4,
    "team": null
}
```

The delete job clears the copies on the targets that the deleted document lists when it is deleted. A copy whose own job had not run yet (the team did not list the rookie) is not found and stays: let the queue drain before bulk deletes, and check with `php artisan mongo-sync:analyse`.

Workarounds in synchronous mode: use background mode for relationships whose inverse is `EmbedsOne`; or clear the field yourself after `destroyWithSync()` (for example `Player::where('team.ref_id', $id)->update(['team' => null])`); `php artisan mongo-sync:analyse` lists such copies.

## Not supported in 4.1

- **Nested targets beyond level one.** Only the copies of the source are written. If `MiniPlayer` embedded something of its own, or a target's copy were copied again into a third collection, those copies would not follow. Re-save the intermediate document, or keep nested data out of mini models. A recursive design is a proposal, not implemented ([design](../architecture/recursive-target-sync.md)).
- **Ordering of concurrent writes** of the same source ([consistency.md](consistency.md)).
- **Writes outside the sync methods** in synchronous mode (plain `save()` / `delete()`, raw queries).

Related: [inverse sync details](inverse-sync.md), [known limitations](known-limitations.md), [queued propagation](queued-denormalized-sync.md), [FAQ](faq.md).
