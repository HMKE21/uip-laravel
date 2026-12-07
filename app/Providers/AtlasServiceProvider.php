<?php

namespace App\Providers;

use App\Services\Atlas\AtlasTracer;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

/** Atlas Collector hooks (step 6): queries, events, jobs. Registers nothing when ATLAS_COLLECTOR_ENABLED is off. */
class AtlasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AtlasTracer::class);
    }

    public function boot(): void
    {
        if (!config('atlas.enabled')) {
            return;
        }
        $t = $this->app->make(AtlasTracer::class);

        // Tables and operations only (the SQL text and bindings never leave this callback).
        DB::listen(function (QueryExecuted $q) use ($t) {
            $t->db((string) $q->sql, (float) $q->time);
        });

        // Application events and anything that is broadcast.
        Event::listen('*', function (string $event, array $payload) use ($t) {
            if (!$t->active()) {
                return;
            }
            $obj = $payload[0] ?? null;
            $broadcast = $obj instanceof ShouldBroadcast || $obj instanceof ShouldBroadcastNow;
            if ($broadcast || str_starts_with($event, 'App\\Events\\')) {
                $t->add('event', ['event' => class_basename($event), 'broadcast' => $broadcast]);
            }
        });

        // Jobs: the dispatching request puts its trace id into the job payload; the worker continues the same trace.
        Queue::createPayloadUsing(function ($connection, $queue, $payload) use ($t) {
            return $t->active() ? ['atlas' => ['t' => $t->traceId(), 's' => $t->currentSpanId()]] : [];
        });
        Event::listen(JobQueued::class, function (JobQueued $e) use ($t) {
            if (!$t->active()) {
                return;
            }
            $name = is_object($e->job) || is_string($e->job) ? class_basename(is_object($e->job) ? get_class($e->job) : $e->job) : 'closure';
            $attrs = ['job' => $name, 'outcome' => 'queued'];
            $queue = property_exists($e, 'queue') ? $e->queue : null;
            if (is_string($queue) && $queue !== '') {
                $attrs['queue'] = $queue;
            }
            $t->add('job', $attrs);
        });
        if ($this->app->runningInConsole()) {
            Event::listen(JobProcessing::class, function (JobProcessing $e) use ($t) {
                if ($e->connectionName === 'sync' || stripos($e->job->resolveName(), 'Deen') !== false) {
                    return;   // inline jobs belong to the request that runs them; Deen (F6) is never recorded
                }
                $a = $e->job->payload()['atlas'] ?? null;
                $t->beginJob(is_array($a) ? ($a['t'] ?? null) : null, is_array($a) ? ($a['s'] ?? null) : null);
            });
            Event::listen(JobProcessed::class, function (JobProcessed $e) use ($t) {
                $t->finishJob(class_basename($e->job->resolveName()), $e->job->getQueue(), $e->job->attempts(), 'ok');
            });
            Event::listen(JobFailed::class, function (JobFailed $e) use ($t) {
                $t->finishJob(class_basename($e->job->resolveName()), $e->job->getQueue(), $e->job->attempts(), 'failed', $e->exception);
            });
        }
    }
}
