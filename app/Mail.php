<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;
use Throwable;

/**
 * Envoi des e-mails transactionnels (invitations, vérification d'adresse,
 * réinitialisation de mot de passe).
 *
 * Transport SMTP via PHPMailer (compatible Infomaniak). Lorsque l'envoi réel
 * n'est pas configuré (hôte vide ou transport `null`), le message est
 * seulement conservé en mémoire : les tests et les environnements sans SMTP
 * restent fonctionnels sans jamais prétendre avoir expédié un e-mail.
 *
 * Aucun jeton, mot de passe ou clé n'est journalisé.
 */
final class Mail
{
    public const INVITATION = 'invitation';
    public const INVITATION_EXISTING = 'invitation_existing';
    public const VERIFY_EMAIL = 'verify_email';
    public const RESET_PASSWORD = 'reset_password';

    /** @var list<array<string, mixed>> */
    private static array $sent = [];

    private static ?string $lastError = null;

    /** @return array<string, mixed> */
    public static function config(): array
    {
        $config = Config::get('mail', []);

        return array_merge([
            'transport' => 'auto',
            'host' => '',
            'port' => 465,
            'secure' => 'ssl',
            'username' => '',
            'password' => '',
            'from' => ['address' => '', 'name' => ''],
            'reply_to' => '',
            'public_url' => '',
            'timeout' => 15,
        ], is_array($config) ? $config : []);
    }

    public static function fromAddress(): string
    {
        $config = self::config();
        $from = is_array($config['from'] ?? null) ? $config['from'] : [];
        $address = trim((string) ($from['address'] ?? ''));
        if ($address === '') {
            $address = trim((string) ($config['username'] ?? ''));
        }

        return $address;
    }

    public static function fromName(): string
    {
        $config = self::config();
        $from = is_array($config['from'] ?? null) ? $config['from'] : [];

        return self::header((string) ($from['name'] ?? ''));
    }

    /**
     * URL publique du site, base des liens envoyés par e-mail.
     */
    public static function publicUrl(): string
    {
        $url = trim((string) (self::config()['public_url'] ?? ''));
        if ($url !== '') {
            return rtrim($url, '/');
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host) !== 1) {
            return '';
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $base = rtrim((string) Config::get('app.base_path', ''), '/');

        return ($https ? 'https' : 'http') . '://' . $host . $base;
    }

    /** @param array<string, string> $query */
    public static function link(string $path, array $query = []): string
    {
        $url = self::publicUrl() . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }

    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /** @return list<array<string, mixed>> */
    public static function sent(): array
    {
        return self::$sent;
    }

    public static function clear(): void
    {
        self::$sent = [];
        self::$lastError = null;
    }

    /**
     * Envoie un e-mail transactionnel. Retourne `false` en cas d'échec SMTP
     * sans jamais révéler le détail technique à l'appelant.
     *
     * @param array<string, mixed> $vars
     */
    public static function send(string $to, string $name = '', string $template = self::INVITATION, array $vars = []): bool
    {
        $to = Users::normalizeEmail($to);
        if ($to === '' || !Users::validEmail($to)) {
            self::$lastError = 'destinataire invalide';

            return false;
        }
        self::$lastError = null;

        try {
            $message = self::render($template, $vars);
        } catch (RuntimeException) {
            self::$lastError = 'modèle inconnu';

            return false;
        }

        $record = [
            'to' => $to,
            'name' => self::header($name),
            'template' => $template,
            'subject' => $message['subject'],
            'text' => $message['text'],
            'html' => $message['html'],
            'at' => Text::nowIso(),
            'transport' => 'null',
        ];

        $config = self::config();
        $transport = (string) ($config['transport'] ?? 'auto');
        $host = trim((string) ($config['host'] ?? ''));
        $from = self::fromAddress();

        if ($transport === 'null' || ($transport === 'auto' && ($host === '' || $from === ''))) {
            self::$sent[] = $record;

            return true;
        }

        $record['transport'] = 'smtp';
        self::$sent[] = $record;

        try {
            self::smtp($config, $to, $record['name'], $message);
        } catch (Throwable $error) {
            self::$lastError = $error->getMessage();
            Log::error('Envoi SMTP impossible', ['modele' => $template, 'erreur' => self::header($error->getMessage())]);

            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $config
     * @param array{subject: string, text: string, html: string} $message
     */
    private static function smtp(array $config, string $to, string $name, array $message): void
    {
        $vendor = dirname(__DIR__) . '/vendor/phpmailer/';
        if (!is_file($vendor . 'PHPMailer.php')) {
            throw new RuntimeException('PHPMailer absent.');
        }
        require_once $vendor . 'Exception.php';
        require_once $vendor . 'PHPMailer.php';
        require_once $vendor . 'SMTP.php';

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->CharSet = 'UTF-8';
        $mail->Host = (string) $config['host'];
        $mail->Port = (int) ($config['port'] ?? 465);
        $secure = strtolower((string) ($config['secure'] ?? ''));
        if (in_array($secure, ['ssl', 'tls'], true)) {
            $mail->SMTPSecure = $secure;
        } else {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }
        $username = (string) ($config['username'] ?? '');
        if ($username !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $username;
            $mail->Password = (string) ($config['password'] ?? '');
        }
        $mail->Timeout = max(5, (int) ($config['timeout'] ?? 15));

        $mail->setFrom(self::fromAddress(), self::fromName());
        $reply = trim((string) ($config['reply_to'] ?? ''));
        if ($reply !== '' && Users::validEmail($reply)) {
            $mail->addReplyTo($reply, self::fromName());
        }
        $mail->addAddress($to, $name);
        $mail->isHTML(true);
        $mail->Subject = $message['subject'];
        $mail->Body = $message['html'];
        $mail->AltBody = $message['text'];
        $mail->send();
    }

    /**
     * Modèles français simples : texte + HTML sans image distante ni suivi.
     *
     * @param array<string, mixed> $vars
     * @return array{subject: string, text: string, html: string}
     */
    public static function render(string $template, array $vars = []): array
    {
        $app = (string) Config::get('app.name', 'Mes vinyles');
        $name = self::header((string) ($vars['name'] ?? ''));
        $greeting = $name !== '' ? 'Bonjour ' . $name . ',' : 'Bonjour,';
        $collection = self::header((string) ($vars['collection'] ?? ''));
        $manager = self::header((string) ($vars['manager'] ?? ''));
        $url = self::url((string) ($vars['url'] ?? ''));
        $hours = max(1, (int) ($vars['hours'] ?? 48));
        $minutes = max(1, (int) ($vars['minutes'] ?? 30));

        $subject = match ($template) {
            self::INVITATION => 'Invitation à consulter la collection « ' . $collection . ' »',
            self::INVITATION_EXISTING => 'Un accès à la collection « ' . $collection . ' » vous a été accordé',
            self::VERIFY_EMAIL => 'Confirmez votre adresse e-mail',
            self::RESET_PASSWORD => 'Réinitialisation de votre mot de passe',
            default => throw new RuntimeException('Modèle d\'e-mail inconnu.'),
        };

        $lines = match ($template) {
            self::INVITATION => [
                $greeting,
                '',
                $manager . ' vous invite à consulter sa collection de vinyles « ' . $collection . ' » en lecture seule.',
                '',
                'Pour accepter cette invitation, confirmez votre nom et choisissez votre mot de passe :',
                $url,
                '',
                'Ce lien est personnel et valable ' . $hours . ' heures.',
                'Une fois le compte créé, vous pourrez consulter la collection à tout moment avec votre adresse e-mail.',
            ],
            self::INVITATION_EXISTING => [
                $greeting,
                '',
                $manager . ' vous a accordé un accès en lecture seule à la collection « ' . $collection . ' ».',
                '',
                'Connectez-vous avec votre compte habituel pour accepter cet accès :',
                $url,
                '',
                'Ce lien est valable ' . $hours . ' heures. Votre mot de passe et vos autres accès ne sont pas modifiés.',
                'Si vous n\'êtes pas à l\'origine de cette demande, ignorez simplement ce message.',
            ],
            self::VERIFY_EMAIL => [
                $greeting,
                '',
                'Confirmez votre adresse e-mail pour ce compte :',
                $url,
                '',
                'Ce lien est valable ' . $hours . ' heures.',
                'Sans confirmation, vous ne pourrez pas recevoir d\'invitation ni réinitialiser votre mot de passe.',
            ],
            self::RESET_PASSWORD => [
                $greeting,
                '',
                'Une réinitialisation de votre mot de passe a été demandée pour votre compte.',
                '',
                'Choisissez un nouveau mot de passe :',
                $url,
                '',
                'Ce lien est valable ' . $minutes . ' minutes et ne peut être utilisé qu\'une seule fois.',
                'Toutes vos sessions en cours seront déconnectées.',
                'Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message : votre mot de passe reste inchangé.',
            ],
            default => throw new RuntimeException('Modèle d\'e-mail inconnu.'),
        };

        $text = implode("\n", $lines);
        if ($template !== self::INVITATION && $template !== self::INVITATION_EXISTING && $template !== self::VERIFY_EMAIL && $template !== self::RESET_PASSWORD) {
            throw new RuntimeException('Modèle d\'e-mail inconnu.');
        }

        $paragraphs = [];
        $cta = '';
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            if ($url !== '' && $line === $url) {
                $cta = '<p style="margin:20px 0"><a href="' . self::escape($url)
                    . '" style="display:inline-block;padding:12px 18px;background:#1d1d1f;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:600">Continuer</a></p>'
                    . '<p style="margin:0;color:#6b7280;font-size:13px;word-break:break-all">' . self::escape($url) . '</p>';
                continue;
            }
            $paragraphs[] = '<p style="margin:0 0 12px">' . self::escape($line) . '</p>';
        }

        $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>' . self::escape($subject) . '</title></head>'
            . '<body style="margin:0;padding:24px;background:#f5f5f7;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1d1d1f;line-height:1.5">'
            . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;padding:28px">'
            . '<p style="margin:0 0 20px;font-weight:700;font-size:18px">' . self::escape($app) . '</p>'
            . implode('', $paragraphs)
            . $cta
            . '</div></body></html>';

        return [
            'subject' => self::header($subject),
            'text' => $text . "\n",
            'html' => $html,
        ];
    }

    private static function url(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^https?://[^\s"\'<>]+$#i', $url) !== 1) {
            return '';
        }

        return $url;
    }

    private static function header(string $value): string
    {
        return trim(preg_replace('/[\r\n\t]+/', ' ', $value) ?? '');
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
