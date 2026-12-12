# Inverse embedded relationship synchronization after Eloquent model changes

When two MongoDB documents embed a copy of each other (a contract stores a summary of its client, the client stores a list of its contracts), every change on one side must reach the copies on the other side. This page shows which model changes keep those **inverse embedded relationships** in sync, and which ones do not.

Requirements: the package installed ([installation.md](installation.md)), models extending `MDModel`. Everything on this page works in the default synchronous mode unless a section says otherwise.

## The rule in one table

| How you change the model | Synchronous mode (default) | Background mode (`use_background_sync=true`) |
| --- | --- | --- |
| `storeWithSync()`, `updateWithSync()`, `destroyWithSync()` | copies updated before the call returns | copies updated by a queued job |
| plain Eloquent `save()`, `update()`, `delete()` | **copies not touched** | the package's Eloquent observer queues a job when references or fields changed |
| raw queries (`Model::query()->update()`, the MongoDB driver, another service) | not seen | not seen |

The Eloquent observer (`MongoAutoSyncObserver`) is registered on every `MDModel`, but it only dispatches work in background mode. In the default mode, write through the `*WithSync()` methods; a plain `save()` changes the source document only.

## Declaring both sides

Each side declares the relationship and its inverse once, in `$mongoRelation`. A contract embeds one client summary (`EmbedsOne`); a client embeds a summary of each of its contracts (`EmbedsMany`). The summaries are **mini models**: small `DefaultMini` classes whose `$items` are the fields copied to the other side, plus `ref_id`, the `_id` of the original.

<!-- example:client-contracts:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Client extends MDModel
{
    protected $items = [
        'name' => [],
        'city' => [],
    ];

    protected $mongoRelation = [
        'contracts' => [
            'type' => 'EmbedsMany',
            'model' => MiniContract::class,      // what the client stores about each contract
            'modelTarget' => Contract::class,    // the other side
            'methodOnTarget' => 'client',        // the inverse relationship on Contract
            'modelOnTarget' => MiniClient::class, // what each contract stores about the client
            'typeOnTarget' => 'EmbedsOne',       // a contract holds one client
        ],
    ];

    public function contracts()
    {
        return $this->embedsMany(MiniContract::class);
    }
}
```

<!-- example:client-contracts:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

class Contract extends MDModel
{
    protected $items = [
        'title' => [],
        'amount' => [],
    ];

    protected $mongoRelation = [
        'client' => [
            'type' => 'EmbedsOne',
            'model' => MiniClient::class,
            'modelTarget' => Client::class,
            'methodOnTarget' => 'contracts',
            'modelOnTarget' => MiniContract::class,
        ],
    ];

    public function client()
    {
        return $this->embedsOne(MiniClient::class);
    }
}
```

Only the fields listed in the mini models are denormalized: the contract keeps the client's `name`, not its `city`.

<!-- example:client-contracts:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniClient extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'name' => [],
    ];
}
```

<!-- example:client-contracts:model -->
```php
<?php

namespace App\Models;

use OfflineAgency\MongoAutoSync\Http\Models\DefaultMini;

class MiniContract extends DefaultMini
{
    protected $items = [
        'ref_id' => [],
        'title' => [],
    ];
}
```

`php artisan mongo-sync:check-config` checks that both declarations name existing models and carry the target keys.

## Creating: the inverse copy is added

<!-- example:client-contracts:run -->
```php
use App\Models\Client;
use App\Models\Contract;
use Illuminate\Http\Request;

$client = (new Client)->storeWithSync(new Request([
    'name' => 'Acme',
    'city' => 'Padua',
    'contracts' => null,   // a full request names every relationship, empty ones included
]));

$contract = (new Contract)->storeWithSync(new Request([
    'title' => 'Maintenance 2027',
    'amount' => 1200,
    'client' => json_encode([['ref_id' => $client->id, 'name' => 'Acme']]),
]));
```

Stored documents are shown without `created_at` / `updated_at` and, from the Unreleased version on, without the sync bookkeeping fields `_sync_revision`, `_sync_epoch` and `_sync_refs` ([concurrency](concurrency.md)).

The `contracts` collection stores what the request sent:

<!-- example:client-contracts:stored contracts -->
```json
{
    "_id": "CONTRACT_ID",
    "title": "Maintenance 2027",
    "amount": 1200,
    "client": {"ref_id": "CLIENT_ID", "name": "Acme"}
}
```

and the package added the inverse copy to the client, without an observer of your own:

<!-- example:client-contracts:stored clients -->
```json
{
    "_id": "CLIENT_ID",
    "name": "Acme",
    "city": "Padua",
    "contracts": [
        {"ref_id": "CONTRACT_ID", "title": "Maintenance 2027"}
    ]
}
```

## Updating: the copies follow the source

Renaming the client with `updateWithSync()` rewrites the client summary inside every contract that references it. A partial request changes only the fields it carries and leaves the client's own `contracts` list as stored:

<!-- example:client-contracts:run -->
```php
$client = Client::findOrFail($client->id);   // reload: the contract copy was added after $client was read
$client->updateWithSync(new Request(['name' => 'Acme Corporation']), [], ['request_type' => 'partial']);
```

The copies to update are read from the instance you call `updateWithSync()` on. An instance read before another request added a copy to it (here, `$client` was read before the contract existed) does not know that copy: load the model in the request that updates it, as a controller does with `Client::findOrFail($id)`.

<!-- example:client-contracts:stored contracts -->
```json
{
    "_id": "CONTRACT_ID",
    "title": "Maintenance 2027",
    "amount": 1200,
    "client": {"ref_id": "CLIENT_ID", "name": "Acme Corporation"}
}
```

## A plain save() does not sync in the default mode

<!-- example:client-contracts:run -->
```php
$client->name = 'Acme Inc.';
$client->save();   // the client document changes; the contracts keep the old copy
```

<!-- example:client-contracts:stored contracts -->
```json
{
    "_id": "CONTRACT_ID",
    "title": "Maintenance 2027",
    "amount": 1200,
    "client": {"ref_id": "CLIENT_ID", "name": "Acme Corporation"}
}
```

If parts of your application write with plain Eloquent calls (seeders, admin panels, imports), either route those writes through `updateWithSync()`, switch to background mode (where the observer queues the job, see [queued-denormalized-sync.md](queued-denormalized-sync.md)), or repair afterwards with `php artisan mongo-sync:sync-collection` ([console-commands.md](console-commands.md)).

## Deleting: the copy is removed from the other side

<!-- example:client-contracts:run -->
```php
$contract->destroyWithSync();
```

<!-- example:client-contracts:stored clients -->
```json
{
    "_id": "CLIENT_ID",
    "name": "Acme Inc.",
    "city": "Padua",
    "contracts": []
}
```

Deleting the other way round (the client, whose copy lives in the contracts' `EmbedsOne`) does **not** clear the contracts' `client` field in synchronous mode; background mode does. See [EmbedsOne and EmbedsMany propagation](embedsone-embedsmany-propagation.md#known-limitation-embedsone-inverses-on-the-synchronous-path).

## Limitations

- Only the first level is synchronised: if `MiniClient` embedded something of its own, the copies of copies would not follow ([known-limitations.md](known-limitations.md)).
- The source stores the copy the request sends: the package does not look up `name` from the client when the contract is written. Build the payload from the stored client when the client is not trusted ([security.md](security.md#what-the-package-does-not-guarantee)).
- A full request must name every relationship and every item; use `['request_type' => 'partial']` for forms that post a subset ([embedded-relationships.md](embedded-relationships.md#full-and-partial-requests)).
- Two concurrent writes of the same source are not ordered ([consistency.md](consistency.md)).

Related: [what is written on the targets](inverse-sync.md), [synchronous vs background sync](sync-modes.md), [FAQ](faq.md).
