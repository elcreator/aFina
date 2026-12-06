<?php

use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Webhooks\QueuedWebhookHandoff;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookJobHandler;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;

beforeEach(function () {
    $this->app = afinaBoot();
});

it('binds the fallback task queue, its worker and the webhook job type', function () {
    $this->app['config']->set('cms.settings.aFina.jobs', ['lease_seconds' => 90]);
    (new aFinaServiceProvider($this->app))->register();

    $worker = $this->app->make(JobWorker::class);

    expect($this->app->make(TaskQueue::class))->toBeInstanceOf(DatabaseTaskQueue::class)
        ->and($this->app->make(JobHandlerRegistry::class)->types())->toBe([WebhookJobHandler::TYPE])
        ->and((new ReflectionProperty(JobWorker::class, 'leaseSeconds'))->getValue($worker))->toBe(90)
        ->and((new ReflectionProperty(JobWorker::class, 'batchSize'))->getValue($worker))->toBe(50);
});

it('resolves the registered webhook job handler from the container', function () {
    (new aFinaServiceProvider($this->app))->register();
    $this->app->instance(Crypt::class, new Crypt(Crypt::generateKey()));

    expect($this->app->make(JobHandlerRegistry::class)->handler(WebhookJobHandler::TYPE))->toBeInstanceOf(WebhookJobHandler::class);
});

it('keeps the synchronous webhook handoff by default', function () {
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app->make(WebhookHandoff::class))->toBeInstanceOf(SynchronousWebhookHandoff::class);
});

it('switches to the queued handoff only together with store_body', function () {
    $this->app['config']->set('cms.settings.aFina.webhooks', ['handoff' => 'queued', 'store_body' => true]);
    (new aFinaServiceProvider($this->app))->register();

    expect($this->app->make(WebhookHandoff::class))->toBeInstanceOf(QueuedWebhookHandoff::class);
});

it('fails closed when the queued handoff is configured without store_body', function () {
    $this->app['config']->set('cms.settings.aFina.webhooks', ['handoff' => 'queued']);
    (new aFinaServiceProvider($this->app))->register();

    expect(fn () => $this->app->make(WebhookHandoff::class))->toThrow(LogicException::class, 'store_body');
});

it('schedules afina:jobs:drain every minute, once', function () {
    // The Schedule builds its mutexes from the global container.
    $this->app->instance(EventMutex::class, new class implements EventMutex {
        public function create(Event $event): bool
        {
            return true;
        }

        public function exists(Event $event): bool
        {
            return false;
        }

        public function forget(Event $event): void
        {
        }
    });
    $this->app->instance(SchedulingMutex::class, new class implements SchedulingMutex {
        public function create(Event $event, DateTimeInterface $time): bool
        {
            return true;
        }

        public function exists(Event $event, DateTimeInterface $time): bool
        {
            return false;
        }
    });
    $this->app->singleton(Schedule::class, fn () => new Schedule('UTC'));
    $this->app->make(Schedule::class);

    $provider = new aFinaServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    // A second boot (or a re-resolution) must not add a second entry.
    $provider->boot();
    Artisan::forgetBootstrappers();

    $events = array_values(array_filter(
        $this->app->make(Schedule::class)->events(),
        fn ($event) => str_contains((string) $event->command, 'afina:jobs:drain'),
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('* * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
