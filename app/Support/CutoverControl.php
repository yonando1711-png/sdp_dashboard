<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CutoverControl
{
    public const KEY_MAINTENANCE_MODE = 'cutover_maintenance_mode';
    public const KEY_MAINTENANCE_MESSAGE = 'cutover_maintenance_message';
    public const KEY_SYNC_FROZEN = 'cutover_sync_frozen';
    public const KEY_REDIRECT_ENABLED = 'cutover_redirect_enabled';
    public const KEY_REDIRECT_URL = 'cutover_redirect_url';
    public const KEY_SYNC_RUNNING_OWNER = 'cutover_sync_running_owner';
    public const KEY_SYNC_RUNNING_UNTIL = 'cutover_sync_running_until';

    public const DEFAULT_MAINTENANCE_MESSAGE = 'Aplikasi sedang dalam tahap maintenance / migrasi ke HARENT Portal. Hanya IT Administrator yang dapat login saat ini.';

    private static ?array $cache = null;

    public static function clearCache(): void
    {
        self::$cache = null;
    }

    /**
     * @return array<string, string>
     */
    private static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        try {
            $rows = DB::table('settings')
                ->whereIn('key', [
                    self::KEY_MAINTENANCE_MODE,
                    self::KEY_MAINTENANCE_MESSAGE,
                    self::KEY_SYNC_FROZEN,
                    self::KEY_REDIRECT_ENABLED,
                    self::KEY_REDIRECT_URL,
                    self::KEY_SYNC_RUNNING_OWNER,
                    self::KEY_SYNC_RUNNING_UNTIL,
                ])
                ->pluck('value', 'key')
                ->all();

            self::$cache = array_map(fn ($v) => (string) ($v ?? ''), $rows);
        } catch (\Throwable $e) {
            self::$cache = [];
        }

        return self::$cache;
    }

    public static function isMaintenanceMode(): bool
    {
        return (self::all()[self::KEY_MAINTENANCE_MODE] ?? '0') === '1';
    }

    public static function maintenanceMessage(): string
    {
        $msg = trim((string) (self::all()[self::KEY_MAINTENANCE_MESSAGE] ?? ''));
        return $msg !== '' ? $msg : self::DEFAULT_MAINTENANCE_MESSAGE;
    }

    public static function isSyncFrozen(): bool
    {
        return (self::all()[self::KEY_SYNC_FROZEN] ?? '0') === '1';
    }

    public static function isRedirectEnabled(): bool
    {
        return (self::all()[self::KEY_REDIRECT_ENABLED] ?? '0') === '1'
            && self::isValidRedirectUrl(self::redirectUrl());
    }

    public static function isRedirectToggleRawOn(): bool
    {
        return (self::all()[self::KEY_REDIRECT_ENABLED] ?? '0') === '1';
    }

    public static function redirectUrl(): string
    {
        return trim((string) (self::all()[self::KEY_REDIRECT_URL] ?? ''));
    }

    public static function isValidRedirectUrl(?string $url): bool
    {
        $url = trim((string) $url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true);
    }

    public static function hasAnyActive(): bool
    {
        return self::isMaintenanceMode() || self::isSyncFrozen() || self::isRedirectEnabled();
    }

    public static function markSyncRunning(string $owner, int $ttlMinutes = 15): void
    {
        try {
            self::set(self::KEY_SYNC_RUNNING_OWNER, $owner);
            self::set(self::KEY_SYNC_RUNNING_UNTIL, now()->addMinutes($ttlMinutes)->toDateTimeString());
        } catch (\Throwable $e) {
            // Best effort
        }
    }

    public static function clearSyncRunning(): void
    {
        try {
            self::set(self::KEY_SYNC_RUNNING_OWNER, '');
            self::set(self::KEY_SYNC_RUNNING_UNTIL, '');
        } catch (\Throwable $e) {
            // Best effort
        }
    }

    /**
     * Check both scheduled sync markers (odoo:sync / sk:auto-generate) AND active uc_sync_runs.
     *
     * @return array{running: bool, owner: ?string, until: ?string, remaining_seconds: int, safe_to_backup: bool}
     */
    public static function syncLockInfo(): array
    {
        self::clearCache();
        $all = self::all();
        $running = false;
        $owner = null;
        $until = null;
        $remaining = 0;

        $untilRaw = trim((string) ($all[self::KEY_SYNC_RUNNING_UNTIL] ?? ''));
        if ($untilRaw !== '') {
            try {
                $untilDt = Carbon::parse($untilRaw);
                if ($untilDt->isFuture()) {
                    $running = true;
                    $owner = trim((string) ($all[self::KEY_SYNC_RUNNING_OWNER] ?? 'sync')) ?: 'sync';
                    $until = $untilDt->format('H:i:s');
                    $remaining = max(0, (int) now()->diffInSeconds($untilDt, false));
                }
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        if (!$running) {
            try {
                if (Schema::hasTable('uc_sync_runs')) {
                    $activeUc = DB::table('uc_sync_runs')
                        ->where('status', 'running')
                        ->where('started_at', '>', now()->subMinutes(15))
                        ->orderByDesc('id')
                        ->first(['id', 'sync_type', 'started_at']);

                    if ($activeUc) {
                        $running = true;
                        $owner = 'uc:sync #' . $activeUc->id . ' (' . ($activeUc->sync_type ?? 'full') . ')';
                        $until = Carbon::parse($activeUc->started_at)->addMinutes(15)->format('H:i:s');
                        $remaining = max(0, (int) now()->diffInSeconds(Carbon::parse($activeUc->started_at)->addMinutes(15), false));
                    }
                }
            } catch (\Throwable $e) {
                // Best effort
            }
        }

        return [
            'running' => $running,
            'owner' => $owner,
            'until' => $until,
            'remaining_seconds' => $remaining,
            'safe_to_backup' => !$running && self::isSyncFrozen(),
        ];
    }

    public static function set(string $key, string $value): void
    {
        Setting::set($key, $value);
        self::clearCache();
    }
}
