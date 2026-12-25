<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Écriture ZIP minimale sans dépendance à l'extension ZipArchive.
 *
 * Utilisée uniquement en repli lorsque ZipArchive n'est pas disponible sur
 * l'hébergement. Compression Deflate si zlib est présent, sinon stockage brut.
 */
final class Zip
{
    /**
     * @param array<string, array{path?: string, data?: string}> $files nom => contenu
     */
    public static function write(string $target, array $files): void
    {
        $handle = fopen($target, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Création de l\'archive impossible.');
        }

        $central = '';
        $offset = 0;
        $deflate = function_exists('gzdeflate');
        $count = 0;

        try {
            foreach ($files as $name => $file) {
                $data = isset($file['path']) ? @file_get_contents($file['path']) : ($file['data'] ?? '');
                if ($data === false) {
                    throw new RuntimeException('Lecture impossible : ' . $name);
                }
                $crc = (int) crc32($data);
                $size = strlen($data);
                $method = 0;
                $payload = $data;
                if ($deflate && $size > 256) {
                    $compressed = gzdeflate($data, 6);
                    if (is_string($compressed) && strlen($compressed) < $size) {
                        $method = 8;
                        $payload = $compressed;
                    }
                }
                [$time, $date] = self::dos();
                $header = pack(
                    'VvvvvvvVVVvvvvvVV',
                    0x02014b50,
                    20,
                    20,
                    0,
                    $method,
                    $time,
                    $date,
                    $crc,
                    strlen($payload),
                    $size,
                    strlen($name),
                    0,
                    0,
                    0,
                    0,
                    0,
                    $offset,
                );
                $central .= $header . $name;

                $local = pack(
                    'VvvvvvVVVvv',
                    0x04034b50,
                    20,
                    0,
                    $method,
                    $time,
                    $date,
                    $crc,
                    strlen($payload),
                    $size,
                    strlen($name),
                    0,
                );
                if (fwrite($handle, $local . $name . $payload) === false) {
                    throw new RuntimeException('Écriture de l\'archive impossible.');
                }
                $offset += strlen($local) + strlen($name) + strlen($payload);
                $count++;
            }

            if ($central !== '') {
                if (fwrite($handle, $central) === false) {
                    throw new RuntimeException('Écriture de l\'archive impossible.');
                }
            }
            [$time, $date] = self::dos();
            $end = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), $offset, 0);
            fwrite($handle, $end);
        } finally {
            fclose($handle);
        }
    }

    /** @return array{0: int, 1: int} */
    private static function dos(): array
    {
        $now = getdate();
        $time = (($now['hours'] & 0x1F) << 11) | (($now['minutes'] & 0x3F) << 5) | ((int) ($now['seconds'] / 2) & 0x1F);
        $year = max(1980, (int) $now['year']) - 1980;
        $date = ($year << 9) | (($now['mon'] & 0x0F) << 5) | ($now['mday'] & 0x1F);

        return [$time, $date];
    }
}
