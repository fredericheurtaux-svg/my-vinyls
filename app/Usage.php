<?php

declare(strict_types=1);

namespace Vinyle;

/**
 * Journal de consommation des API d'IA.
 *
 * Deux catégories distinctes : la reconnaissance (une requête par photo, avec
 * image) et la valorisation (une requête pour plusieurs albums, texte seul).
 *
 * Trois niveaux sont conservés dans `usage.json` :
 * - `entries` : les derniers appels détaillés (plafonné, pour le diagnostic) ;
 * - `months` : agrégats mensuels par catégorie (plafonné à 36 mois) ;
 * - `totals` : cumul depuis la création de la collection.
 *
 * Les coûts sont des estimations calculées à partir des tarifs configurés et
 * des tokens réellement renvoyés par l'API : ce ne sont pas des montants facturés.
 */
final class Usage
{
    public const RECOGNITION = 'recognition';

    public const VALUATION = 'valuation';

    public const LABELS = [
        self::RECOGNITION => 'Reconnaissance',
        self::VALUATION => 'Valorisation',
    ];

    /** Derniers appels détaillés conservés (diagnostic). */
    private const MAX_ENTRIES = 100;

    /** Agrégats mensuels conservés. */
    private const MAX_MONTHS = 36;

    /** Réservations de quota actives au-delà desquelles on purge (sécurité). */
    private const MAX_RESERVATIONS = 50;

    /**
     * Enregistre un appel. Si `$reservation` est fourni, la réservation de quota
     * correspondante est libérée dans la même écriture atomique.
     *
     * @param array<string, mixed> $metrics
     */
    public static function record(string $category, array $metrics, ?string $reservation = null): void
    {
        if (!isset(self::LABELS[$category])) {
            return;
        }

        $success = (bool) ($metrics['success'] ?? true);
        $at = is_string($metrics['at'] ?? null) && $metrics['at'] !== '' ? (string) $metrics['at'] : Text::nowIso();
        $model = (string) ($metrics['model'] ?? '');
        $requests = $success
            ? max(1, (int) ($metrics['requests'] ?? $metrics['batches'] ?? 1))
            : max(0, (int) ($metrics['requests'] ?? 0));
        $albumsDefault = $category === self::VALUATION ? $requests : ($success ? 1 : 0);
        $albums = max(0, (int) ($metrics['albums'] ?? $albumsDefault));
        $cost = round((float) ($metrics['cost_usd'] ?? 0), 8);

        $entry = [
            'category' => $category,
            'at' => $at,
            'provider' => (string) ($metrics['provider'] ?? ''),
            'model' => $model,
            'requests' => $requests,
            'albums' => $albums,
            'success' => $success,
            'prompt_tokens' => (int) ($metrics['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($metrics['completion_tokens'] ?? 0),
            'cache_hit_tokens' => (int) ($metrics['cache_hit_tokens'] ?? 0),
            'cost_usd' => $cost,
            'rate' => (string) ($metrics['rate'] ?? ''),
        ];

        try {
            $collectionId = $reservation === null ? null : Quota::collectionOf($reservation);
            $store = $collectionId === null
                ? Store::inData('usage')
                : Store::inCollection($collectionId, 'usage');
            $store->mutate(static function (array $data) use ($entry, $category, $reservation, $at, $model, $cost): array {
                $entries = is_array($data['entries'] ?? null) ? array_values($data['entries']) : [];
                $entries[] = $entry;

                $months = is_array($data['months'] ?? null) ? $data['months'] : [];
                $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];
                $month = self::monthOf($at);

                $months[$month] ??= [];
                $months[$month][$category] = self::accumulate(
                    is_array($months[$month][$category] ?? null) ? $months[$month][$category] : self::blank($category),
                    $entry
                );
                $totals[$category] = self::accumulate(
                    is_array($totals[$category] ?? null) ? $totals[$category] : self::blank($category),
                    $entry
                );

                if (count($months) > self::MAX_MONTHS) {
                    ksort($months);
                    $months = array_slice($months, -self::MAX_MONTHS, null, true);
                }

                $reservations = is_array($data['reservations'] ?? null) ? $data['reservations'] : [];
                if ($reservation !== null) {
                    unset($reservations[$reservation]);
                }
                if (count($reservations) > self::MAX_RESERVATIONS) {
                    $reservations = array_slice($reservations, -self::MAX_RESERVATIONS, null, true);
                }

                return [
                    'created_at' => (string) ($data['created_at'] ?? $at),
                    'entries' => array_slice($entries, -self::MAX_ENTRIES),
                    'months' => $months,
                    'totals' => $totals,
                    'reservations' => $reservations,
                ];
            });
        } catch (\Throwable $error) {
            Log::warn('Consommation non enregistrée', ['category' => $category, 'reason' => $error->getMessage()]);
        }
    }

    /** @return list<array<string, mixed>> */
    public static function entries(): array
    {
        $data = self::read();

        return is_array($data['entries'] ?? null) ? array_values($data['entries']) : [];
    }

    /**
     * Synthèse des appels détaillés conservés (rétrocompatible avec la V1).
     *
     * @return array{categories: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public static function summary(): array
    {
        return self::summarize(self::entries());
    }

    /**
     * Synthèse d'une liste d'appels.
     *
     * @param list<array<string, mixed>> $entries
     * @return array{categories: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    public static function summarize(array $entries): array
    {
        $categories = [];
        foreach (array_keys(self::LABELS) as $category) {
            $categories[$category] = self::blank($category);
        }

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $category = (string) ($entry['category'] ?? '');
            if (!isset($categories[$category])) {
                continue;
            }
            $categories[$category] = self::accumulate($categories[$category], $entry);
        }

        $total = self::blank('total');
        $total['key'] = 'total';
        $total['label'] = 'Total';
        foreach ($categories as $counter) {
            $total = self::mergeCounter($total, $counter);
        }
        $total['last_at'] = null;
        $total['last_cost_usd'] = 0.0;
        foreach ($categories as $counter) {
            if ($counter['last_at'] !== null && ($total['last_at'] === null || $counter['last_at'] > $total['last_at'])) {
                $total['last_at'] = $counter['last_at'];
            }
            $total['last_cost_usd'] += (float) $counter['last_cost_usd'];
        }
        $total['last_cost_usd'] = round($total['last_cost_usd'], 8);

        return ['categories' => $categories, 'total' => $total];
    }

    /**
     * Consommation du mois demandé (par défaut le mois courant) et depuis la création.
     *
     * @return array<string, mixed>
     */
    public static function report(?string $month = null, ?int $now = null): array
    {
        $now ??= time();
        $month ??= gmdate('Y-m', $now);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $month = gmdate('Y-m', $now);
        }

        $data = self::read();
        $months = is_array($data['months'] ?? null) ? $data['months'] : [];
        $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];

        $current = [];
        foreach (array_keys(self::LABELS) as $category) {
            $current[$category] = self::withEur(is_array($months[$month][$category] ?? null) ? $months[$month][$category] : self::blank($category));
        }
        $all = [];
        foreach (array_keys(self::LABELS) as $category) {
            $all[$category] = self::withEur(is_array($totals[$category] ?? null) ? $totals[$category] : self::blank($category));
        }

        $history = [];
        $keys = array_keys($months);
        rsort($keys);
        foreach (array_slice($keys, 0, self::MAX_MONTHS) as $key) {
            $counter = self::blank('total');
            $counter['key'] = 'total';
            $counter['label'] = 'Total';
            foreach (array_keys(self::LABELS) as $category) {
                $counter = self::mergeCounter($counter, is_array($months[$key][$category] ?? null) ? $months[$key][$category] : self::blank($category));
            }
            $counter['label'] = (string) $key;
            $history[] = $counter;
        }

        return [
            'month' => $month,
            'created_at' => (string) ($data['created_at'] ?? ''),
            'month_summary' => self::group($current),
            'all_time' => self::group($all),
            'history' => $history,
            'estimate_note' => 'Montants estimés à partir des tarifs configurés et des tokens renvoyés par l\'API : ce ne sont pas des montants facturés.',
        ];
    }

    /**
     * Agrégats bruts d'un mois pour une collection donnée, sans dépendre de la
     * session (statistiques administrateur et « Mon compte »).
     *
     * @return array{months: array<string, mixed>, totals: array<string, mixed>, reservations: array<string, mixed>, created_at: string}
     */
    public static function forCollection(string $collectionId): array
    {
        try {
            $data = Store::inCollection($collectionId, 'usage')->read();
        } catch (\Throwable) {
            $data = [];
        }

        return [
            'months' => is_array($data['months'] ?? null) ? $data['months'] : [],
            'totals' => is_array($data['totals'] ?? null) ? $data['totals'] : [],
            'reservations' => is_array($data['reservations'] ?? null) ? $data['reservations'] : [],
            'created_at' => (string) ($data['created_at'] ?? ''),
        ];
    }

    /** Mois `YYYY-MM` d'une date ISO (UTC). */
    public static function monthOf(string $iso): string
    {
        $timestamp = strtotime($iso);

        return gmdate('Y-m', $timestamp === false ? time() : $timestamp);
    }

    /** Premier instant du mois suivant, en UTC. */
    public static function resetsAt(?int $now = null): string
    {
        $now ??= time();
        $month = (int) gmdate('n', $now);
        $year = (int) gmdate('Y', $now);
        if ($month === 12) {
            $year++;
            $month = 1;
        } else {
            $month++;
        }

        return gmdate('Y-m-d\TH:i:s+00:00', gmmktime(0, 0, 0, $month, 1, $year));
    }

    /**
     * Journal de la collection courante (stockage privé par collection), ou
     * journal global historique lorsqu'aucune collection n'est active.
     *
     * @return array<string, mixed>
     */
    private static function read(): array
    {
        try {
            $store = Context::exists()
                ? Store::inCollection(Context::id(), 'usage')
                : Store::inData('usage');
            $data = $store->read();
        } catch (\Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function blank(string $category): array
    {
        $label = self::LABELS[$category] ?? ucfirst($category);

        return [
            'key' => $category,
            'label' => $label,
            'requests' => 0,
            'albums' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'cache_hit_tokens' => 0,
            'cost_usd' => 0.0,
            'cost_eur' => 0.0,
            'success' => 0,
            'failed' => 0,
            'models' => [],
            'last_at' => null,
            'last_cost_usd' => 0.0,
        ];
    }

    /**
     * @param array<string, mixed> $counter
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public static function accumulate(array $counter, array $entry): array
    {
        $success = (bool) ($entry['success'] ?? true);
        $requests = (int) ($entry['requests'] ?? 1);
        $albums = (int) ($entry['albums'] ?? ($success ? $requests : 0));
        $cost = (float) ($entry['cost_usd'] ?? 0);
        $at = is_string($entry['at'] ?? null) ? (string) $entry['at'] : null;
        $model = (string) ($entry['model'] ?? '');

        $models = is_array($counter['models'] ?? null) ? $counter['models'] : [];
        if ($model !== '') {
            $models[$model] = (int) ($models[$model] ?? 0) + max(1, $requests);
        }

        $counter['requests'] = (int) ($counter['requests'] ?? 0) + max(0, $requests);
        $counter['albums'] = (int) ($counter['albums'] ?? 0) + max(0, $albums);
        $counter['prompt_tokens'] = (int) ($counter['prompt_tokens'] ?? 0) + (int) ($entry['prompt_tokens'] ?? 0);
        $counter['completion_tokens'] = (int) ($counter['completion_tokens'] ?? 0) + (int) ($entry['completion_tokens'] ?? 0);
        $counter['cache_hit_tokens'] = (int) ($counter['cache_hit_tokens'] ?? 0) + (int) ($entry['cache_hit_tokens'] ?? 0);
        $counter['cost_usd'] = round((float) ($counter['cost_usd'] ?? 0) + $cost, 8);
        if ($success) {
            $counter['success'] = (int) ($counter['success'] ?? 0) + max(1, $requests);
        } else {
            $counter['failed'] = (int) ($counter['failed'] ?? 0) + 1;
        }
        $counter['models'] = $models;
        if ($at !== null && ($counter['last_at'] === null || $at > (string) $counter['last_at'])) {
            $counter['last_at'] = $at;
            $counter['last_cost_usd'] = round($cost, 8);
        } elseif ($counter['last_at'] === null) {
            $counter['last_at'] = $at;
        }

        return self::withEur($counter);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function mergeCounter(array $base, array $extra): array
    {
        $models = is_array($base['models'] ?? null) ? $base['models'] : [];
        foreach ((array) ($extra['models'] ?? []) as $name => $count) {
            $models[(string) $name] = (int) ($models[(string) $name] ?? 0) + (int) $count;
        }
        $base['requests'] = (int) ($base['requests'] ?? 0) + (int) ($extra['requests'] ?? 0);
        $base['albums'] = (int) ($base['albums'] ?? 0) + (int) ($extra['albums'] ?? 0);
        $base['prompt_tokens'] = (int) ($base['prompt_tokens'] ?? 0) + (int) ($extra['prompt_tokens'] ?? 0);
        $base['completion_tokens'] = (int) ($base['completion_tokens'] ?? 0) + (int) ($extra['completion_tokens'] ?? 0);
        $base['cache_hit_tokens'] = (int) ($base['cache_hit_tokens'] ?? 0) + (int) ($extra['cache_hit_tokens'] ?? 0);
        $base['cost_usd'] = round((float) ($base['cost_usd'] ?? 0) + (float) ($extra['cost_usd'] ?? 0), 8);
        $base['success'] = (int) ($base['success'] ?? 0) + (int) ($extra['success'] ?? 0);
        $base['failed'] = (int) ($base['failed'] ?? 0) + (int) ($extra['failed'] ?? 0);
        $base['models'] = $models;
        if (($extra['last_at'] ?? null) !== null && (($base['last_at'] ?? null) === null || (string) $extra['last_at'] > (string) $base['last_at'])) {
            $base['last_at'] = (string) $extra['last_at'];
            $base['last_cost_usd'] = (float) ($extra['last_cost_usd'] ?? 0);
        }

        return self::withEur($base);
    }

    /**
     * @param array<string, mixed> $counter
     * @return array<string, mixed>
     */
    private static function withEur(array $counter): array
    {
        $counter['cost_eur'] = Pricing::toEur((float) ($counter['cost_usd'] ?? 0));

        return $counter;
    }

    /**
     * @param array<string, array<string, mixed>> $counters
     * @return array{categories: array<string, array<string, mixed>>, total: array<string, mixed>}
     */
    private static function group(array $counters): array
    {
        $total = self::blank('total');
        $total['key'] = 'total';
        $total['label'] = 'Total';
        foreach ($counters as $counter) {
            $total = self::mergeCounter($total, $counter);
        }

        return ['categories' => $counters, 'total' => $total];
    }
}
