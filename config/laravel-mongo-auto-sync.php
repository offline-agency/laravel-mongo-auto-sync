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
    // durable delivery of background sync (docs/4.x/durable-sync.md): false (default, jobs are pushed to the queue),
    // 'outbox' (strict: the source write and its outbox intent are committed in one MongoDB transaction; a
    // standalone server is refused with DurableSyncException) or 'outbox_best_effort' (as 'outbox' on a replica
    // set; on a standalone server the intent is written right after the source, without atomicity).
    // Requires use_background_sync; intents are applied by `php artisan mongo-sync:outbox`.
    'durable_sync' => env('MONGO_AUTO_SYNC_DURABLE_SYNC', false),
    'outbox' => [
        'collection' => env('MONGO_AUTO_SYNC_OUTBOX_COLLECTION', 'mongo_sync_outbox'),
        'max_attempts' => 5,
        // retry delay after the n-th failed attempt: min(backoff_seconds * 2^(n-1), max_backoff_seconds)
        'backoff_seconds' => 10,
        'max_backoff_seconds' => 3600,
        'lease_seconds' => 60,
        // applied intents are deleted by the worker this many days after they were applied (dead letters are kept)
        'retention_days' => 7,
    ],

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

    // mongo-sync:watch: sync the targets of writes made outside the package from a change stream
    // (docs/4.x/change-streams.md). Nothing runs unless the command is started.
    'change_streams' => [
        // the allowlist of source models whose collections are watched (or --model, repeatable)
        'models' => [],
        // resume token, lease and status of each stream (one document per --name)
        'state_collection' => 'mongo_sync_stream_state',
        // events whose sync still failed after event_attempts, when on_failure is 'dead_letter'
        'failed_collection' => 'mongo_sync_stream_failures',
        // 'stop': the stream stops at the event, without its checkpoint (exit 1; the supervisor retries it);
        // 'dead_letter': the event is stored in failed_collection and the stream goes on
        'on_failure' => 'stop',
        // attempts at the sync of one event before on_failure applies
        'event_attempts' => 3,
        // a process that stops renewing its lease for this long is replaced by one started with --wait
        'lease_seconds' => 30,
        // consecutive transient errors (network, failover) before the command exits 1; null = never
        'reconnect_attempts' => 10,
        // exponential backoff between attempts, in milliseconds
        'backoff_ms' => 500,
        'max_backoff_ms' => 30000,
        // how long the server holds an empty getMore of the stream
        'max_await_ms' => 1000,
        // fail at start when a watched source with relationships has no pre-images (changeStreamPreAndPostImages)
        'check_pre_images' => true,
        // log channel for warnings and errors (null: console output only); 'info' also logs every event
        'log_channel' => null,
        'log_level' => 'warning',
    ],

    // experimental: copies of a source declared inside the embedded documents of a target ('nestedTargets' of a
    // relationship, docs/4.x/nested-targets.md). max_depth = segments per path, max_targets = target documents one
    // write may reach (NestedTargetBudgetExceededException beyond it)
    'nested_targets' => [
        'enabled' => (bool) env('MONGO_AUTO_SYNC_NESTED_TARGETS', false),
        'max_depth' => 3,
        'max_targets' => 500,
    ],
];
