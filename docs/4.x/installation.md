# Installation

## Requirements

| Requirement | 4.1 | 4.0.0 |
| --- | --- | --- |
| PHP | ^8.4 (tested: 8.4, 8.5, 8.6; 8.6 with Laravel 12 only) | same |
| `laravel/framework` | ^12.77 \| ^13.46 | ^12.69 \| ^13.30 |
| `mongodb/laravel-mongodb` | ^5.12.2 | ^5.12.2 |
| `ext-mongodb` | ^2.5.10 | ^2.4 |
| `mongodb/mongodb` | 2.4.2 or later (older versions are a declared conflict) | same |
| MongoDB server | 7.0 and 8.0 standalone, 8.0 replica set (tested) | same |

Source: `composer.json`. The tested combinations are in [compatibility.md](compatibility.md). Transactions (the `'transaction' => true` option) need a replica set or a sharded cluster: see [transactions.md](transactions.md).

Composer does not audit PHP extensions: with an older `ext-mongodb`, `composer install` fails on the platform requirement. Upgrade the extension first, for example `pecl install mongodb-2.5.10`.

## Install

```bash
composer require offline-agency/laravel-mongo-auto-sync
```

The service provider `OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider` is registered by package discovery (`extra.laravel.providers` in `composer.json`). It merges the default configuration and registers the [console commands](console-commands.md).

## MongoDB connection

Package models (`MDModel` and its subclasses) use the connection named `mongodb` (`protected $connection = 'mongodb'` in `src/Http/Models/MDModel.php`). Declare it as laravel-mongodb documents it, in `config/database.php`:

```php
// config/database.php (excerpt)
return [
    'connections' => [
        'mongodb' => [
            'driver' => 'mongodb',
            'dsn' => env('MONGODB_URI', 'mongodb://localhost:27017'),
            'database' => env('MONGODB_DATABASE', 'laravel_app'),
        ],
    ],
];
```

A model can override `$connection` to use another MongoDB connection; target sync then runs on the source's connection ([multi-tenancy.md](multi-tenancy.md)).

Collection names come from `$table` (laravel-mongodb 5): `protected $table = 'posts';`. A 3.x model that still declares `$collection` silently uses the default pluralised name.

## Publish the configuration (optional)

```bash
php artisan vendor:publish --provider="OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider" --tag="config"
```

This copies `config/laravel-mongo-auto-sync.php` into your application. Every key is described in [configuration.md](configuration.md); without publishing, the defaults apply and the environment variables still work.

## Verify

```bash
php artisan mongo-sync:check-config   # exit code 0 when every $mongoRelation is complete
```

`mongo-sync:check-config` reads the models under `model_path` (default `app/Models`, namespace `App\Models`). Continue with [getting-started.md](getting-started.md).
