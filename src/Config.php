<?php

namespace GeneroWP\Monitoring;

/**
 * Push-transport configuration, read from constants or environment variables
 * (Bedrock `.env`) and filterable like gds-telemetry. When no endpoint and
 * token are set, the plugin stays error_log-only with zero extra overhead.
 */
final class Config
{
    public const VERSION = '1.9.0';

    public const SCHEMA_VERSION = 1;

    public static function endpoint(): string
    {
        $raw = self::setting('GDS_MONITORING_ENDPOINT');
        $endpoint = apply_filters('gds/monitoring/endpoint', $raw);

        return is_string($endpoint) ? trim($endpoint) : '';
    }

    public static function token(): string
    {
        $raw = self::setting('GDS_MONITORING_TOKEN');
        $token = apply_filters('gds/monitoring/token', $raw);

        return is_string($token) ? trim($token) : '';
    }

    /**
     * True when a valid HTTPS (or local dev) ingest endpoint and token are set.
     */
    public static function isConfigured(): bool
    {
        $endpoint = self::endpoint();
        $token = self::token();

        if ($endpoint === '' || $token === '') {
            return false;
        }

        if (preg_match('#^https://#i', $endpoint) === 1) {
            return true;
        }

        return preg_match('#^http://(?:localhost|127\.0\.0\.1)(?::\d+)?/#i', $endpoint) === 1;
    }

    /**
     * Whether Log::write() should still emit lines to PHP's error_log.
     * Defaults to true so existing log-based monitoring keeps working during
     * migration; set GDS_MONITORING_WRITE_LOG=false once push takes over.
     */
    public static function writeErrorLog(): bool
    {
        $raw = self::setting('GDS_MONITORING_WRITE_LOG');
        $default = $raw === '' ? true : ! in_array(strtolower($raw), ['0', 'false', 'off', 'no'], true);

        return (bool) apply_filters('gds/monitoring/write_error_log', $default);
    }

    /**
     * Path to the local crash-safe event buffer. Lives on local disk (not DB
     * or Redis) so fatals still buffer when MySQL or object cache is down.
     */
    public static function bufferFile(): string
    {
        $raw = self::setting('GDS_MONITORING_BUFFER_FILE');
        if ($raw === '') {
            $hash = substr(sha1(defined('ABSPATH') ? ABSPATH : __DIR__), 0, 12);
            $raw = self::bufferDir()."/gds-monitoring-{$hash}.ndjson";
        }

        $path = apply_filters('gds/monitoring/buffer_file', $raw);

        return is_string($path) && trim($path) !== '' ? trim($path) : $raw;
    }

    /**
     * Resolve a writable directory for the local event buffer that is permitted
     * by open_basedir, without emitting PHP warnings on restricted hosts where
     * sys_get_temp_dir() (e.g. /tmp) lies outside open_basedir.
     *
     * @param  list<string>|null  $candidates  Override candidate directories (for tests).
     * @param  string|null  $openBasedir  Override ini_get('open_basedir') (for tests).
     */
    public static function bufferDir(?array $candidates = null, ?string $openBasedir = null): string
    {
        if ($candidates === null) {
            $candidates = [sys_get_temp_dir()];
            if (defined('WP_TEMP_DIR') && is_string(WP_TEMP_DIR) && trim(WP_TEMP_DIR) !== '') {
                $candidates[] = WP_TEMP_DIR;
            }
            $uploadTmpDir = ini_get('upload_tmp_dir');
            if (is_string($uploadTmpDir) && trim($uploadTmpDir) !== '') {
                $candidates[] = $uploadTmpDir;
            }
            $candidates[] = '/var/tmp';
            if (defined('WP_CONTENT_DIR') && trim(WP_CONTENT_DIR) !== '') {
                $candidates[] = rtrim(WP_CONTENT_DIR, '/\\').'/cache';
            }
        }

        $seen = [];
        foreach ($candidates as $dir) {
            $dir = rtrim(trim($dir), '/\\');
            if ($dir === '' || isset($seen[$dir])) {
                continue;
            }
            $seen[$dir] = true;

            if (! self::isPathAllowed($dir, $openBasedir)) {
                continue;
            }
            if (is_dir($dir) && is_writable($dir)) {
                return $dir;
            }
        }

        return rtrim(sys_get_temp_dir(), '/\\');
    }

    /**
     * Check whether a filesystem path is within PHP's open_basedir restriction
     * without invoking any filesystem functions that would emit a PHP warning.
     */
    public static function isPathAllowed(string $path, ?string $openBasedir = null): bool
    {
        $restriction = $openBasedir ?? (string) ini_get('open_basedir');
        if ($restriction === '') {
            return true;
        }

        if ($path === '') {
            return false;
        }

        $normalizedPath = self::normalizePath($path);

        foreach (explode(PATH_SEPARATOR, $restriction) as $base) {
            $base = trim($base);
            if ($base === '') {
                continue;
            }

            $normalizedBase = self::normalizePath($base);
            if ($normalizedBase === '/') {
                return true;
            }

            if ($normalizedPath === $normalizedBase || str_starts_with($normalizedPath, $normalizedBase.'/')) {
                return true;
            }
        }

        return false;
    }

    public static function environment(): string
    {
        $env = self::setting('WP_ENV');
        if ($env === '' && function_exists('wp_get_environment_type')) {
            $env = wp_get_environment_type();
        }

        return $env !== '' ? $env : 'production';
    }

    /**
     * Fallback home URL from environment/config when the DB isn't reachable.
     */
    public static function fallbackHomeUrl(): string
    {
        return rtrim(self::setting('WP_HOME'), '/');
    }

    private static function setting(string $name): string
    {
        if (defined($name)) {
            $val = constant($name);
            if (is_bool($val)) {
                return $val ? 'true' : 'false';
            }

            return is_string($val) ? trim($val) : '';
        }

        $env = getenv($name);
        if (is_string($env) && $env !== '') {
            return trim($env);
        }

        if (isset($_ENV[$name]) && is_string($_ENV[$name]) && $_ENV[$name] !== '') {
            return trim($_ENV[$name]);
        }

        return '';
    }

    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (! str_starts_with($path, '/') && preg_match('/^[A-Za-z]:\//', $path) !== 1) {
            $cwd = getcwd();
            if (is_string($cwd)) {
                $path = str_replace('\\', '/', $cwd).'/'.$path;
            }
        }

        $prefix = '';
        if (preg_match('/^([A-Za-z]:)\//', $path, $matches) === 1) {
            $prefix = $matches[1].'/';
            $path = substr($path, 3);
        } elseif (str_starts_with($path, '/')) {
            $prefix = '/';
            $path = substr($path, 1);
        }

        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts !== [] && end($parts) !== '..') {
                    array_pop($parts);
                } elseif ($prefix === '') {
                    $parts[] = '..';
                }

                continue;
            }
            $parts[] = $segment;
        }

        return $prefix.implode('/', $parts);
    }
}
