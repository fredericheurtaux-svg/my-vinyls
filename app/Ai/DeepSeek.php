<?php

declare(strict_types=1);

namespace Vinyle\Ai;

use Vinyle\Config;
use Vinyle\Http;
use Vinyle\HttpException;

/**
 * Adaptateur DeepSeek (API compatible OpenAI).
 *
 * Vérifié le 2026-12 : le modèle `deepseek-flash` accepte les images ;
 * `deepseek-v4-pro` ne les accepte pas.
 * - 1024 tokens maximum par image, quel que soit le poids envoyé.
 * - `detail: "low"` rétrograde l'image en 512x512 côté fournisseur.
 * - Le mode « thinking » est actif par défaut : on le désactive, car il gonfle
 *   les tokens de sortie (donc le coût et la latence) sans gain ici.
 */
final class DeepSeek implements Provider, Estimator
{
    /** @param array<string, mixed> $cfg */
    public function __construct(private array $cfg) {}

    public function name(): string
    {
        return 'deepseek';
    }

    public function model(): string
    {
        return (string) ($this->cfg['model'] ?? 'deepseek-flash');
    }

    public function available(): bool
    {
        return trim((string) ($this->cfg['api_key'] ?? '')) !== '';
    }

    public function identifyCover(array $input): array
    {
        $this->requireKey();

        return $this->send([
            'model' => $this->model(),
            'messages' => [
                ['role' => 'system', 'content' => $input['system']],
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $input['user']],
                        [
                            'type' => 'image_url',
                            'image_url' => [
                                'url' => sprintf('data:%s;base64,%s', $input['mime'], $input['base64']),
                                'detail' => $input['detail'],
                            ],
                        ],
                    ],
                ],
            ],
            'response_format' => ['type' => 'json_object'],
            'thinking' => ['type' => 'disabled'],
            'temperature' => 0,
            'max_tokens' => 400,
            'stream' => false,
        ]);
    }

    /**
     * Estimation de valeur : appel strictement textuel, sans aucune image.
     *
     * @param array{system: string, user: string} $input
     * @return array{json: array<string, mixed>, usage: array{promptTokens: int, completionTokens: int, cacheHitTokens: int}}
     */
    public function estimateValues(array $input): array
    {
        $this->requireKey();

        return $this->send([
            'model' => $this->model(),
            'messages' => [
                ['role' => 'system', 'content' => $input['system']],
                ['role' => 'user', 'content' => $input['user']],
            ],
            'response_format' => ['type' => 'json_object'],
            'thinking' => ['type' => 'disabled'],
            'temperature' => 0,
            'max_tokens' => 700,
            'stream' => false,
        ]);
    }

    private function requireKey(): void
    {
        if (!$this->available()) {
            throw new ProviderError(
                'Clé API DeepSeek absente. Renseignez-la dans config/config.php ou utilisez le fournisseur « mock ».',
                null,
                'missing_api_key',
            );
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{json: array<string, mixed>, usage: array{promptTokens: int, completionTokens: int, cacheHitTokens: int}}
     */
    private function send(array $body): array
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new ProviderError('Requête illisible.', null, 'encode_error');
        }

        $timeout = (int) ($this->cfg['timeout_ms'] ?? 60_000);
        $url = rtrim((string) ($this->cfg['base_url'] ?? 'https://api.deepseek.com'), '/') . '/chat/completions';

        try {
            $response = Http::postJson(
                $url,
                ['Authorization' => 'Bearer ' . (string) $this->cfg['api_key']],
                $json,
                $timeout,
            );
        } catch (HttpException $error) {
            throw new ProviderError($error->getMessage(), null, $error->reason());
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = trim(substr($response['body'], 0, 300));

            throw new ProviderError(
                sprintf('DeepSeek a répondu %d : %s', $response['status'], $detail !== '' ? $detail : 'sans détail'),
                $response['status'],
                'http_error',
            );
        }

        $payload = json_decode($response['body'], true);
        if (!is_array($payload)) {
            throw new ProviderError('Réponse DeepSeek illisible.', $response['status'], 'invalid_response');
        }

        $message = $payload['choices'][0]['message']['content'] ?? null;
        if (!is_string($message) || trim($message) === '') {
            $reason = $payload['choices'][0]['finish_reason'] ?? 'inconnu';

            throw new ProviderError(
                sprintf('Réponse DeepSeek vide ou refusée (finish_reason : %s).', (string) $reason),
                null,
                'empty_response',
            );
        }

        $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];

        return [
            'json' => self::parseJsonObject($message),
            'usage' => [
                'promptTokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completionTokens' => (int) ($usage['completion_tokens'] ?? 0),
                'cacheHitTokens' => (int) ($usage['prompt_cache_hit_tokens'] ?? 0),
            ],
        ];
    }

    /**
     * Le modèle peut entourer le JSON de texte ou de balises Markdown.
     *
     * @return array<string, mixed>
     */
    public static function parseJsonObject(string $text): array
    {
        $trimmed = trim($text);
        $candidates = [$trimmed];

        if (preg_match('/```(?:json)?\s*(.*?)```/is', $trimmed, $matches) === 1) {
            $candidates[] = trim($matches[1]);
        }

        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $candidates[] = substr($trimmed, $start, $end - $start + 1);
        }

        foreach ($candidates as $candidate) {
            $parsed = json_decode($candidate, true);
            if (is_array($parsed)) {
                return $parsed;
            }
        }

        throw new ProviderError('Le modèle n’a pas renvoyé de JSON exploitable.', null, 'invalid_json');
    }
}
