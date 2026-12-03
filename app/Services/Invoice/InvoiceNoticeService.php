<?php

declare(strict_types=1);

namespace App\Services\Invoice;

/**
 * Drafts a ready-to-send notice to the vendor — accepting the invoice, or
 * rejecting it with the list of discrepancies to correct. Pure text generation:
 * the user reviews and sends it themselves (the app never sends email).
 */
final class InvoiceNoticeService
{
    /**
     * @param  array<int, array<string, mixed>>  $discrepancies  each with label + detail
     * @return array{subject: string, body: string}
     */
    public function draft(bool $accepted, ?string $supplierName, ?string $buyerName, array $discrepancies): array
    {
        $supplier = $this->filled($supplierName) ? (string) $supplierName : (string) __('app.notice.the_vendor');
        $buyer = $this->filled($buyerName) ? (string) $buyerName : (string) __('app.notice.our_company');

        if ($accepted) {
            return [
                'subject' => (string) __('app.notice.accept_subject'),
                'body' => (string) __('app.notice.accept_body', ['supplier' => $supplier, 'buyer' => $buyer]),
            ];
        }

        // Only items addressed to the vendor. An item from the remediation
        // builder with no vendor action (vendor_action === null) is internal and
        // must never reach the vendor. Plain items without that key still pass.
        $issues = collect($discrepancies)
            ->reject(fn (array $d): bool => array_key_exists('vendor_action', $d) && blank($d['vendor_action']))
            ->map(function (array $d): string {
                $label = (string) ($d['label'] ?? '');
                $detail = (string) ($d['detail'] ?? '');
                $line = $detail !== ''
                    ? (string) __('app.notice.issue_line', ['label' => $label, 'detail' => $detail])
                    : "• {$label}";

                return filled($d['vendor_action'] ?? null)
                    ? $line."\n".(string) __('app.notice.issue_request', ['request' => (string) $d['vendor_action']])
                    : $line;
            })
            ->implode("\n\n");

        return [
            'subject' => (string) __('app.notice.reject_subject'),
            'body' => (string) __('app.notice.reject_body', [
                'supplier' => $supplier,
                'buyer' => $buyer,
                'issues' => $issues !== '' ? $issues : (string) __('app.notice.no_issue_line'),
            ]),
        ];
    }

    private function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
