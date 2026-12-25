<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Invitations en lecture seule (`var/invitations.json`).
 *
 * Une invitation cible une adresse e-mail et une collection, toujours avec le
 * rôle lecteur. Seule l'empreinte SHA-256 du jeton de lien est conservée.
 *
 * Cas gérés :
 *  - A : aucun compte pour cette adresse → le destinataire crée son compte en
 *        confirmant son nom et en définissant son mot de passe ;
 *  - B : un compte vérifié existe → le destinataire se connecte avec ce compte
 *        et accepte l'invitation sans changer de mot de passe ;
 *  - C : une invitation est déjà en attente → elle est renouvelée et l'ancien
 *        lien est invalidé, sans créer de doublon ;
 *  - D : l'accès existe déjà → aucune nouvelle autorisation.
 */
final class Invitations
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const CANCELLED = 'cancelled';

    private const BYTES = 32;

    public static function hours(): int
    {
        return max(1, min(720, (int) Config::get('security.invitation_hours', 48)));
    }

    public static function ttlSeconds(): int
    {
        return self::hours() * 3600;
    }

    /**
     * Invite une adresse e-mail en lecture seule sur une collection.
     *
     * @return array{case: string, renewed: bool, existing: bool, invitation: array<string, mixed>|null, token: string|null, email: string, name: string, message: string}
     */
    public static function invite(string $collectionId, string $email, string $name, string $byUserId): array
    {
        self::assertManager($collectionId, $byUserId);
        $email = Users::normalizeEmail($email);
        if (!Users::validEmail($email)) {
            throw new RuntimeException('Adresse e-mail invalide.');
        }
        $name = Text::clean($name, 80);
        if ($name === null) {
            throw new RuntimeException('Indiquez le nom de la personne à inviter.');
        }

        $account = self::accountFor($email);
        if ($account !== null) {
            $userId = (string) $account['id'];
            if (Permissions::roleFor($userId, $collectionId) !== null) {
                return self::outcome('already', false, true, null, null, $email, $name, 'Ce compte a déjà accès à cette collection.');
            }
            if (($account['active'] ?? false) !== true) {
                return self::outcome('inactive', false, true, null, null, $email, $name, 'Le compte associé à cette adresse est désactivé.');
            }
            if (!self::verified($account, $email)) {
                return self::outcome('unverified', false, true, null, null, $email, $name, 'Un compte existe déjà pour cette adresse mais elle n\'est pas encore vérifiée.');
            }
        }

        $existing = $account !== null;
        $raw = self::random();
        $now = time();
        $nowIso = Text::nowIso();
        $expiresIso = gmdate('Y-m-d\TH:i:s\Z', $now + self::ttlSeconds());
        $hash = self::hash($raw);
        $renewed = false;
        $public = null;

        Store::invitations()->mutate(static function (array $data) use ($collectionId, $email, $name, $byUserId, $hash, $now, $nowIso, $expiresIso, &$renewed, &$public): array {
            $data['version'] = 1;
            $entries = self::entries($data);
            $replaced = false;
            foreach ($entries as $index => $entry) {
                if (($entry['collection_id'] ?? null) !== $collectionId
                    || ($entry['email'] ?? null) !== $email
                    || ($entry['status'] ?? null) !== self::PENDING
                ) {
                    continue;
                }
                $entry['name'] = $name;
                $entry['invited_by'] = $byUserId;
                $entry['token_hash'] = $hash;
                $entry['created_at'] = $nowIso;
                $entry['expires_at'] = $expiresIso;
                $entry['last_sent_at'] = $nowIso;
                $entries[$index] = $entry;
                $public = self::publicEntry($entry, $now);
                $replaced = true;
                break;
            }
            if (!$replaced) {
                $entry = [
                    'id' => Text::uuid(),
                    'collection_id' => $collectionId,
                    'email' => $email,
                    'name' => $name,
                    'invited_by' => $byUserId,
                    'role' => Permissions::READER,
                    'token_hash' => $hash,
                    'status' => self::PENDING,
                    'created_at' => $nowIso,
                    'expires_at' => $expiresIso,
                    'last_sent_at' => $nowIso,
                    'accepted_at' => null,
                    'accepted_by' => null,
                    'cancelled_at' => null,
                ];
                $entries[] = $entry;
                $public = self::publicEntry($entry, $now);
            }
            $renewed = $replaced;
            $data['invitations'] = self::pruned($entries, $now);
            $data['updated_at'] = $nowIso;

            return $data;
        });

        return self::outcome(
            $existing ? 'existing' : 'created',
            $renewed,
            $existing,
            $public,
            $raw,
            $email,
            $name,
            'Invitation enregistrée.'
        );
    }

    /**
     * Renouvelle une invitation en attente : un nouveau lien est émis et
     * l'ancien est immédiatement invalidé.
     *
     * @return array{invitation: array<string, mixed>, token: string, email: string, name: string, existing: bool}
     */
    public static function resend(string $invitationId, string $byUserId): array
    {
        $target = null;
        foreach (self::entries(Store::invitations()->read()) as $entry) {
            if (($entry['id'] ?? null) === $invitationId) {
                $target = $entry;
                break;
            }
        }
        if ($target === null) {
            throw new RuntimeException('Invitation introuvable.');
        }
        $collectionId = (string) ($target['collection_id'] ?? '');
        self::assertManager($collectionId, $byUserId);
        if (($target['status'] ?? null) !== self::PENDING) {
            throw new RuntimeException('Cette invitation a déjà été traitée.');
        }
        $email = (string) ($target['email'] ?? '');
        $name = (string) ($target['name'] ?? '');

        $account = self::accountFor($email);
        if ($account !== null && Permissions::roleFor((string) $account['id'], $collectionId) !== null) {
            throw new RuntimeException('Ce compte a déjà accès à cette collection.');
        }

        $raw = self::random();
        $now = time();
        $nowIso = Text::nowIso();
        $expiresIso = gmdate('Y-m-d\TH:i:s\Z', $now + self::ttlSeconds());
        $hash = self::hash($raw);
        $public = null;

        Store::invitations()->mutate(static function (array $data) use ($invitationId, $hash, $now, $nowIso, $expiresIso, &$public): array {
            $entries = self::entries($data);
            foreach ($entries as $index => $entry) {
                if (($entry['id'] ?? null) !== $invitationId) {
                    continue;
                }
                if (($entry['status'] ?? null) !== self::PENDING) {
                    throw new RuntimeException('Cette invitation a déjà été traitée.');
                }
                $entry['token_hash'] = $hash;
                $entry['created_at'] = $nowIso;
                $entry['expires_at'] = $expiresIso;
                $entry['last_sent_at'] = $nowIso;
                $entries[$index] = $entry;
                $public = self::publicEntry($entry, $now);
                break;
            }
            if ($public === null) {
                throw new RuntimeException('Invitation introuvable.');
            }
            $data['version'] = 1;
            $data['invitations'] = self::pruned($entries, $now);
            $data['updated_at'] = $nowIso;

            return $data;
        });

        return [
            'invitation' => (array) $public,
            'token' => $raw,
            'email' => $email,
            'name' => $name,
            'existing' => $account !== null,
        ];
    }

    /** Annule une invitation en attente. */
    public static function cancel(string $invitationId, string $byUserId): bool
    {
        $target = null;
        foreach (self::entries(Store::invitations()->read()) as $entry) {
            if (($entry['id'] ?? null) === $invitationId) {
                $target = $entry;
                break;
            }
        }
        if ($target === null) {
            return false;
        }
        self::assertManager((string) ($target['collection_id'] ?? ''), $byUserId);
        if (($target['status'] ?? null) !== self::PENDING) {
            return false;
        }

        $cancelled = false;
        $now = time();
        Store::invitations()->mutate(static function (array $data) use ($invitationId, $now, &$cancelled): array {
            $entries = self::entries($data);
            foreach ($entries as $index => $entry) {
                if (($entry['id'] ?? null) !== $invitationId || ($entry['status'] ?? null) !== self::PENDING) {
                    continue;
                }
                $entry['status'] = self::CANCELLED;
                $entry['token_hash'] = null;
                $entry['cancelled_at'] = Text::nowIso();
                $entries[$index] = $entry;
                $cancelled = true;
                break;
            }
            if ($cancelled) {
                $data['version'] = 1;
                $data['invitations'] = self::pruned($entries, $now);
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $cancelled;
    }

    /**
     * Révoque l'accès d'un lecteur. Le compte et ses autres accès sont conservés.
     * La révocation est immédiate : les droits sont relus à chaque requête.
     */
    public static function revoke(string $userId, string $collectionId, string $byUserId): bool
    {
        self::assertManager($collectionId, $byUserId);
        $collection = Collections::find($collectionId);
        if ($collection !== null && ($collection['owner_user_id'] ?? null) === $userId) {
            throw new RuntimeException('Le gestionnaire de la collection ne peut pas être retiré.');
        }
        if (Permissions::roleFor($userId, $collectionId) !== Permissions::READER) {
            return false;
        }

        return Permissions::revoke($userId, $collectionId);
    }

    /**
     * Lecteurs et invitations en attente d'une collection.
     *
     * @return list<array<string, mixed>>
     */
    public static function forCollection(string $collectionId): array
    {
        $now = time();
        $out = [];
        $seen = [];

        foreach (Permissions::forCollection($collectionId) as $access) {
            if (($access['role'] ?? null) !== Permissions::READER) {
                continue;
            }
            $email = Users::normalizeEmail((string) ($access['email'] ?? ''));
            if ($email === '') {
                $email = Users::normalizeEmail((string) ($access['login'] ?? ''));
            }
            $seen[$email] = true;
            $out[] = [
                'kind' => 'access',
                'user_id' => $access['user_id'],
                'invitation_id' => null,
                'display_name' => $access['display_name'],
                'login' => $access['login'],
                'email' => $email,
                'role' => Permissions::READER,
                'status' => 'active',
                'invited_at' => $access['granted_at'],
                'expires_at' => null,
                'accepted_at' => $access['granted_at'],
                'last_access_at' => $access['last_access_at'],
                'email_verified' => (bool) ($access['email_verified'] ?? false),
                'active' => (bool) ($access['active'] ?? false),
            ];
        }

        foreach (self::entries(Store::invitations()->read()) as $entry) {
            if (($entry['collection_id'] ?? null) !== $collectionId || ($entry['status'] ?? null) !== self::PENDING) {
                continue;
            }
            $email = (string) ($entry['email'] ?? '');
            if (isset($seen[$email])) {
                continue;
            }
            $expired = self::expired($entry, $now);
            $out[] = [
                'kind' => 'invitation',
                'user_id' => null,
                'invitation_id' => (string) ($entry['id'] ?? ''),
                'display_name' => (string) ($entry['name'] ?? ''),
                'login' => null,
                'email' => $email,
                'role' => Permissions::READER,
                'status' => $expired ? 'expired' : 'pending',
                'invited_at' => $entry['created_at'] ?? null,
                'expires_at' => $entry['expires_at'] ?? null,
                'accepted_at' => null,
                'last_access_at' => null,
                'email_verified' => false,
                'active' => false,
            ];
        }

        usort($out, static function (array $a, array $b): int {
            return strcmp((string) ($b['invited_at'] ?? ''), (string) ($a['invited_at'] ?? ''));
        });

        return $out;
    }

    /**
     * Examine un lien d'invitation sans le consommer.
     *
     * @return array{state: string, invitation: array<string, mixed>|null, collection: array{id: string, name: string}|null, manager: string, account: array{exists: bool, verified: bool}|null}
     */
    public static function preview(string $raw): array
    {
        $result = ['state' => 'unknown', 'invitation' => null, 'collection' => null, 'manager' => '', 'account' => null];
        if (!self::plausible($raw)) {
            return $result;
        }
        $hash = self::hash($raw);
        $now = time();
        foreach (self::entries(Store::invitations()->read()) as $entry) {
            if (!is_string($entry['token_hash'] ?? null) || !hash_equals($entry['token_hash'], $hash)) {
                continue;
            }
            if (($entry['status'] ?? null) !== self::PENDING) {
                $result['state'] = 'used';

                return $result;
            }
            $public = self::publicEntry($entry, $now);
            $collection = Collections::find((string) ($entry['collection_id'] ?? ''));
            $manager = $entry['invited_by'] ?? null;
            $account = self::accountFor((string) ($entry['email'] ?? ''));
            $result = [
                'state' => self::expired($entry, $now) ? 'expired' : 'valid',
                'invitation' => $public,
                'collection' => $collection === null ? null : [
                    'id' => (string) ($collection['id'] ?? ''),
                    'name' => (string) ($collection['name'] ?? ''),
                ],
                'manager' => self::displayName($manager),
                'account' => $account === null ? ['exists' => false, 'verified' => false] : [
                    'exists' => true,
                    'verified' => self::verified($account, (string) ($entry['email'] ?? '')),
                ],
            ];

            return $result;
        }

        return $result;
    }

    /**
     * Accepte une invitation. Le jeton est consommé uniquement en cas de
     * succès ; en cas d'erreur, aucune donnée n'est modifiée.
     *
     * @param array<string, mixed>|null $account compte actuellement connecté
     * @return array{ok: bool, case: string, reason: string, error: string, user: array<string, mixed>|null, collection_id: string, collection: array<string, mixed>|null, already: bool}
     */
    public static function accept(string $raw, ?array $account, string $name = '', string $password = ''): array
    {
        $failure = static fn (string $reason, string $error, string $case = 'error'): array => [
            'ok' => false,
            'case' => $case,
            'reason' => $reason,
            'error' => $error,
            'user' => null,
            'collection_id' => '',
            'collection' => null,
            'already' => false,
        ];

        if (!self::plausible($raw)) {
            return $failure('invalid', 'Ce lien d\'invitation n\'est pas valide.');
        }

        $hash = self::hash($raw);
        $result = null;
        $abort = new RuntimeException('invitation-abort');
        $createdUserId = null;

        try {
            Store::invitations()->mutate(static function (array $data) use ($failure, $hash, $account, $name, $password, $abort, &$result, &$createdUserId): array {
                $now = time();
                $entries = self::entries($data);
                $index = null;
                $entry = null;
                foreach ($entries as $i => $candidate) {
                    if (($candidate['status'] ?? null) === self::PENDING
                        && is_string($candidate['token_hash'] ?? null)
                        && hash_equals($candidate['token_hash'], $hash)
                    ) {
                        $index = $i;
                        $entry = $candidate;
                        break;
                    }
                }
                if ($entry === null || $index === null) {
                    $result = [
                        'ok' => false,
                        'case' => 'error',
                        'reason' => 'invalid',
                        'error' => 'Ce lien d\'invitation n\'est pas valide ou a déjà été utilisé.',
                        'user' => null,
                        'collection_id' => '',
                        'collection' => null,
                        'already' => false,
                    ];
                    throw $abort;
                }
                if (self::expired($entry, $now)) {
                    $result = [
                        'ok' => false,
                        'case' => 'error',
                        'reason' => 'expired',
                        'error' => 'Cette invitation a expiré. Demandez un nouveau lien au gestionnaire de la collection.',
                        'user' => null,
                        'collection_id' => '',
                        'collection' => null,
                        'already' => false,
                    ];
                    throw $abort;
                }

                $collectionId = (string) ($entry['collection_id'] ?? '');
                $collection = Collections::find($collectionId);
                if ($collection === null) {
                    $result = [
                        'ok' => false,
                        'case' => 'error',
                        'reason' => 'collection',
                        'error' => 'La collection associée à cette invitation n\'existe plus.',
                        'user' => null,
                        'collection_id' => '',
                        'collection' => null,
                        'already' => false,
                    ];
                    throw $abort;
                }
                $email = Users::normalizeEmail((string) ($entry['email'] ?? ''));
                $inviterId = (string) ($entry['invited_by'] ?? '');
                $existing = self::accountFor($email);
                $acceptedUser = null;
                $already = false;

                if ($existing !== null) {
                    $userId = (string) $existing['id'];
                    if (($existing['active'] ?? false) !== true) {
                        $result = [
                            'ok' => false,
                            'case' => 'error',
                            'reason' => 'inactive',
                            'error' => 'Le compte associé à cette adresse est désactivé.',
                            'user' => null,
                            'collection_id' => '',
                            'collection' => null,
                            'already' => false,
                        ];
                        throw $abort;
                    }
                    if (!self::verified($existing, $email)) {
                        $result = [
                            'ok' => false,
                            'case' => 'error',
                            'reason' => 'unverified',
                            'error' => 'L\'adresse e-mail de ce compte n\'est pas encore vérifiée.',
                            'user' => null,
                            'collection_id' => '',
                            'collection' => null,
                            'already' => false,
                        ];
                        throw $abort;
                    }
                    if ($account === null) {
                        $result = [
                            'ok' => false,
                            'case' => 'existing',
                            'reason' => 'login_required',
                            'error' => 'Un compte existe déjà pour cette adresse e-mail. Connectez-vous avec ce compte pour accepter l\'invitation.',
                            'user' => null,
                            'collection_id' => '',
                            'collection' => null,
                            'already' => false,
                        ];
                        throw $abort;
                    }
                    if ((string) ($account['id'] ?? '') !== $userId || !self::sameAddress($account, $email)) {
                        $result = [
                            'ok' => false,
                            'case' => 'error',
                            'reason' => 'wrong_account',
                            'error' => 'Cette invitation a été envoyée à une autre adresse e-mail. Connectez-vous avec le compte destinataire.',
                            'user' => null,
                            'collection_id' => '',
                            'collection' => null,
                            'already' => false,
                        ];
                        throw $abort;
                    }
                    if (Permissions::roleFor($userId, $collectionId) !== null) {
                        $already = true;
                    } else {
                        Permissions::grant($userId, $collectionId, Permissions::READER, $inviterId !== '' ? $inviterId : $userId);
                    }
                    $acceptedUser = Users::find($userId) ?? $existing;
                    $usedCase = 'existing';
                } else {
                    $cleanName = Text::clean($name, 80);
                    if ($cleanName === null) {
                        $result = $failure('invalid_name', 'Indiquez votre nom.', 'created');
                        throw $abort;
                    }
                    try {
                        Auth::assertPassword($password, $email);
                    } catch (RuntimeException $e) {
                        $result = $failure('invalid_password', $e->getMessage(), 'created');
                        throw $abort;
                    }
                    try {
                        $created = Users::register($email, $cleanName, Users::MANAGER, password_hash($password, PASSWORD_DEFAULT), $email, true);
                    } catch (RuntimeException $e) {
                        $message = $e->getMessage();
                        if (str_contains($message, 'déjà utilisée') || str_contains($message, 'déjà utilisé')) {
                            $result = [
                                'ok' => false,
                                'case' => 'existing',
                                'reason' => 'login_required',
                                'error' => 'Un compte existe déjà pour cette adresse e-mail. Connectez-vous avec ce compte pour accepter l\'invitation.',
                                'user' => null,
                                'collection_id' => '',
                                'collection' => null,
                                'already' => false,
                            ];
                        } else {
                            $result = $failure('create_failed', $message, 'created');
                        }
                        throw $abort;
                    }
                    $createdUserId = (string) $created['id'];
                    Permissions::grant($createdUserId, $collectionId, Permissions::READER, $inviterId !== '' ? $inviterId : $createdUserId);
                    $createdUserId = null;
                    $acceptedUser = $created;
                    $usedCase = 'created';
                }

                $entry['status'] = self::ACCEPTED;
                $entry['token_hash'] = null;
                $entry['accepted_at'] = Text::nowIso();
                $entry['accepted_by'] = (string) ($acceptedUser['id'] ?? '');
                $entries[$index] = $entry;

                $data['version'] = 1;
                $data['invitations'] = self::pruned($entries, $now);
                $data['updated_at'] = Text::nowIso();
                $result = [
                    'ok' => true,
                    'case' => $usedCase,
                    'reason' => 'accepted',
                    'error' => '',
                    'user' => $acceptedUser,
                    'collection_id' => $collectionId,
                    'collection' => $collection,
                    'already' => $already,
                ];

                return $data;
            });
        } catch (RuntimeException $e) {
            if ($createdUserId !== null) {
                try {
                    Users::delete($createdUserId);
                } catch (RuntimeException) {
                    // Compensation au mieux : l'invitation reste en attente.
                }
            }
            if ($e !== $abort) {
                throw $e;
            }
        }

        return is_array($result)
            ? $result
            : $failure('invalid', 'Ce lien d\'invitation n\'est pas valide.');
    }

    /** Supprime les invitations traitées anciennes et les invitations expirées oubliées. */
    public static function purge(): int
    {
        $removed = 0;
        Store::invitations()->mutate(static function (array $data) use (&$removed): array {
            $entries = self::entries($data);
            $kept = self::pruned($entries, time(), $removed);
            if ($removed > 0) {
                $data['version'] = 1;
                $data['invitations'] = $kept;
                $data['updated_at'] = Text::nowIso();
            }

            return $data;
        });

        return $removed;
    }

    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
    }

    private static function plausible(string $raw): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{20,200}$/', $raw) === 1;
    }

    private static function assertManager(string $collectionId, string $userId): void
    {
        if (Collections::find($collectionId) === null) {
            throw new RuntimeException('Collection inconnue.');
        }
        if (Permissions::roleFor($userId, $collectionId) !== Permissions::MANAGER) {
            throw new RuntimeException('Action réservée au gestionnaire de la collection.');
        }
    }

    /** @return array<string, mixed>|null compte dont l'adresse correspond (e-mail ou ancien identifiant e-mail) */
    private static function accountFor(string $email): ?array
    {
        $byEmail = Users::byEmail($email);
        if ($byEmail !== null) {
            return $byEmail;
        }
        $byLogin = Users::byLogin($email);
        if ($byLogin !== null && Users::normalizeLogin((string) ($byLogin['login'] ?? '')) === $email) {
            return $byLogin;
        }

        return null;
    }

    /** @param array<string, mixed> $account */
    private static function verified(array $account, string $email): bool
    {
        if (($account['email_verified_at'] ?? null) !== null) {
            return true;
        }
        // Comptes historiques dont l'identifiant est déjà l'adresse e-mail.
        return Users::normalizeLogin((string) ($account['login'] ?? '')) === Users::normalizeEmail($email);
    }

    /** @param array<string, mixed> $account */
    private static function sameAddress(array $account, string $email): bool
    {
        return Users::normalizeEmail((string) ($account['email'] ?? '')) === $email
            || Users::normalizeLogin((string) ($account['login'] ?? '')) === $email;
    }

    private static function displayName(mixed $userId): string
    {
        if (!is_string($userId) || $userId === '') {
            return '';
        }
        $user = Users::find($userId);

        return $user === null ? '' : (string) ($user['display_name'] ?? $user['login'] ?? '');
    }

    /**
     * @param array<string, mixed>|null $invitation
     * @return array{case: string, renewed: bool, existing: bool, invitation: array<string, mixed>|null, token: string|null, email: string, name: string, message: string}
     */
    private static function outcome(string $case, bool $renewed, bool $existing, ?array $invitation, ?string $token, string $email, string $name, string $message): array
    {
        return [
            'case' => $case,
            'renewed' => $renewed,
            'existing' => $existing,
            'invitation' => $invitation,
            'token' => $token,
            'email' => $email,
            'name' => $name,
            'message' => $message,
        ];
    }

    /** @param array<string, mixed> $entry */
    private static function expired(array $entry, int $now): bool
    {
        $expires = is_string($entry['expires_at'] ?? null) ? strtotime($entry['expires_at']) : false;

        return $expires === false || $expires <= $now;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function publicEntry(array $entry, int $now): array
    {
        $status = (string) ($entry['status'] ?? self::PENDING);
        if ($status === self::PENDING && self::expired($entry, $now)) {
            $status = 'expired';
        }

        return [
            'id' => (string) ($entry['id'] ?? ''),
            'collection_id' => (string) ($entry['collection_id'] ?? ''),
            'email' => (string) ($entry['email'] ?? ''),
            'name' => (string) ($entry['name'] ?? ''),
            'status' => $status,
            'created_at' => $entry['created_at'] ?? null,
            'expires_at' => $entry['expires_at'] ?? null,
            'last_sent_at' => $entry['last_sent_at'] ?? null,
            'accepted_at' => $entry['accepted_at'] ?? null,
            'cancelled_at' => $entry['cancelled_at'] ?? null,
        ];
    }

    /**
     * Retire les invitations traitées depuis plus de 7 jours et les invitations
     * expirées depuis plus de 30 jours.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private static function pruned(array $entries, int $now, ?int &$removed = null): array
    {
        $kept = [];
        foreach ($entries as $entry) {
            $status = (string) ($entry['status'] ?? self::PENDING);
            if ($status === self::PENDING) {
                $expires = is_string($entry['expires_at'] ?? null) ? strtotime($entry['expires_at']) : false;
                if ($expires === false || $expires < $now - 30 * 86400) {
                    if ($expires !== false) {
                        $removed = (int) $removed + 1;
                    }
                    continue;
                }
                $kept[] = $entry;
                continue;
            }
            $at = $entry['accepted_at'] ?? $entry['cancelled_at'] ?? null;
            $timestamp = is_string($at) ? strtotime($at) : false;
            if ($timestamp === false || $timestamp < $now - 7 * 86400) {
                $removed = (int) $removed + 1;
                continue;
            }
            $kept[] = $entry;
        }

        return $kept;
    }

    /** @param array<string, mixed> $data @return list<array<string, mixed>> */
    private static function entries(array $data): array
    {
        $entries = $data['invitations'] ?? [];
        if (!is_array($entries)) {
            return [];
        }

        return array_values(array_filter($entries, 'is_array'));
    }
}
