<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Quotas individuels par compte (reconnaissance, valorisation, budget, stockage).
 *
 * - `null` = pas de limite, `0` = interdit ;
 * - `unlimited` = compte sans aucun plafond (les autres champs sont ignorés) ;
 * - `ai_enabled` (V1) reste la clé maîtresse : s'il est faux, toute l'IA est coupée.
 *
 * Le contrôle a lieu côté serveur avant chaque appel API. Pour que deux requêtes
 * simultanées ne puissent pas dépasser un plafond, la vérification et la
 * réservation sont faites dans une même écriture atomique de `usage.json`
 * (verrou exclusif) : `reserve()` réserve des unités, `Usage::record()` les
 * remplace par la consommation réelle, `release()` les libère en cas d'échec.
 */
final class Quota
{
    public const RECOGNITION = 'recognition';

    public const VALUATION = 'valuation';

    /** Compteurs mensuels remis à zéro au changement de mois (sans tâche planifiée). */
    public const LIMITS = [
        'recognition_per_month' => 'reconnaissances',
        'valuation_albums_per_month' => 'albums valorisés',
        'budget_eur_per_month' => 'budget mensuel estimé',
        'storage_mb' => 'stockage',
    ];

    /**
     * Valeurs par défaut : aucun plafond (comportement V1 inchangé), IA autorisée.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $configured = Config::get('quotas.defaults', []);
        $base = self::template();
        if (is_array($configured)) {
            $base = array_merge($base, array_intersect_key($configured, $base));
        }

        return self::clean($base, $base);
    }

    /**
     * Gabarit interne : évite toute récursion entre defaults() et clean().
     *
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        return [
            'recognition_per_month' => null,
            'valuation_albums_per_month' => null,
            'budget_eur_per_month' => null,
            'storage_mb' => null,
            'ai_recognition' => true,
            'ai_valuation' => true,
            'unlimited' => false,
        ];
    }

    /**
     * Normalise des quotas transmis par un formulaire ou stockés.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    public static function clean(mixed $input, array $base = []): array
    {
        if (!is_array($input)) {
            $input = [];
        }
        $base = $base === [] ? self::defaults() : array_merge(self::template(), array_intersect_key($base, self::template()));

        $out = $base;
        foreach (['recognition_per_month', 'valuation_albums_per_month', 'storage_mb'] as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $out[$key] = self::nullableNumber($input[$key], false);
        }
        if (array_key_exists('budget_eur_per_month', $input)) {
            $out['budget_eur_per_month'] = self::nullableNumber($input['budget_eur_per_month'], true);
        }
        foreach (['ai_recognition', 'ai_valuation', 'unlimited'] as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = is_string($input[$key]) ? mb_strtolower(trim($input[$key])) : $input[$key];
            if ($value === 'oui') {
                $value = true;
            } elseif ($value === 'non') {
                $value = false;
            }
            $out[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }

        return $out;
    }

    /**
     * Quotas effectifs d'un compte : valeurs par défaut écrasées par celles du
     * compte. Un compte « sans limite » n'a ni plafond ni IA coupée.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function forUser(array $user): array
    {
        $stored = is_array($user['quotas'] ?? null) ? $user['quotas'] : [];
        $quotas = self::clean($stored);
        if (!empty($quotas['unlimited'])) {
            foreach (array_keys(self::LIMITS) as $key) {
                $quotas[$key] = null;
            }
            $quotas['ai_recognition'] = true;
            $quotas['ai_valuation'] = true;
        }
        $quotas['ai_enabled'] = (bool) ($user['ai_enabled'] ?? true);

        return $quotas;
    }

    /**
     * L'IA est-elle autorisée pour cette catégorie sur ce compte ?
     *
     * @param array<string, mixed> $user
     */
    public static function aiAllowed(array $user, string $category): bool
    {
        $quotas = self::forUser($user);
        if (!$quotas['ai_enabled']) {
            return false;
        }
        if (!empty($quotas['unlimited'])) {
            return true;
        }

        return $category === self::VALUATION
            ? (bool) $quotas['ai_valuation']
            : (bool) $quotas['ai_recognition'];
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function assertAi(array $user, string $category): void
    {
        if (!self::aiAllowed($user, $category)) {
            $label = $category === self::VALUATION ? 'valorisation' : 'reconnaissance des pochettes';
            throw new QuotaExceeded(
                "La fonctionnalité IA « $label » n'est pas autorisée pour ce compte.",
                'disabled',
                ['category' => $category, 'resets_at' => null],
            );
        }
    }

    /**
     * État complet des quotas d'un compte, pour l'interface (compte et administration).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function status(array $user, ?int $now = null, ?string $month = null): array
    {
        $now ??= time();
        $month ??= gmdate('Y-m', $now);
        $quotas = self::forUser($user);
        $collectionId = (string) ($user['collection_id'] ?? '');
        $usage = Context::valid($collectionId) ? Usage::forCollection($collectionId) : ['months' => [], 'totals' => [], 'reservations' => [], 'created_at' => ''];
        $monthUsage = is_array($usage['months'][$month] ?? null) ? $usage['months'][$month] : [];
        $reserved = self::reservedFor($usage['reservations'], $month);

        $recognitionUsed = (int) ($monthUsage[self::RECOGNITION]['requests'] ?? 0) + $reserved[self::RECOGNITION];
        $valuationUsed = (int) ($monthUsage[self::VALUATION]['albums'] ?? 0) + $reserved[self::VALUATION];
        $costEur = Pricing::toEur((float) ($monthUsage[self::RECOGNITION]['cost_usd'] ?? 0) + (float) ($monthUsage[self::VALUATION]['cost_usd'] ?? 0)) + $reserved['eur'];
        $storageUsed = self::storageUsedMb($collectionId);

        $dimensions = [
            self::RECOGNITION => self::dimension(
                'recognitions',
                'Reconnaissances',
                'reconnaissances',
                $quotas['recognition_per_month'],
                $recognitionUsed,
                $now,
            ),
            self::VALUATION => self::dimension(
                'valuations',
                'Albums valorisés',
                'albums valorisés',
                $quotas['valuation_albums_per_month'],
                $valuationUsed,
                $now,
            ),
            'budget' => self::dimension(
                'budget',
                'Budget mensuel estimé',
                'budget mensuel estimé',
                $quotas['budget_eur_per_month'],
                round($costEur, 6),
                $now,
                true,
            ),
            'storage' => self::dimension(
                'storage',
                'Stockage',
                'stockage',
                $quotas['storage_mb'],
                round($storageUsed, 3),
                null,
                true,
            ),
        ];

        return [
            'month' => $month,
            'resets_at' => Usage::resetsAt($now),
            'unlimited' => !empty($quotas['unlimited']),
            'ai_enabled' => (bool) $quotas['ai_enabled'],
            'ai' => [
                self::RECOGNITION => self::aiAllowed($user, self::RECOGNITION),
                self::VALUATION => self::aiAllowed($user, self::VALUATION),
            ],
            'limits' => $quotas,
            'used' => [
                'recognitions' => $recognitionUsed,
                'valuations' => $valuationUsed,
                'budget' => round($costEur, 6),
                'storage' => round($storageUsed, 3),
            ],
            'dimensions' => $dimensions,
            'estimate_note' => 'Le budget comparé est une estimation calculée d\'après les tarifs configurés et les tokens renvoyés par l\'API.',
        ];
    }

    /**
     * Réserve des unités de quota avant un appel API.
     *
     * @param array<string, mixed> $user
     * @return string identifiant de réservation, à passer à `Usage::record()`
     *
     * @throws QuotaExceeded
     */
    public static function reserve(array $user, string $category, int $units = 1, ?int $now = null): string
    {
        $now ??= time();
        $units = max(1, $units);
        self::assertAi($user, $category);

        $quotas = self::forUser($user);
        $month = gmdate('Y-m', $now);
        $collectionId = (string) ($user['collection_id'] ?? '');
        if (!Context::valid($collectionId)) {
            throw new RuntimeException('Aucune collection associée à ce compte.');
        }
        // La réservation porte l'identifiant de sa collection : elle peut ainsi
        // être consommée ou libérée depuis n'importe quel contexte (CLI, cron).
        $id = $collectionId . ':' . bin2hex(random_bytes(6));
        $estimateEur = $category === self::VALUATION
            ? round($units * (float) Config::get('quotas.valuation_album_eur', 0.002), 6)
            : round((float) Config::get('quotas.recognition_eur', 0.02), 6);

        $store = Store::inCollection($collectionId, 'usage');

        $store->mutate(static function (array $data) use ($id, $category, $units, $estimateEur, $month, $now, $quotas, $user): array {
            $months = is_array($data['months'] ?? null) ? $data['months'] : [];
            $reservations = is_array($data['reservations'] ?? null) ? $data['reservations'] : [];
            $monthUsage = is_array($months[$month] ?? null) ? $months[$month] : [];
            $reserved = self::reservedFor($reservations, $month);

            $recognition = (int) ($monthUsage[self::RECOGNITION]['requests'] ?? 0) + $reserved[self::RECOGNITION];
            $valuation = (int) ($monthUsage[self::VALUATION]['albums'] ?? 0) + $reserved[self::VALUATION];
            $costEur = Pricing::toEur((float) ($monthUsage[self::RECOGNITION]['cost_usd'] ?? 0) + (float) ($monthUsage[self::VALUATION]['cost_usd'] ?? 0)) + $reserved['eur'];

            $resetsAt = Usage::resetsAt($now);

            if ($category === self::VALUATION) {
                self::checkLimit($user, 'valuation_albums_per_month', 'valuation', $valuation + $units, $units, 'albums valorisés', $resetsAt);
            } else {
                self::checkLimit($user, 'recognition_per_month', 'recognition', $recognition + $units, $units, 'reconnaissances', $resetsAt);
            }
            self::checkLimit($user, 'budget_eur_per_month', 'budget', $costEur + $estimateEur, $estimateEur, 'budget mensuel estimé', $resetsAt, true);

            $reservations[$id] = [
                'category' => $category,
                'units' => $units,
                'eur' => $estimateEur,
                'month' => $month,
                'at' => gmdate('Y-m-d\TH:i:s+00:00', $now),
            ];
            if (count($reservations) > 50) {
                $reservations = array_slice($reservations, -50, null, true);
            }

            $data['months'] = $months;
            $data['reservations'] = $reservations;
            $data['created_at'] ??= gmdate('Y-m-d\TH:i:s+00:00', $now);
            $data['entries'] ??= [];
            $data['totals'] ??= [];

            return $data;
        });

        return $id;
    }

    /** Collection à laquelle appartient une réservation (null si identifiant inconnu). */
    public static function collectionOf(string $reservation): ?string
    {
        $collectionId = strstr($reservation, ':', true);
        if (is_string($collectionId) && Context::valid($collectionId)) {
            return $collectionId;
        }

        return null;
    }

    /** Libère une réservation qui n'a pas abouti. */
    public static function release(string $reservation): void
    {
        try {
            $collectionId = self::collectionOf($reservation);
            $store = $collectionId === null
                ? Store::inData('usage')
                : Store::inCollection($collectionId, 'usage');
            $store->mutate(static function (array $data) use ($reservation): array {
                $reservations = is_array($data['reservations'] ?? null) ? $data['reservations'] : [];
                unset($reservations[$reservation]);
                $data['reservations'] = $reservations;

                return $data;
            });
        } catch (\Throwable $error) {
            Log::warn('Réservation de quota non libérée', ['reason' => $error->getMessage()]);
        }
    }

    /**
     * Vérifie la limite de stockage avant d'enregistrer un fichier.
     *
     * @param array<string, mixed> $user
     *
     * @throws QuotaExceeded
     */
    public static function assertStorage(array $user, int $additionalBytes = 0): void
    {
        $quotas = self::forUser($user);
        $limit = $quotas['storage_mb'];
        if ($limit === null) {
            return;
        }
        $collectionId = (string) ($user['collection_id'] ?? '');
        $used = self::storageUsedMb($collectionId) + max(0, $additionalBytes) / (1024 * 1024);
        if ($used > (float) $limit) {
            throw new QuotaExceeded(
                sprintf(
                    'Espace de stockage insuffisant : %.1f Mo utilisés sur %s Mo autorisés.',
                    self::storageUsedMb($collectionId),
                    self::number((float) $limit),
                ),
                'storage',
                [
                    'category' => 'storage',
                    'limit' => (float) $limit,
                    'used' => round($used, 3),
                    'resets_at' => null,
                ],
            );
        }
    }

    /** Espace occupé par une collection (JSON + médias), en mégaoctets. */
    public static function storageUsedMb(string $collectionId): float
    {
        if (!Context::valid($collectionId)) {
            return 0.0;
        }
        $dir = Context::dir($collectionId);
        if (!is_dir($dir)) {
            return 0.0;
        }

        $bytes = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $bytes += $file->getSize();
                }
            }
        } catch (\Throwable) {
            return 0.0;
        }

        return $bytes / (1024 * 1024);
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
    }

    /**
     * @param list<array<string, mixed>>|array<string, mixed> $reservations
     * @return array{recognition: int, valuation: int, eur: float}
     */
    private static function reservedFor(array $reservations, string $month): array
    {
        $out = [self::RECOGNITION => 0, self::VALUATION => 0, 'eur' => 0.0];
        foreach ($reservations as $reservation) {
            if (!is_array($reservation) || ($reservation['month'] ?? '') !== $month) {
                continue;
            }
            $category = (string) ($reservation['category'] ?? '');
            if ($category === self::RECOGNITION || $category === self::VALUATION) {
                $out[$category] += (int) ($reservation['units'] ?? 0);
            }
            $out['eur'] += (float) ($reservation['eur'] ?? 0);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $user
     *
     * @throws QuotaExceeded
     */
    private static function checkLimit(
        array $user,
        string $key,
        string $reason,
        float $projected,
        float $units,
        string $label,
        string $resetsAt,
        bool $isBudget = false,
    ): void {
        $quotas = self::forUser($user);
        $limit = $quotas[$key];
        if ($limit === null) {
            return;
        }
        if ($projected <= (float) $limit) {
            return;
        }

        $format = static fn (float $value): string => $isBudget ? number_format($value, 2, ',', ' ') . ' €' : (string) (int) round($value);
        $message = sprintf(
            'Quota mensuel atteint (%s) : %s sur %s. Nouvelle remise à zéro le %s.',
            $label,
            $format($projected - $units),
            $format((float) $limit),
            self::frenchDate($resetsAt),
        );

        throw new QuotaExceeded($message, $reason, [
            'category' => $reason,
            'limit' => (float) $limit,
            'requested' => $units,
            'resets_at' => $resetsAt,
        ]);
    }

    /**
     * @param array<string, mixed> $quotas
     * @return array<string, mixed>
     */
    private static function dimension(
        string $key,
        string $label,
        string $unit,
        ?float $limit,
        float $used,
        ?int $now,
        bool $isCurrency = false,
    ): array {
        $remaining = $limit === null ? null : max(0.0, (float) $limit - $used);

        return [
            'key' => $key,
            'label' => $label,
            'unit' => $unit,
            'limit' => $limit,
            'used' => round($used, 4),
            'remaining' => $remaining === null ? null : round($remaining, 4),
            'percent' => $limit === null || (float) $limit <= 0 ? null : (int) min(100, round($used / (float) $limit * 100)),
            'reached' => $limit !== null && $used >= (float) $limit,
            'near' => $limit !== null && (float) $limit > 0 && $used / (float) $limit >= 0.8,
            'currency' => $isCurrency,
            'resets_at' => $now === null ? null : Usage::resetsAt($now),
        ];
    }

    private static function nullableNumber(mixed $value, bool $float): int|float|null
    {
        if ($value === null || $value === '' || $value === 'null' || $value === 'illimite' || $value === 'illimité') {
            return null;
        }
        if (is_string($value)) {
            $value = str_replace([' ', ','], ['', '.'], trim($value));
        }
        if (!is_numeric($value)) {
            return null;
        }
        $number = $float ? round((float) $value, 4) : (int) $value;

        return $float ? max(0.0, (float) $number) : max(0, (int) $number);
    }

    private static function frenchDate(string $iso): string
    {
        $timestamp = strtotime($iso);
        if ($timestamp === false) {
            return $iso;
        }
        $months = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return sprintf('%d %s %d à 00:00 UTC', (int) gmdate('j', $timestamp), $months[(int) gmdate('n', $timestamp)], (int) gmdate('Y', $timestamp));
    }
}
