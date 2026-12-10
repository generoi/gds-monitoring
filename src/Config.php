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
            $raw = rtrim(sys_get_temp_dir(), '/')."/gds-monitoring-{$hash}.ndjson";
        }

        $path = apply_filters('gds/monitoring/buffer_file', $raw);

        return is_string($path) && trim($path) !== '' ? trim($path) : $raw;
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
}
