<?php

declare(strict_types=1);

namespace App\Domain\Packet;

/**
 * Sorts one scanned page of a vendor packet (invoice, ACF or other) when the
 * page carries no text layer the browser could read. Used only as a hint: the
 * user confirms every page before anything is checked.
 */
interface PageClassifier
{
    /**
     * @return array{type: 'invoice'|'acf'|'other'|'unknown', niu: ?string}
     */
    public function classify(string $bytes, string $mediaType): array;
}
