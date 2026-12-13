<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Contrat minimal d'une source de discographie.
 *
 * Permet de remplacer MusicBrainz par Discogs (ou une autre base) sans
 * toucher à la logique métier de Vinyle\Discography.
 */
interface DiscographySource
{
    /**
     * Artistes candidats pour un nom saisi, du plus probable au moins probable.
     *
     * @return list<array{id: string, name: string, sort_name: string, type: string, country: string, disambiguation: string, score: int}>
     */
    public function searchArtists(string $name): array;

    /**
     * Répertoire d'un artiste.
     *
     * `groups` contient les groupes de sorties bruts du fournisseur,
     * `vinyl` les identifiants de groupes ayant au moins une édition vinyle,
     * `vinyl_complete` indique si la liste vinyle a pu être établie sans
     * troncature, `partial` si le fournisseur n'a pas renvoyé tout le
     * répertoire (quota, indisponibilité).
     *
     * @return array{groups: list<array<string, mixed>>, vinyl: list<string>, vinyl_complete: bool, partial: bool}
     */
    public function discography(string $artistId): array;
}
