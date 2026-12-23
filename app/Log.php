<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Journal technique minimal (var/logs/app.log). Sert au diagnostic :
 * erreurs fournisseur, imports interrompus, sauvegardes restaurées.
 */
final class Log
{
    private static ?string $file = null;

    public static function init(string $file): void
    {
        self::$file = $file;
    }

    /** @param array<string, mixed> $context */
    public static function write(string $level, string $message, array $context = []): void
    {
        if (self::$file === null) {
            return;
        }
        $line = sprintf(
            '[%s] %s %s%s%s',
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $message,
            $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            PHP_EOL,
        );
        @file_put_contents(self::$file, $line, FILE_APPEND | LOCK_EX);
    }

    /** @param array<string, mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function warn(string $message, array $context = []): void
    {
        self::write('warn', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }
}
