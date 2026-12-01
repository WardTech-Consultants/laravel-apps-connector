<?php

namespace Wardtech\Connector\Mail;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;
use Wardtech\Connector\WardtechClient;

/**
 * Mail health and the outbox of failures waiting to reach the dashboard, kept in
 * the application cache.
 *
 * Laravel keeps no log of sent mail, so the counts in the summary come from
 * hourly buckets kept here. They are best-effort: a cache:clear resets them.
 *
 * Failures are queued before they are posted and only removed once the server
 * has accepted them, so a dashboard outage delays a report rather than losing
 * it. The server de-duplicates replays, so posting the same failure twice is
 * harmless.
 */
class MailReporter
{
    public const STATS_KEY = 'wardtech:mail:stats';

    public const PENDING_KEY = 'wardtech:mail:pending';

    public const DROPPED_KEY = 'wardtech:mail:dropped';

    public const BACKOFF_KEY = 'wardtech:mail:backoff_until';

    // Matches the server's `events` max:100; a larger batch would be refused whole.
    public const QUEUE_LIMIT = 100;

    public const BACKOFF_SECONDS = 300;

    protected const LOCK_KEY = 'wardtech:mail:lock';

    // UTC hour keys ("YmdH"), kept for seven days for failed_7d.
    protected const BUCKET_HOURS = 168;

    protected WardtechClient $client;

    public function __construct(WardtechClient $client)
    {
        $this->client = $client;
    }

    public function recordSent(): void
    {
        $this->locked(function (Repository $cache) {
            $stats = $this->stats($cache);
            $hour = $this->hourKey(now());
            $stats['sent'][$hour] = ($stats['sent'][$hour] ?? 0) + 1;
            $cache->forever(self::STATS_KEY, $stats);
        });
    }

    /** @param  array<int, array<string, mixed>>  $failures */
    public function recordFailures(array $failures): void
    {
        if ($failures === []) {
            return;
        }

        $this->locked(function (Repository $cache) use ($failures) {
            $stats = $this->stats($cache);

            foreach ($failures as $failure) {
                $at = Carbon::parse($failure['occurred_at']);
                $hour = $this->hourKey($at);
                $stats['failed'][$hour] = ($stats['failed'][$hour] ?? 0) + 1;
                $stats['failed_total']++;

                if ($stats['last_failure_at'] === null || $at->gt(Carbon::parse($stats['last_failure_at']))) {
                    $stats['last_failure_at'] = $at->toIso8601String();
                }
            }

            $cache->forever(self::STATS_KEY, $stats);

            // Keep the newest: the oldest are the most likely to be stale already.
            $pending = array_merge($cache->get(self::PENDING_KEY, []), $failures);
            $overflow = max(0, count($pending) - self::QUEUE_LIMIT);

            if ($overflow > 0) {
                $pending = array_slice($pending, $overflow);
                $cache->forever(self::DROPPED_KEY, (int) $cache->get(self::DROPPED_KEY, 0) + $overflow);
            }

            $cache->forever(self::PENDING_KEY, $pending);
        });
    }

    /**
     * Post queued failures, or the heartbeat when there are none.
     *
     * @return array{event: string, sent: int} What was posted.
     *
     * @throws Throwable When the dashboard could not be reached or refused it.
     */
    public function deliver(): array
    {
        $cache = Cache::store();
        $batch = array_values($cache->get(self::PENDING_KEY, []));
        $dropped = (int) $cache->get(self::DROPPED_KEY, 0);
        $event = $batch === [] ? 'mail_summary' : 'mail_failure';

        try {
            $this->client->mailFailure(
                $this->payload($event, $batch, $dropped, 0),
                (int) config('wardtech.mail.timeout', 5)
            );
        } catch (RequestException $e) {
            // 422 means this batch can never be accepted; keeping it would block
            // every later failure behind it.
            if ($e->response->status() === 422) {
                $this->forget(count($batch), $dropped);
                Log::warning('Wardtech refused a mail failure report as invalid; discarding it.', [
                    'errors' => $e->response->json('errors'),
                ]);
            } else {
                $this->backOff();
            }

            throw $e;
        } catch (Throwable $e) {
            $this->backOff();

            throw $e;
        }

        $this->forget(count($batch), $dropped);
        $cache->forget(self::BACKOFF_KEY);

        return ['event' => $event, 'sent' => count($batch)];
    }

    /** deliver() for the background path: honours the back-off, never throws. */
    public function deliverQuietly(): void
    {
        if (! $this->canSend()) {
            return;
        }

        $until = Cache::get(self::BACKOFF_KEY);

        if ($until !== null && now()->lt(Carbon::parse($until))) {
            return;
        }

        try {
            $this->deliver();
        } catch (Throwable $e) {
            // The hourly wardtech:mail-report retries; the app must never see this.
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public function payload(string $event, array $events, int $dropped, ?int $pending = null): array
    {
        $stats = $this->stats(Cache::store());
        $now = now();
        $lastFailure = $stats['last_failure_at'] !== null ? Carbon::parse($stats['last_failure_at']) : null;

        return [
            'type' => 'laravel',
            'event' => $event,
            'site' => [
                'url' => config('app.url'),
                'name' => config('app.name'),
                'core_version' => app()->version(),
                'plugin_version' => $this->packageVersion(),
            ],
            'summary' => [
                'status' => $lastFailure !== null && $lastFailure->gt($now->copy()->subDay()) ? 'failing' : 'healthy',
                'logging_enabled' => true,
                'failed_24h' => $this->sumSince($stats['failed'], $now->copy()->subHours(23)),
                'failed_7d' => $this->sumSince($stats['failed'], $now->copy()->subHours(self::BUCKET_HOURS - 1)),
                'sent_24h' => $this->sumSince($stats['sent'], $now->copy()->subHours(23)),
                'failed_total' => $stats['failed_total'],
                'last_failure_at' => $stats['last_failure_at'],
                'pending' => $pending ?? count(Cache::get(self::PENDING_KEY, [])),
            ],
            'dropped' => $dropped,
            'events' => array_values($events),
        ];
    }

    public function canSend(): bool
    {
        return config('wardtech.enabled', true)
            && config('wardtech.mail.enabled', true)
            && filled(config('wardtech.token'));
    }

    /** Remove the first $count queued failures (others may have queued meanwhile). */
    protected function forget(int $count, int $dropped): void
    {
        $this->locked(function (Repository $cache) use ($count, $dropped) {
            $cache->forever(self::PENDING_KEY, array_slice($cache->get(self::PENDING_KEY, []), $count));
            $cache->forever(self::DROPPED_KEY, max(0, (int) $cache->get(self::DROPPED_KEY, 0) - $dropped));
        });
    }

    protected function backOff(): void
    {
        Cache::forever(self::BACKOFF_KEY, now()->addSeconds(self::BACKOFF_SECONDS)->toIso8601String());
    }

    /** @return array{sent: array<string, int>, failed: array<string, int>, failed_total: int, last_failure_at: ?string} */
    protected function stats(Repository $cache): array
    {
        $stats = array_merge(
            ['sent' => [], 'failed' => [], 'failed_total' => 0, 'last_failure_at' => null],
            (array) $cache->get(self::STATS_KEY, [])
        );

        $oldest = $this->hourKey(now()->subHours(self::BUCKET_HOURS - 1));

        foreach (['sent', 'failed'] as $series) {
            $stats[$series] = array_filter(
                (array) $stats[$series],
                function ($hour) use ($oldest) {
                    return (string) $hour >= $oldest;
                },
                ARRAY_FILTER_USE_KEY
            );
        }

        return $stats;
    }

    /** @param  array<string, int>  $buckets */
    protected function sumSince(array $buckets, Carbon $from): int
    {
        $from = $this->hourKey($from);
        $total = 0;

        foreach ($buckets as $hour => $count) {
            if ((string) $hour >= $from) {
                $total += (int) $count;
            }
        }

        return $total;
    }

    protected function hourKey(Carbon $at): string
    {
        return $at->copy()->utc()->format('YmdH');
    }

    /**
     * Read-modify-write under a cache lock where the store supports one. Without
     * a lock, concurrent requests can lose an increment; that is acceptable for
     * counts that are best-effort anyway.
     */
    protected function locked(callable $callback): void
    {
        $cache = Cache::store();
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            $callback($cache);

            return;
        }

        try {
            $store->lock(self::LOCK_KEY, 5)->block(3, function () use ($callback, $cache) {
                $callback($cache);
            });
        } catch (LockTimeoutException $e) {
            $callback($cache);
        }
    }

    protected function packageVersion(): ?string
    {
        if (! class_exists(\Composer\InstalledVersions::class)) {
            return null;
        }

        try {
            return \Composer\InstalledVersions::getPrettyVersion('wardtech/laravel-connector');
        } catch (Throwable $e) {
            return null;
        }
    }
}
