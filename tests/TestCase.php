<?php

namespace Tests;

use Illuminate\Database\Eloquent\Model;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use MongoDB\Laravel\MongoDBServiceProvider;
use OfflineAgency\MongoAutoSync\Helpers\IdBatch;
use OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider;
use OfflineAgency\MongoAutoSync\Outbox\DurableSync;
use OfflineAgency\MongoAutoSync\Relationships\TargetWriter;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Tests\Models\AnaPfxSource;
use Tests\Models\AnaPfxTarget;
use Tests\Models\AnaTarget;
use Tests\Models\SmpCounted;
use Tests\Models\SmpItem;
use Tests\Models\WrtChild;
use Tests\Models\WrtParent;
use Tests\Models\WrtSource;
use Tests\Models\WrtTarget;

abstract class TestCase extends BaseTestCase
{
    use MockeryPHPUnitIntegration, SyncHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Model::setConnectionResolver($this->app['db']);
        self::resetStaticState();
    }

    /**
     * Process-wide state that outlives a test: the hooks of the fixture models (static scopes, connections,
     * counters) and the default collations cached by IdBatch (tests drop and recreate collections). Every test
     * starts from the defaults, whatever ran before it, so the suite passes in any order.
     */
    private static function resetStaticState(): void
    {
        IdBatch::flushCollations();
        TargetWriter::$beforeClaim = null;
        AnaPfxSource::$testConnection = AnaPfxTarget::$testConnection = null;
        AnaTarget::$scope = WrtSource::$scope = WrtTarget::$scope = WrtChild::$scope = null;
        WrtParent::$childrenScope = WrtParent::$singleScope = null;
        WrtTarget::$reshape = WrtChild::$reshape = null;
        SmpCounted::$applied = 0;
        SmpCounted::$shape = null;
        SmpItem::$tenant = null;
        DurableSync::$transactionSupport = null;
    }

    protected function getPackageProviders($app)
    {
        return [
            MongoDBServiceProvider::class,
            MongoAutoSyncServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('laravel-mongo-auto-sync.model_path', './tests/Models');
        $app['config']->set('laravel-mongo-auto-sync.model_namespace', 'Tests\Models');

        $config = require 'config/database.php';

        $app['config']->set('app.key', 'ZsZewWyUJ5FsKp9lMwv4tYbNlegQilM7');

        $app['config']->set('database.default', 'mongodb');
        $app['config']->set('database.connections.mongodb', $config['connections']['mongodb']);
        $app['config']->set('database.connections.mongodb2', $config['connections']['mongodb']);
        $app['config']->set('database.connections.dsn_mongodb', $config['connections']['dsn_mongodb']);
        $app['config']->set('database.connections.dsn_mongodb_db', $config['connections']['dsn_mongodb_db']);

        $app['config']->set('auth.model', 'User');
        $app['config']->set('auth.providers.users.model', 'User');
        $app['config']->set('cache.driver', 'array');

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('queue.connections.mongodb', [
            'driver' => 'mongodb',
            'connection' => 'mongodb',
            'table' => 'jobs',
            'queue' => 'default',
            'expire' => 60,
        ]);
        $app['config']->set('queue.failed.database', 'mongodb2');
    }
}
