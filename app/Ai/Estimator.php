<?php

declare(strict_types=1);

namespace Vinyle\Ai;

/**
 * Capacité complémentaire : estimation textuelle de valeur.
 *
 * Volontairement séparée de `Provider` pour ne pas toucher au contrat de
 * reconnaissance visuelle déjà validé. Un fournisseur peut implémenter l'un,
 * l'autre, ou les deux.
 */
interface Estimator
{
    public function name(): string;

    public function model(): string;

    /**
     * @param array{system: string, user: string} $input
     * @return array{json: array<string, mixed>, usage: array{promptTokens: int, completionTokens: int, cacheHitTokens: int}}
     * @throws ProviderError
     */
    public function estimateValues(array $input): array;
}
