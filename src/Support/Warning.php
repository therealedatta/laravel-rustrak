<?php

namespace TheRealEdatta\Rustrak\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

enum Warning: string
{
    case InvalidDsn = 'Rustrak cannot forward browser reports. Check SENTRY_BROWSER_DSN and, if sharing a project, SENTRY_LARAVEL_DSN or SENTRY_DSN.';
    case InvalidPrivacy = 'Invalid RUSTRAK_PRIVACY. Filtering remains enabled. Use true or false.';
    case FilterFailed = 'Rustrak could not filter an envelope. The original was discarded.';
    case DeliveryFailed = 'An error report could not be delivered. Check the Rustrak receiver and project DSN.';

    public static function checkDelivery(int $status): void
    {
        // The PHP SDK returns 0 for connection failures. Rate limits are handled by the SDKs.
        if (in_array($status, [0, 401, 403, 404], true) || in_array(intdiv($status, 100), [3, 5], true)) {
            self::DeliveryFailed->log();
        }
    }

    public function log(): void
    {
        try {
            // Reserve the slot before logging, even when the log channel reports to Sentry.
            $cache = Cache::store(config('cache.limiter'));
            if ($cache->add('rustrak:warning:'.$this->name.':'.config('app.url'), true, 3600)) {
                $this === self::DeliveryFailed ? Log::error($this->value) : Log::warning($this->value);
            }
        } catch (Throwable) {
            // Reporting a failure must never break the application.
        }
    }
}
