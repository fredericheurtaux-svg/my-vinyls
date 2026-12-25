<?php

declare(strict_types=1);

namespace Vinyle;

use RuntimeException;
use ZipArchive;

/**
 * Lecture d'archives ZIP sans extraction en masse.
 *
 * Utilise ZipArchive lorsqu'il est disponible, sinon un lecteur minimal
 * (entrées stockées ou deflate, sans ZIP64) qui ne charge jamais tout
 * l'archive en mémoire.
 */
final class Unzip
{
    private ?ZipArchive $native = null;
    /** @var resource|null */
    private $handle = null;
    /** @var array<string, array{size: int, offset: int, method: int, compressed: int, flags: int}> */
    private array $index = [];
    private int $total = 0;

    public function __construct(string $path, int $maxEntries = 8000, int $maxTotal = 524288000)
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Archive introuvable.');
        }

        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) === true) {
                $this->native = $zip;
                $count = $zip->numFiles;
                if ($count > $maxEntries) {
                    $this->close();
                    throw new RuntimeException('Archive trop volumineuse (trop de fichiers).');
                }
                for ($i = 0; $i < $count; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!is_array($stat)) {
                        continue;
                    }
                    $name = (string) ($stat['name'] ?? '');
                    $size = (int) ($stat['size'] ?? 0);
                    $this->total += max(0, $size);
                    if ($this->total > $maxTotal) {
                        $this->close();
                        throw new RuntimeException('Archive trop volumineuse une fois décompressée.');
                    }
                    $this->index[$name] = [
                        'size' => $size,
                        'offset' => 0,
                        'method' => 0,
                        'compressed' => (int) ($stat['comp_size'] ?? 0),
                        'flags' => 0,
                    ];
                }

                return;
            }
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Archive illisible.');
        }
        $this->handle = $handle;
        $this->scan($path, $maxEntries, $maxTotal);
    }

    /** @return array<string, int> nom => taille décompressée */
    public function entries(): array
    {
        $out = [];
        foreach ($this->index as $name => $entry) {
            $out[$name] = $entry['size'];
        }

        return $out;
    }

    public function read(string $name): string
    {
        if (!isset($this->index[$name])) {
            throw new RuntimeException('Fichier absent de l’archive.');
        }

        if ($this->native !== null) {
            $stream = $this->native->getStream($name);
            if ($stream === false) {
                throw new RuntimeException('Lecture impossible : ' . $name);
            }
            $data = stream_get_contents($stream);
            fclose($stream);
            if ($data === false) {
                throw new RuntimeException('Lecture impossible : ' . $name);
            }

            return $data;
        }

        $entry = $this->index[$name];
        if (($entry['flags'] & 1) === 1) {
            throw new RuntimeException('Archive chiffrée non prise en charge.');
        }
        if (!is_resource($this->handle) || fseek($this->handle, $entry['offset']) !== 0) {
            throw new RuntimeException('Archive corrompue.');
        }
        $header = fread($this->handle, 30);
        if (!is_string($header) || strlen($header) < 30 || substr($header, 0, 4) !== "PK\x03\x04") {
            throw new RuntimeException('En-tête ZIP invalide.');
        }
        $parts = unpack('vnamelen/vextralen', substr($header, 26, 4));
        $start = $entry['offset'] + 30 + (int) ($parts['namelen'] ?? 0) + (int) ($parts['extralen'] ?? 0);
        if (fseek($this->handle, $start) !== 0) {
            throw new RuntimeException('Archive corrompue.');
        }
        $raw = $this->readBytes($entry['compressed']);
        if ($entry['method'] === 0) {
            return $raw;
        }
        if ($entry['method'] === 8) {
            $data = @gzinflate($raw);
            if ($data === false) {
                throw new RuntimeException('Décompression impossible : ' . $name);
            }

            return $data;
        }
        throw new RuntimeException('Compression ZIP non prise en charge.');
    }

    public function close(): void
    {
        if ($this->native !== null) {
            @$this->native->close();
            $this->native = null;
        }
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }

    private function scan(string $path, int $maxEntries, int $maxTotal): void
    {
        $size = filesize($path);
        if ($size === false || $size < 22) {
            throw new RuntimeException('Archive ZIP invalide.');
        }
        $tailLength = (int) min($size, 65557);
        if (fseek($this->handle, $size - $tailLength) !== 0) {
            throw new RuntimeException('Archive illisible.');
        }
        $tail = fread($this->handle, $tailLength);
        if (!is_string($tail)) {
            throw new RuntimeException('Archive illisible.');
        }
        $pos = strrpos($tail, "PK\x05\x06");
        if ($pos === false) {
            throw new RuntimeException('Archive ZIP invalide.');
        }
        $eocd = unpack('ventries/Vcdsize/Vcdoffset', substr($tail, $pos + 10, 10));
        $count = (int) ($eocd['entries'] ?? 0);
        $cdSize = (int) ($eocd['cdsize'] ?? 0);
        $cdOffset = (int) ($eocd['cdoffset'] ?? 0);
        if ($count === 0xFFFF || $cdOffset === 0xFFFFFFFF || $cdSize === 0xFFFFFFFF) {
            throw new RuntimeException('Archive ZIP64 non prise en charge.');
        }
        if ($count > $maxEntries) {
            throw new RuntimeException('Archive trop volumineuse (trop de fichiers).');
        }
        if ($cdSize > 64 * 1024 * 1024 || fseek($this->handle, $cdOffset) !== 0) {
            throw new RuntimeException('Archive ZIP invalide.');
        }
        $directory = fread($this->handle, $cdSize);
        if (!is_string($directory) || strlen($directory) !== $cdSize) {
            throw new RuntimeException('Archive ZIP invalide.');
        }

        $cursor = 0;
        for ($i = 0; $i < $count; $i++) {
            if (substr($directory, $cursor, 4) !== "PK\x01\x02") {
                throw new RuntimeException('Répertoire ZIP corrompu.');
            }
            $parts = unpack(
                'vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnamelen/vextralen/vcommentlen/vdisk/vintattr/Vextattr/Voffset',
                substr($directory, $cursor + 10, 36),
            );
            $flags = (int) (unpack('v', substr($directory, $cursor + 8, 2))[1] ?? 0);
            $nameLength = (int) ($parts['namelen'] ?? 0);
            $name = substr($directory, $cursor + 46, $nameLength);
            $cursor += 46 + $nameLength + (int) ($parts['extralen'] ?? 0) + (int) ($parts['commentlen'] ?? 0);
            $uncompressed = (int) ($parts['uncomp'] ?? 0);
            $this->total += max(0, $uncompressed);
            if ($this->total > $maxTotal) {
                $this->close();
                throw new RuntimeException('Archive trop volumineuse une fois décompressée.');
            }
            $this->index[(string) $name] = [
                'size' => $uncompressed,
                'offset' => (int) ($parts['offset'] ?? 0),
                'method' => (int) ($parts['method'] ?? 0),
                'compressed' => (int) ($parts['comp'] ?? 0),
                'flags' => $flags,
            ];
        }
    }

    private function readBytes(int $length): string
    {
        $out = '';
        while (strlen($out) < $length) {
            $chunk = fread($this->handle, min(65536, $length - strlen($out)));
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $out .= $chunk;
        }

        return $out;
    }
}
