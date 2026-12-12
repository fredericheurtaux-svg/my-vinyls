<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;

/**
 * Traitement des images avec GD.
 *
 * Imagick n'étant pas disponible sur l'hébergement mutualisé, GD assure :
 * rotation EXIF, redimensionnement « inside » sans agrandissement, JPEG qualité
 * réglable, vignette carrée et copie de consultation.
 */
final class Images
{
    /** @return array{width: int, height: int, mime: string, bytes: int} */
    public static function inspect(string $path): array
    {
        $info = @getimagesize($path);
        if ($info === false) {
            throw new RuntimeException('Image illisible.');
        }
        [$width, $height] = $info;
        $mime = (string) ($info['mime'] ?? '');

        $orientation = self::orientation($path);
        if ($orientation >= 5) {
            [$width, $height] = [$height, $width];
        }

        return [
            'width' => (int) $width,
            'height' => (int) $height,
            'mime' => $mime,
            'bytes' => (int) (filesize($path) ?: 0),
        ];
    }

    /**
     * Contrôle d'un fichier reçu en upload : code d'erreur, taille réelle,
     * type MIME réel (pas celui annoncé par le navigateur) et nombre de pixels.
     *
     * @param array{tmp_name?: string, error?: int, size?: int, name?: string} $file
     * @return array{path: string, width: int, height: int, mime: string, bytes: int}
     */
    public static function validateUpload(array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(self::uploadErrorMessage($error));
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp) || !is_uploaded_file($tmp)) {
            throw new RuntimeException('Fichier reçu invalide.');
        }

        $maxBytes = (int) Config::get('upload.max_bytes', 12 * 1024 * 1024);
        if (filesize($tmp) > $maxBytes) {
            throw new RuntimeException(sprintf('Image trop lourde (max %s Mo).', round($maxBytes / 1048576)));
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        $allowed = (array) Config::get('upload.allowed_mime', []);
        if (!in_array($mime, $allowed, true)) {
            throw new RuntimeException('Format non accepté. Utilisez JPEG, PNG, WebP ou GIF.');
        }

        $inspection = self::inspect($tmp);
        $maxPixels = (int) Config::get('upload.max_pixels', 40_000_000);
        if ($inspection['width'] * $inspection['height'] > $maxPixels) {
            throw new RuntimeException('Image trop grande (définition excessive).');
        }

        self::assertMemory($inspection['width'], $inspection['height']);

        return ['path' => $tmp] + $inspection;
    }

    /**
     * Compresse une image selon un palier de résolution.
     *
     * @return array{main: string, width: int, height: int, bytes: int, mime: string}
     */
    public static function process(string $source, string $presetName): array
    {
        $preset = Presets::get($presetName);
        $image = self::load($source);
        $image = self::applyOrientation($image, self::orientation($source));

        $width = imagesx($image);
        $height = imagesy($image);
        $maxEdge = (int) $preset['maxEdge'];

        $scale = min($maxEdge / max(1, $width), $maxEdge / max(1, $height), 1.0);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        if ($targetWidth !== $width || $targetHeight !== $height) {
            $image = self::resample($image, $targetWidth, $targetHeight);
        }

        $binary = self::encode($image, 'image/jpeg', (int) $preset['quality']);

        return [
            'main' => $binary,
            'width' => imagesx($image),
            'height' => imagesy($image),
            'bytes' => strlen($binary),
            'mime' => 'image/jpeg',
        ];
    }

    /**
     * Vignette carrée (recadrage centré), WebP si l'extension est disponible.
     *
     * @return string extension réellement utilisée: "webp" ou "jpg"
     */
    public static function thumbnail(string $source, string $destination): string
    {
        $max = (int) Config::get('upload.thumb_px', 400);
        $quality = (int) Config::get('upload.thumb_quality', 78);

        $image = self::applyOrientation(self::load($source), self::orientation($source));
        $width = imagesx($image);
        $height = imagesy($image);
        $side = min($width, $height);

        $square = imagecreatetruecolor($max, $max);
        imagecopyresampled(
            $square,
            $image,
            0,
            0,
            intdiv($width - $side, 2),
            intdiv($height - $side, 2),
            $max,
            $max,
            $side,
            $side,
        );

        $formats = imagetypes();
        if (($formats & IMG_WEBP) === IMG_WEBP) {
            $binary = self::encode($square, 'image/webp', $quality);
            $extension = 'webp';
        } else {
            $binary = self::encode($square, 'image/jpeg', $quality);
            $extension = 'jpg';
        }

        self::persist($binary, $destination . '.' . $extension);

        return $extension;
    }

    /** Copie de consultation raisonnablement lourde pour l'affichage plein écran. */
    public static function cover(string $source, string $destination): void
    {
        $maxEdge = (int) Config::get('upload.cover_px', 1200);
        $quality = (int) Config::get('upload.cover_quality', 82);

        $image = self::applyOrientation(self::load($source), self::orientation($source));
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min($maxEdge / max(1, $width), $maxEdge / max(1, $height), 1.0);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        if ($targetWidth !== $width || $targetHeight !== $height) {
            $image = self::resample($image, $targetWidth, $targetHeight);
        }

        self::persist(self::encode($image, 'image/jpeg', $quality), $destination);
    }

    public static function persist(string $binary, string $destination): void
    {
        $dir = dirname($destination);
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Répertoire média inaccessible.');
        }
        if (file_put_contents($destination, $binary, LOCK_EX) === false) {
            throw new RuntimeException('Écriture de l\'image impossible.');
        }
        @chmod($destination, 0o644);
    }

    private static function load(string $source): \GdImage
    {
        $binary = file_get_contents($source);
        if ($binary === false) {
            throw new RuntimeException('Fichier image introuvable.');
        }
        $image = @imagecreatefromstring($binary);
        if ($image === false) {
            throw new RuntimeException('Décodage de l\'image impossible.');
        }

        return $image;
    }

    private static function resample(\GdImage $image, int $width, int $height): \GdImage
    {
        $target = imagecreatetruecolor($width, $height);
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled(
            $target,
            $image,
            0,
            0,
            0,
            0,
            $width,
            $height,
            imagesx($image),
            imagesy($image),
        );

        return $target;
    }

    private static function encode(\GdImage $image, string $mime, int $quality): string
    {
        ob_start();
        if ($mime === 'image/webp') {
            imagewebp($image, null, $quality);
        } else {
            imagejpeg($image, null, $quality);
        }
        $binary = (string) ob_get_clean();
        if ($binary === '') {
            throw new RuntimeException('Encodage de l\'image impossible.');
        }

        return $binary;
    }

    private static function orientation(string $path): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    private static function applyOrientation(\GdImage $image, int $orientation): \GdImage
    {
        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $image = imagerotate($image, 180, 0) ?: $image;
                break;
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);
                break;
            case 5:
                $image = imagerotate($image, -90, 0) ?: $image;
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 6:
                $image = imagerotate($image, -90, 0) ?: $image;
                break;
            case 7:
                $image = imagerotate($image, 90, 0) ?: $image;
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 8:
                $image = imagerotate($image, 90, 0) ?: $image;
                break;
        }

        return $image;
    }

    private static function assertMemory(int $width, int $height): void
    {
        $limit = self::memoryLimit();
        if ($limit <= 0) {
            return;
        }
        // GD décode en mémoire : ~4 octets par pixel, plus une marge pour la copie.
        $needed = $width * $height * 8;
        if (memory_get_usage(true) + $needed > $limit * 0.9) {
            throw new RuntimeException('Mémoire PHP insuffisante pour cette image.');
        }
    }

    private static function memoryLimit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;

        return match ($unit) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }

    private static function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Image trop lourde pour le serveur.',
            UPLOAD_ERR_PARTIAL => 'Envoi interrompu, réessayez.',
            UPLOAD_ERR_NO_FILE => 'Aucune image reçue.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Stockage temporaire indisponible.',
            UPLOAD_ERR_EXTENSION => 'Envoi bloqué par le serveur.',
            default => 'Envoi impossible.',
        };
    }
}
