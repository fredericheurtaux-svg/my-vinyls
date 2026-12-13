<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Prompts de reconnaissance d'une pochette.
 *
 * Chaque token de prompt est facturé à chaque appel : on reste volontairement
 * court. Le mot « JSON » doit apparaître dans le prompt, c'est une exigence du
 * mode `json_object` de DeepSeek.
 */
final class Prompts
{
    public const SYSTEM = "Tu identifies des pochettes d'albums vinyles. Tu réponds uniquement par un objet JSON valide, sans commentaire ni texte autour.";

    public const USER = <<<'TXT'
        Identifie l'artiste principal et le titre de l'album de cette pochette.
        - Si la pochette n'est pas un album (photo floue, objet, etc.), mets "is_cover": false.
        - N'invente rien : si un champ est illisible ou incertain, mets null.
        - "year" = année de première sortie de l'album, uniquement si tu en es sûr.
        - "confidence" = ta certitude globale entre 0 et 1.
        - "notes" = 12 mots maximum, en français, sur ce qui a permis l'identification.

        Réponds exactement en JSON :
        {"artist": string|null, "album": string|null, "year": number|null, "is_cover": boolean, "confidence": number, "notes": string}
        TXT;

    public const VALUATION_SYSTEM = "Tu estimes la valeur de revente de vinyles d'occasion. Tu réponds uniquement par un objet JSON valide, sans commentaire ni texte autour.";

    public const VALUATION_USER = <<<'TXT'
        Estime la valeur de revente en euros d'un vinyle d'occasion en bon état, édition courante.
        - Ignore les éditions rares ou de collection.
        - Si tu ne connais pas assez l'album, mets "low" et "high" à null : n'invente pas de prix.
        - "low" <= "high", nombres ronds, en euros.

        Albums à estimer, une ligne par album au format identifiant|artiste|album :
        %s

        Réponds exactement en JSON :
        {"estimates": [{"id": string, "low": number|null, "high": number|null}]}
        TXT;

    /**
     * @param list<array{id: string, artist: string, album: string}> $items
     */
    public static function valuationUser(array $items): string
    {
        $lines = [];
        foreach ($items as $item) {
            $lines[] = sprintf('%s|%s|%s', $item['id'], $item['artist'], $item['album']);
        }

        return sprintf(self::VALUATION_USER, implode("\n", $lines));
    }
}
