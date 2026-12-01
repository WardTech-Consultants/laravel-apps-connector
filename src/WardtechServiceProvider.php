<?php

namespace Wardtech\Connector;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\ServiceProvider;
use Throwable;
use Wardtech\Connector\Commands\MailReportCommand;
use Wardtech\Connector\Commands\PingCommand;
use Wardtech\Connector\Commands\ReportCommand;
use Wardtech\Connector\Mail\MailMonitor;
use Wardtech\Connector\Mail\MailReporter;

class WardtechServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/wardtech.php', 'wardtech');

        $this->app->singleton(WardtechClient::class);
        $this->app->singleton(StatusReport::class);
        $this->app->singleton(MailReporter::class);
        $this->app->singleton(MailMonitor::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/wardtech.php' => config_path('wardtech.php'),
            ], 'wardtech-config');

            $this->commands([
                ReportCommand::class,
                PingCommand::class,
                MailReportCommand::class,
            ]);
        }

        if (config('wardtech.schedule.enabled', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('wardtech:report')
                    ->dailyAt((string) config('wardtech.schedule.time', '03:00'))
                    ->withoutOverlapping();

                if (config('wardtech.mail.enabled', true)) {
                    $schedule->command('wardtech:mail-report')
                        ->cron((string) config('wardtech.mail.schedule', '0 * * * *'))
                        ->withoutOverlapping();
                }
            });
        }

        if (config('wardtech.mail.enabled', true)) {
            $this->watchMail();
        }
    }

    protected function watchMail(): void
    {
        $events = $this->app->make(Dispatcher::class);

        $events->listen(MessageSending::class, function (MessageSending $event) {
            $this->safely(function (MailMonitor $monitor) use ($event) {
                $monitor->sending($event->message, (array) $event->data);
            });
        });

        $events->listen(MessageSent::class, function () {
            $this->safely(function (MailMonitor $monitor) {
                $monitor->sent();
            });
        });

        $events->listen(MessageLogged::class, function (MessageLogged $event) {
            $exception = $event->context['exception'] ?? null;

            if ($exception instanceof Throwable) {
                $this->safely(function (MailMonitor $monitor) use ($exception) {
                    $monitor->failed($exception, true);
                });
            }
        });

        // The last attempt fires JobFailed instead of JobExceptionOccurred.
        $events->listen([JobExceptionOccurred::class, JobFailed::class], function ($event) {
            $this->safely(function (MailMonitor $monitor) use ($event) {
                $monitor->failed($event->exception);
                $monitor->checkpoint();
            });
        });

        $events->listen(JobProcessed::class, function () {
            $this->safely(function (MailMonitor $monitor) {
                $monitor->checkpoint();
            });
        });

        $this->app->terminating(function () {
            $this->safely(function (MailMonitor $monitor) {
                $monitor->checkpoint();
            });
        });
    }

    /**
     * Monitoring must never break the host app's mail, jobs or requests.
     */
    protected function safely(callable $callback): void
    {
        try {
            $callback($this->app->make(MailMonitor::class));
        } catch (Throwable $e) {
        }
    }
}
