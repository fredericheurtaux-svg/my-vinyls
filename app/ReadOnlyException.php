<?php

declare(strict_types=1);

namespace Vinyle;

/** Opération d'écriture refusée à un lecteur: traduite en 403 par le contrôleur frontal. */
final class ReadOnlyException extends \RuntimeException
{
}
