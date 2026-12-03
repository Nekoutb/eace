<?php

declare(strict_types=1);

namespace App\Services\Packet;

use App\Domain\Packet\PageClassifier;

/** No-network classifier: the page stays unsorted and the user picks its type. */
final class FakePageClassifier implements PageClassifier
{
    public function classify(string $bytes, string $mediaType): array
    {
        return ['type' => 'unknown', 'niu' => null];
    }
}
