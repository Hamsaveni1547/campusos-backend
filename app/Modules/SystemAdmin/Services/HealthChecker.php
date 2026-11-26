<?php

namespace App\Modules\SystemAdmin\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks the services CampusOS depends on.
 */
class HealthChecker
{
    public const SCHEDULER_HEARTBEAT_KEY = 'system:scheduler:heartbeat';

    /**
     * @return array{status: string, checks: array<string, array{status: string, message: string|null, latency_ms: float|null}>}
     */
    public function run(): array
    {
        $checks = [
            'database' => $this->check(fn () => DB::select('select 1')),
            'cache' => $this->check(function (): void {
                $key = 'health:'.Str::random(8);
                Cache::put($key, 'ok', 10);
                if (Cache::pull($key) !== 'ok') {
                    throw new \RuntimeException('Cache read-back failed.');
                }
            }),
            'storage' => $this->check(function (): void {
                $disk = Storage::disk((string) config('campusos.files.disk'));
                $path = 'health/'.Str::random(8).'.txt';
                $disk->put($path, 'ok');
                $disk->delete($path);
            }),
            'queue' => $this->queueCheck(),
            'uploads' => $this->uploadCheck(),
            'scheduler' => $this->schedulerCheck(),
        ];

        $failed = collect($checks)->contains(fn (array $check): bool => $check['status'] === 'fail');
        $degraded = collect($checks)->contains(fn (array $check): bool => $check['status'] === 'warn');

        return ['status' => $failed ? 'fail' : ($degraded ? 'degraded' : 'ok'), 'checks' => $checks];
    }

    /**
     * @return array{status: string, message: string|null, latency_ms: float|null}
     */
    private function check(callable $probe): array
    {
        $start = microtime(true);

        try {
            $probe();

            return ['status' => 'ok', 'message' => null, 'latency_ms' => round((microtime(true) - $start) * 1000, 2)];
        } catch (Throwable $exception) {
            report($exception);

            return ['status' => 'fail', 'message' => class_basename($exception).': '.Str::limit($exception->getMessage(), 200), 'latency_ms' => null];
        }
    }

    /**
     * Jobs waiting with nothing working them (emails, import checks) are the usual silent failure in a demo.
     *
     * @return array{status: string, message: string|null, latency_ms: float|null}
     */
    private function queueCheck(): array
    {
        $result = $this->check(fn () => Queue::size());

        if ($result['status'] !== 'ok' || config('queue.default') !== 'database') {
            return $result;
        }

        $waiting = DB::table((string) config('queue.connections.database.table', 'jobs'))->count();
        $oldest = DB::table((string) config('queue.connections.database.table', 'jobs'))->min('available_at');
        $minutes = $oldest === null ? 0 : (int) floor((time() - (int) $oldest) / 60);

        return $waiting > 0 && $minutes >= 5
            ? ['status' => 'warn', 'message' => "{$waiting} job(s) waiting, the oldest for {$minutes} minutes. Is the queue worker running? Start the API with `composer run dev` (server, queue worker and scheduler together); emails, imports and AI reads wait for it.", 'latency_ms' => $result['latency_ms']]
            : [...$result, 'message' => "{$waiting} job(s) waiting."];
    }

    /**
     * The largest upload PHP accepts. Below 10 MB, documents and scanned certificates often fail.
     *
     * @return array{status: string, message: string|null, latency_ms: float|null}
     */
    private function uploadCheck(): array
    {
        $upload = (string) ini_get('upload_max_filesize');
        $post = (string) ini_get('post_max_size');
        $bytes = fn (string $v): int => (int) $v * match (strtolower(substr(trim($v), -1))) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1
        };
        $limit = min($bytes($upload), $bytes($post));

        return $limit < 10 * 1024 ** 2
            ? ['status' => 'warn', 'message' => "Uploads are limited to {$upload} (upload_max_filesize) / {$post} (post_max_size). Raise both to at least 20M in php.ini for the API and the web app.", 'latency_ms' => null]
            : ['status' => 'ok', 'message' => "Uploads up to {$upload}.", 'latency_ms' => null];
    }

    /**
     * @return array{status: string, message: string|null, latency_ms: float|null}
     */
    private function schedulerCheck(): array
    {
        $last = Cache::get(self::SCHEDULER_HEARTBEAT_KEY);

        if ($last === null) {
            return ['status' => 'warn', 'message' => 'The scheduler has not reported yet. Is `php artisan schedule:work` (or cron) running?', 'latency_ms' => null];
        }

        $age = now()->diffInMinutes(Carbon::parse($last), true);

        return $age > 5
            ? ['status' => 'warn', 'message' => "Last scheduler run was {$age} minutes ago.", 'latency_ms' => null]
            : ['status' => 'ok', 'message' => 'Last run '.Carbon::parse($last)->toIso8601String(), 'latency_ms' => null];
    }
}
