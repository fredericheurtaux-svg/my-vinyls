<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/** Client HTTP minimal (cURL) pour les API externes. */
final class Http
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public static function postJson(string $url, array $headers, string $body, int $timeoutMs): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('cURL indisponible.');
        }

        $lines = ['Content-Type: application/json'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(10_000, $timeoutMs),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        return self::collect($handle, $timeoutMs);
    }

    /**
     * Requête GET (lecture d'API publique, ex. MusicBrainz).
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public static function get(string $url, array $headers, int $timeoutMs): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('cURL indisponible.');
        }

        $lines = ['Accept: application/json'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        curl_setopt_array($handle, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(10_000, $timeoutMs),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        return self::collect($handle, $timeoutMs);
    }

    /**
     * @param \CurlHandle $handle
     * @return array{status: int, body: string}
     */
    private static function collect(\CurlHandle $handle, int $timeoutMs): array
    {
        $response = curl_exec($handle);
        $error = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $message = curl_error($handle);

        if ($error !== 0) {
            throw new HttpException(
                $error === CURLE_OPERATION_TIMEDOUT
                    ? sprintf('Délai dépassé (%d ms).', $timeoutMs)
                    : 'API injoignable : ' . $message,
                $error === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network',
            );
        }

        return ['status' => $status, 'body' => (string) $response];
    }
}
