<?php

namespace App\Domain\Lms\Connectors\Support;

use App\Models\Lms\LmsPlatform;
use Illuminate\Support\Arr;

/**
 * Reads the platform's credentials and options for a connector. Required values fail with
 * a configuration error that names the key (docs/lms-integration-guide.md lists them).
 */
final class PlatformOptions
{
    public static function credential(LmsPlatform $platform, string $key): string
    {
        $value = $platform->credentials[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw LmsConnectorException::configuration($platform->driver->value, "Credential [{$key}] is missing.");
        }

        return trim($value);
    }

    /**
     * An option by key (a flat key, or a dotted path into nested arrays). Empty values give the default.
     */
    public static function option(LmsPlatform $platform, string $key, mixed $default = null): mixed
    {
        $options = $platform->options ?? [];
        $value = array_key_exists($key, $options) ? $options[$key] : Arr::get($options, $key);

        return $value === null || $value === '' ? $default : $value;
    }

    /**
     * A yes/no option: the admin form stores text, so `false`, `0`, `no` and `off` are false.
     * A missing or blank value gives the default.
     */
    public static function flag(LmsPlatform $platform, string $key, bool $default): bool
    {
        $value = self::option($platform, $key, $default);

        if (is_bool($value)) {
            return $value;
        }

        $text = mb_strtolower(trim((string) $value));

        return $text === '' ? $default : ! in_array($text, ['false', '0', 'no', 'off'], true);
    }

    public static function requiredOption(LmsPlatform $platform, string $key): string
    {
        $value = self::option($platform, $key);

        if (! is_scalar($value) || (string) $value === '') {
            throw LmsConnectorException::configuration($platform->driver->value, "Option [{$key}] is missing.");
        }

        return (string) $value;
    }

    public static function baseUrl(LmsPlatform $platform): string
    {
        $base = rtrim(trim((string) $platform->base_url), '/');

        if ($base === '') {
            throw LmsConnectorException::configuration($platform->driver->value, 'Base URL is missing.');
        }

        return $base;
    }

    /**
     * Platform role for a contract role (`instructor`, `student`): `options.role_{role}` (the
     * admin form's flat key), `options.roles.{role}` (nested JSON), else the driver default.
     *
     * @param  array<string, int|string>  $defaults
     */
    public static function role(LmsPlatform $platform, string $role, array $defaults): string
    {
        $value = self::option($platform, "role_{$role}", self::option($platform, "roles.{$role}", $defaults[$role] ?? null));

        if ($value === null) {
            throw LmsConnectorException::configuration($platform->driver->value, "Option [role_{$role}] is missing.");
        }

        return (string) $value;
    }

    /**
     * Contract role for a platform role: the reverse of {@see role()}; anything else is reported as is.
     *
     * @param  array<string, int|string>  $defaults
     */
    public static function contractRole(LmsPlatform $platform, string $platformRole, array $defaults): string
    {
        foreach (['instructor', 'student'] as $role) {
            $configured = self::option($platform, "role_{$role}", self::option($platform, "roles.{$role}", $defaults[$role] ?? ''));

            if ((string) $configured === $platformRole) {
                return $role;
            }
        }

        return $platformRole;
    }

    public static function idPrefix(LmsPlatform $platform): string
    {
        return (string) self::option($platform, 'id_prefix', 'NF-');
    }

    public static function locale(LmsPlatform $platform): string
    {
        return (string) self::option($platform, 'locale', config('app.locale'));
    }

    public static function timeout(LmsPlatform $platform): int
    {
        return (int) self::option($platform, 'timeout', 30);
    }
}
