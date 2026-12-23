<?php

declare(strict_types=1);

namespace App\Config;

use RuntimeException;

final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    private static bool $loaded = false;

    public static function load(?string $envPath = null, bool $overwrite = false): void
    {
        if (self::$loaded && !$overwrite && $envPath === null) {
            return;
        }

        $path = $envPath ?? dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($path)) {
            self::$loaded = true;
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            self::$loaded = true;
            return;
        }

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $eqPos));
            if ($key === '') {
                continue;
            }

            $rawValue = trim(substr($line, $eqPos + 1));
            $value = self::parseValue($rawValue);

            if (!$overwrite && self::hasExistingEnv($key)) {
                continue;
            }

            self::$values[$key] = $value;
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        self::$loaded = true;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }

        if (isset($_ENV[$key]) && is_string($_ENV[$key])) {
            return $_ENV[$key];
        }

        if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
            return $_SERVER[$key];
        }

        $env = getenv($key);
        if ($env !== false) {
            return $env;
        }

        return $default;
    }

    public static function getString(string $key, string $default = ''): string
    {
        $val = self::get($key);
        return ($val === null || $val === '') ? $default : $val;
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $val = self::get($key);
        if ($val === null || $val === '' || !is_numeric($val)) {
            return $default;
        }

        return (int) $val;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $val = self::get($key);
        if ($val === null || $val === '') {
            return $default;
        }

        $normalized = strtolower(trim($val));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return $default;
    }

    public static function require(string $key): string
    {
        $val = self::get($key);
        if ($val === null || trim($val) === '') {
            throw new RuntimeException(sprintf('Required environment variable "%s" is not set.', $key));
        }

        return $val;
    }

    public static function set(string $key, string $value): void
    {
        self::$values[$key] = $value;
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    public static function reset(): void
    {
        self::$values = [];
        self::$loaded = false;
    }

    private static function hasExistingEnv(string $key): bool
    {
        return array_key_exists($key, self::$values)
            || array_key_exists($key, $_ENV)
            || getenv($key) !== false;
    }

    private static function parseValue(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $first = $raw[0];
        if ($first === '"' || $first === "'") {
            $endPos = strrpos($raw, $first);
            if ($endPos !== false && $endPos > 0) {
                $inner = substr($raw, 1, $endPos - 1);
                if ($first === '"') {
                    return stripcslashes($inner);
                }
                return $inner;
            }
        }

        // Strip inline comments for unquoted values (e.g. FOO=bar # comment)
        $commentPos = strpos($raw, ' #');
        if ($commentPos !== false) {
            return trim(substr($raw, 0, $commentPos));
        }

        return $raw;
    }
}
