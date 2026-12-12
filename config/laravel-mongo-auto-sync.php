<?php

return [
    'model_path' => app_path().'/Models',
    'model_namespace' => 'App\Models',
    'other_models' => [
        'user' => [
            'model_path' => app_path(),
            'model_namespace' => 'App',
        ],
    ],
    // null = the application's default queue connection / queue
    'queue_connection' => env('MONGO_AUTO_SYNC_QUEUE_CONNECTION'),
    'queue_name' => env('MONGO_AUTO_SYNC_QUEUE_NAME'),
    // true = target collections are synced by a queued job (eventual consistency, a worker is required)
    'use_background_sync' => (bool) env('MONGO_AUTO_SYNC_BACKGROUND_SYNC', false),
    // true = the synchronous path also removes the source from the EmbedsOne targets it stops referencing and when it
    // is deleted, as the background path always does; false = 3.x behaviour (the EmbedsOne copy stays)
    'clean_embeds_one_targets' => (bool) env('MONGO_AUTO_SYNC_CLEAN_EMBEDS_ONE_TARGETS', false),
    'logging' => (bool) env('MONGO_AUTO_SYNC_LOGGING', false),
    // a full request without a relationship key: 'throw' (InvalidRequestException, #55) or 'keep' (the stored
    // relationship is kept and its targets receive the updated source, as in a partial request)
    'missing_relationships' => env('MONGO_AUTO_SYNC_MISSING_RELATIONSHIPS', 'throw'),
    // null, or a class implementing OfflineAgency\MongoAutoSync\Context\SyncContextResolver for tenant databases
    'context_resolver' => null,
    // experimental: copies of a source declared inside the embedded documents of a target ('nestedTargets' of a
    // relationship, docs/4.x/nested-targets.md). max_depth = segments per path, max_targets = target documents one
    // write may reach (NestedTargetBudgetExceededException beyond it)
    'nested_targets' => [
        'enabled' => (bool) env('MONGO_AUTO_SYNC_NESTED_TARGETS', false),
        'max_depth' => 3,
        'max_targets' => 500,
    ],
];
