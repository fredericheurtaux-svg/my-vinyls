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
}
