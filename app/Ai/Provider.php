<?php

declare(strict_types=1);

namespace Vinyle\Ai;

/**
 * Contrat commun aux fournisseurs de reconnaissance visuelle.
 *
 * Un fournisseur reçoit une image déjà compressée + les textes d'instruction et
 * renvoie le JSON brut du modèle et l'usage réel. Aucune logique métier (prompt,
 * coût, persistance) n'est implémentée ici : c'est ce qui permet de changer de
 * modèle sans toucher au reste de l'application.
 */
interface Provider
{
    public function name(): string;

    public function model(): string;

    public function available(): bool;

    /**
     * @param array{base64: string, mime: string, detail: string, system: string, user: string} $input
     * @return array{json: array<string, mixed>, usage: array{promptTokens: int, completionTokens: int, cacheHitTokens: int}}
     * @throws ProviderError
     */
    public function identifyCover(array $input): array;
}
