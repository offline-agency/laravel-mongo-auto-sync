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
    // opt-in growth limits, checked before the first write they guard (SyncLimitExceededException, an
    // InvalidRequestException; a failed job on the background path). null = unlimited. See docs/4.x/operations.md
    'limits' => [
        // documents in one relationship payload of storeWithSync() / updateWithSync()
        'max_relationship_items' => null,
        // distinct target documents that receive the copy of a source in one write of one relationship
        'max_targets_per_write' => null,
        // copies in the EmbedsMany list of a target once the copy is written
        'max_embedded_copies' => null,
        // estimated BSON size of a target once the copy is written (MongoDB's maximum is 16777216 bytes)
        'max_target_document_bytes' => null,
    ],
];
