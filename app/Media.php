<?php

declare(strict_types=1);

namespace Vinyle;

/** Dépôt et diffusion des images: original, copie de consultation, vignette. */
final class Media
{
    /** Extensions autorisées pour l'original conservé (retraitement ultérieur). */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private const MIMES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    /**
     * Enregistre une photo importée : original + copie de consultation + vignette.
     *
     * @param array{tmp_name?: string, error?: int, size?: int, name?: string} $file
     * @return array{original: string, cover: string, thumb: string, width: int, height: int, bytes: int}
     */
    public static function save(array $file): array
    {
        $checked = Images::validateUpload($file);
        $mime = $checked['mime'];
        $extension = self::EXTENSIONS[$mime] ?? 'jpg';
        $base = Text::uuid();

        $original = $base . '.' . $extension;
        $originalPath = Context::path('media', 'originals') . '/' . $original;
        if (!move_uploaded_file($checked['path'], $originalPath)) {
            throw new \RuntimeException('Enregistrement de la photo impossible.');
        }
        @chmod($originalPath, 0o644);

        $coverName = $base . '.jpg';

        try {
            Images::cover($originalPath, Context::path('media', 'covers') . '/' . $coverName);
            $thumbExtension = Images::thumbnail($originalPath, Context::path('media', 'thumbs') . '/' . $base);
        } catch (\Throwable $error) {
            @unlink($originalPath);
            throw $error;
        }
        $thumbName = $base . '.' . $thumbExtension;

        return [
            'original' => $original,
            'cover' => $coverName,
            'thumb' => $thumbName,
            'width' => $checked['width'],
            'height' => $checked['height'],
            'bytes' => (int) filesize($originalPath),
        ];
    }

    /** Supprime les fichiers d'un album (silencieux si absents). */
    public static function remove(?string $original, ?string $cover, ?string $thumb): void
    {
        $map = ['originals' => $original, 'covers' => $cover, 'thumbs' => $thumb];
        foreach ($map as $kind => $name) {
            if (!is_string($name) || $name === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
                continue;
            }
            $path = Context::path('media', $kind) . '/' . $name;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /** Nom de fichier média sûr (jamais un chemin, jamais caché). */
    public static function validName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) === 1
            && !str_contains($name, '..')
            && strlen($name) <= 120;
    }

    public static function path(string $kind, string $name): ?string
    {
        if (!in_array($kind, ['originals', 'covers', 'thumbs'], true)) {
            return null;
        }
        if (!self::validName($name)) {
            return null;
        }
        $path = Context::path('media', $kind) . '/' . $name;

        return is_file($path) ? $path : null;
    }

    /** Diffusion avec cache long: le nom de fichier est un UUID immuable. */
    public static function stream(string $kind, string $name): never
    {
        $path = self::path($kind, $name);
        if ($path === null) {
            Response::error('Image introuvable.', 404);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = self::MIMES[$extension] ?? 'application/octet-stream';
        $etag = '"' . md5($path . '|' . filemtime($path) . '|' . filesize($path)) . '"';

        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=31536000, immutable');
        header('Vary: Cookie');
        header('X-Content-Type-Options: nosniff');
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) filemtime($path)) . ' GMT');

        $ifNoneMatch = Request::header('If-None-Match');
        if ($ifNoneMatch !== null && trim($ifNoneMatch) === $etag) {
            http_response_code(304);
            exit;
        }

        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}
