<?php

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * queue:work on the mongodb connection until the queue is empty. The worker stops after a job once the process uses
 * --memory MB (default 128): late in a full run the test process is past that, so the limit is raised, or the
 * worker would leave the remaining jobs unprocessed depending on the order the tests run in.
 *
 * @param  array<string, mixed>  $options
 */
function runQueueWorker(array $options = []): int
{
    return Artisan::call('queue:work', $options + ['connection' => 'mongodb', '--stop-when-empty' => true, '--memory' => 4096]);
}
