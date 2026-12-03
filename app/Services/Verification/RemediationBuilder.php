<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Domain\Approval\VerificationStage;
use App\Models\Verification;
use Illuminate\Support\Facades\Lang;

/**
 * Builds the « Synthèse & remédiation » items for one verification: one item
 * per CAUSE, not per check. The stored record (checks, invoice findings, risk
 * rules) stays untouched; this is presentation only.
 *
 * Several sources often report the same fact. A NIU missing from the DGI file
 * fails the existence check, leaves the status check without data and fires
 * rule R2. Those three become one item « NIU introuvable », and the absorbed
 * sources are listed on the item so the audit trail stays visible. A source is
 * only absorbed when it states the same fact as the item that absorbs it.
 *
 * Every item carries two actions: `action` for our accounts-payable team, and
 * `vendor_action` (or null) worded for the vendor. The vendor notice only uses
 * items that have a vendor action, so internal wording never reaches the vendor.
 */
final class RemediationBuilder
{
    /** Display order of the families: identity first, then certificate, invoice, other risks. */
    public const FAMILIES = ['niu', 'acf', 'invoice', 'risk'];

    /** Which family a risk rule belongs to when it is shown on its own. */
    private const RULE_FAMILY = [
        'R1' => 'niu', 'R2' => 'niu', 'R3' => 'niu', 'R4' => 'niu', 'R6' => 'niu', 'R7' => 'niu',
        'R5' => 'invoice',
        'R9' => 'risk', 'R10' => 'acf', 'R11' => 'risk',
    ];

    /** Rules that state the same fact as a cause item, and are folded into it. */
    private const RULE_CAUSE = [
        'R1' => ['niu_invalid'],
        'R2' => ['niu_not_found'],
        'R3' => ['niu_suspended', 'niu_revoked'],
        'R4' => ['niu_off_file'],
        'R10' => ['acf_missing', 'acf_expired', 'acf_expiring', 'acf_not_authentic'],
    ];

    /** Invoice findings about the buyer (us). */
    private const BUYER_KEYS = ['client_niu_match', 'client_identity_match', 'client_address_match'];

    /** Invoice findings about amounts and VAT. */
    private const AMOUNT_KEYS = ['vat_calc', 'ttc_calc', 'vat_rate'];

    /** @var array<int, array<string, mixed>> */
    private array $items = [];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function build(Verification $verification): array
    {
        $this->items = [];

        $checks = [];
        foreach ($verification->checks ?? [] as $check) {
            if (isset($check['key'])) {
                $checks[(string) $check['key']] = $check;
            }
        }

        $niu = (string) ($verification->niu ?? $verification->raw_input ?? '');
        $niu = $niu !== '' ? $niu : '—';
        $settlement = $verification->stage === VerificationStage::Settlement;

        $handled = $this->niuItems($checks, $niu);
        $handled = array_merge($handled, $this->acfItems($checks, $settlement));

        // Checks the grouping above did not cover (legacy records without a
        // state code, or an unexpected state) are still shown, one each.
        foreach ($checks as $key => $check) {
            if (in_array($key, $handled, true) || $this->passed($check) === true) {
                continue;
            }
            $this->push([
                'family' => str_starts_with($key, 'niu') ? 'niu' : 'acf',
                'cause' => 'check_'.$key,
                'label' => (string) ($check['label'] ?? ''),
                'article' => (string) ($check['article'] ?? ''),
                'detail' => (string) ($check['detail'] ?? ''),
                'action' => (string) __($this->passed($check) === null ? 'app.remediation.check_not_performed' : 'app.remediation.check'),
                'vendor_action' => null,
                'severity' => $this->passed($check) === null ? 'warning' : 'danger',
                'sources' => [],
            ]);
        }

        $this->invoiceItems($verification->invoice_checks ?? []);
        $this->ruleItems($verification->triggered_rules ?? []);

        return $this->sorted();
    }

    /**
     * NIU family: existence and status checks.
     *
     * @param  array<string, array<string, mixed>>  $checks
     * @return array<int, string> the check keys this family covered
     */
    private function niuItems(array $checks, string $niu): array
    {
        $existence = $checks['niu_existence'] ?? null;
        $status = $checks['niu_status'] ?? null;
        $handled = [];

        $existenceState = $this->failedState($existence);
        $statusState = $this->failedState($status);

        if (in_array($existenceState, ['invalid', 'absent'], true)) {
            $sources = [$existence];
            $handled[] = 'niu_existence';
            // Without a register entry the status check has nothing to read:
            // its "unknown" is the same fact, not a second problem.
            if ($statusState === 'unknown') {
                $sources[] = $status;
                $handled[] = 'niu_status';
            }
            $this->pushCause($existenceState === 'invalid' ? 'niu_invalid' : 'niu_not_found', 'niu', $sources, ['niu' => $niu]);
        }

        if (! in_array('niu_status', $handled, true) && $statusState !== null) {
            $cause = match ($statusState) {
                'suspended' => 'niu_suspended',
                'revoked' => 'niu_revoked',
                'off_file' => 'niu_off_file',
                'unknown' => 'niu_status_unknown',
                default => null,
            };
            if ($cause !== null) {
                $this->pushCause($cause, 'niu', [$status], ['niu' => $niu]);
                $handled[] = 'niu_status';
            }
        }

        return $handled;
    }

    /**
     * ACF family: authenticity and validity checks read the same certificate.
     *
     * @param  array<string, array<string, mixed>>  $checks
     * @return array<int, string>
     */
    private function acfItems(array $checks, bool $settlement): array
    {
        $authenticity = $checks['document_authenticity'] ?? null;
        $validity = $checks['acf_validity'] ?? null;
        $handled = [];

        $authState = $this->failedState($authenticity);
        $validityState = $this->failedState($validity);

        // No certificate: one item, whatever the two checks say about it.
        if ($authState === 'absent' || $validityState === 'absent') {
            $sources = [];
            foreach (['document_authenticity' => [$authenticity, $authState], 'acf_validity' => [$validity, $validityState]] as $key => [$check, $state]) {
                if ($state === 'absent') {
                    $sources[] = $check;
                    $handled[] = $key;
                }
            }
            $this->pushCause('acf_missing', 'acf', $sources, [], $settlement);
        }

        if ($authState === 'not_authentic') {
            $sources = [$authenticity];
            $handled[] = 'document_authenticity';
            if ($validityState === 'not_authentic') {
                $sources[] = $validity;
                $handled[] = 'acf_validity';
            }
            $this->pushCause('acf_not_authentic', 'acf', $sources);
        } elseif ($authState === 'unconfirmed') {
            $this->pushCause('acf_unconfirmed', 'acf', [$authenticity]);
            $handled[] = 'document_authenticity';
        }

        if (! in_array('acf_validity', $handled, true)) {
            $cause = match ($validityState) {
                'expired' => 'acf_expired',
                'expiring' => 'acf_expiring',
                'not_authentic' => 'acf_not_authentic',
                default => null,
            };
            if ($cause !== null) {
                $this->pushCause($cause, 'acf', [$validity]);
                $handled[] = 'acf_validity';
            }
        }

        return $handled;
    }

    /**
     * Failed CGI art. 150 findings. Each amount error is its own item, with its
     * figures. Missing mentions are one item listing them all, and the buyer
     * differences (NIU, name, address) are one item: each group has a single
     * correction to ask for, so one request covers it.
     *
     * @param  array<int, mixed>  $findings
     */
    private function invoiceItems(array $findings): void
    {
        $mentions = [];
        $buyer = [];

        foreach ($findings as $finding) {
            if (! is_array($finding) || ($finding['passed'] ?? true) !== false) {
                continue;
            }

            $key = (string) ($finding['key'] ?? '');
            $label = (string) ($finding['label'] ?? '');
            $group = match (true) {
                in_array($key, self::AMOUNT_KEYS, true) => $key,
                in_array($key, self::BUYER_KEYS, true) => 'buyer',
                $key === 'niu_match' => 'supplier_niu',
                default => 'mention',
            };

            if ($group === 'mention') {
                $mentions[] = $label;

                continue;
            }

            $detail = filled($finding['detail'] ?? null)
                ? (string) $finding['detail']
                : (string) __('app.conformity.narr.absent', ['mention' => $label]);

            if ($group === 'buyer') {
                $field = "app.remediation.cause.buyer_mismatch.fields.{$key}";
                $buyer[] = [
                    'label' => Lang::has($field) ? (string) __($field) : $label,
                    'source' => $label,
                    'detail' => $detail,
                    'invoice' => is_string($finding['invoice_value'] ?? null) ? $finding['invoice_value'] : null,
                    'expected' => is_string($finding['expected_value'] ?? null) ? $finding['expected_value'] : null,
                ];

                continue;
            }

            $this->push([
                'family' => 'invoice',
                'cause' => 'invoice_'.$key,
                'label' => $label,
                'article' => 'CGI art. 150',
                'detail' => $detail,
                'action' => (string) __("app.remediation.invoice.{$group}.action", ['mention' => $label]),
                'vendor_action' => (string) __("app.remediation.invoice.{$group}.vendor", ['mention' => $label]),
                'severity' => 'danger',
                'sources' => [],
            ]);
        }

        if ($mentions !== []) {
            // The quotes around the placeholder in the strings close the first and last name.
            $list = implode((string) __('app.remediation.cause.mentions_missing.separator'), $mentions);
            $this->push([
                'family' => 'invoice',
                'cause' => 'invoice_mentions',
                'label' => (string) __(count($mentions) > 1 ? 'app.remediation.cause.mentions_missing.label_many' : 'app.remediation.cause.mentions_missing.label'),
                'article' => 'CGI art. 150',
                'detail' => (string) __('app.conformity.narr.absent', ['mention' => $list]),
                'action' => (string) __('app.remediation.invoice.mention.action', ['mention' => $list]),
                'vendor_action' => (string) __('app.remediation.invoice.mention.vendor', ['mention' => $list]),
                'severity' => 'danger',
                'sources' => count($mentions) > 1 ? $mentions : [],
            ]);
        }

        if ($buyer !== []) {
            $this->push([
                'family' => 'invoice',
                'cause' => 'invoice_buyer',
                'label' => (string) __('app.remediation.cause.buyer_mismatch.label'),
                'article' => 'CGI art. 150',
                'detail' => implode(' ', array_map(
                    fn (array $b): string => $this->buyerLine($b),
                    $buyer,
                )),
                'action' => (string) __('app.remediation.invoice.buyer.action'),
                'vendor_action' => (string) __('app.remediation.invoice.buyer.vendor'),
                'severity' => 'danger',
                'sources' => array_column($buyer, 'source'),
            ]);
        }
    }

    /**
     * One line of the buyer item: « NIU : facture « X », attendu « Y ». » Records
     * saved before the values were stored fall back to the finding's own text.
     *
     * @param  array{label: string, detail: string, invoice: ?string, expected: ?string}  $b
     */
    private function buyerLine(array $b): string
    {
        $base = 'app.remediation.cause.buyer_mismatch';

        if ($b['expected'] === null) {
            return (string) __("{$base}.line", ['label' => $b['label'], 'detail' => $b['detail']]);
        }

        return $b['invoice'] === null
            ? (string) __("{$base}.line_missing", ['label' => $b['label'], 'expected' => $b['expected']])
            : (string) __("{$base}.line_values", ['label' => $b['label'], 'invoice' => $b['invoice'], 'expected' => $b['expected']]);
    }

    /**
     * Risk rules. A rule that states the same fact as an item already shown is
     * folded into it; the others get their own item with a specific action.
     *
     * @param  array<int, mixed>  $rules
     */
    private function ruleItems(array $rules): void
    {
        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $code = (string) ($rule['code'] ?? '');
            $title = (string) ($rule['title'] ?? '');

            foreach (self::RULE_CAUSE[$code] ?? [] as $cause) {
                foreach ($this->items as $i => $item) {
                    if ($item['cause'] === $cause) {
                        $this->items[$i]['sources'][] = $title;

                        continue 3;
                    }
                }
            }

            $slug = strtolower($code);
            $hasOwn = $slug !== '' && Lang::has("app.remediation.rule_action.{$slug}");
            $vendorKey = "app.remediation.rule_vendor.{$slug}";

            $this->push([
                'family' => self::RULE_FAMILY[$code] ?? 'risk',
                'cause' => 'rule_'.$slug,
                'label' => $title,
                'article' => (string) ($rule['article'] ?? ''),
                'detail' => (string) ($rule['message'] ?? ''),
                'action' => (string) __($hasOwn ? "app.remediation.rule_action.{$slug}" : 'app.remediation.rule'),
                'vendor_action' => $hasOwn && Lang::has($vendorKey) ? (string) __($vendorKey) : null,
                'severity' => ($rule['severity'] ?? null) === 'blocking' ? 'danger' : 'warning',
                'sources' => [],
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>|null>  $sources  the checks this item stands for
     * @param  array<string, string>  $replace
     */
    private function pushCause(string $cause, string $family, array $sources, array $replace = [], bool $settlement = false): void
    {
        $sources = array_values(array_filter($sources));
        $base = "app.remediation.cause.{$cause}";
        $variant = $settlement && Lang::has("{$base}.motif_settlement") ? '_settlement' : '';

        // A check that could not run (null) is a warning; any real failure is blocking.
        $severity = 'warning';
        foreach ($sources as $source) {
            if ($this->passed($source) === false) {
                $severity = 'danger';
            }
        }

        $this->push([
            'family' => $family,
            'cause' => $cause,
            'label' => (string) __("{$base}.label"),
            'article' => (string) ($sources[0]['article'] ?? ''),
            'detail' => (string) __("{$base}.motif{$variant}", $replace),
            'action' => (string) __(Lang::has("{$base}.action{$variant}") ? "{$base}.action{$variant}" : "{$base}.action", $replace),
            'vendor_action' => Lang::has("{$base}.vendor") ? (string) __("{$base}.vendor", $replace) : null,
            'severity' => $severity,
            // Every check behind this item; the view lists them once there are two or more.
            'sources' => array_map(fn (array $s): string => (string) ($s['label'] ?? ''), $sources),
        ]);
    }

    /** @param  array<string, mixed>  $item */
    private function push(array $item): void
    {
        $this->items[] = $item;
    }

    /**
     * The failing state of a check, or null when it passed / is missing.
     *
     * @param  array<string, mixed>|null  $check
     */
    private function failedState(?array $check): ?string
    {
        if ($check === null || $this->passed($check) === true) {
            return null;
        }

        return is_string($check['state'] ?? null) ? $check['state'] : null;
    }

    /**
     * True, false, or null (not performed). A stored null must stay null.
     *
     * @param  array<string, mixed>  $check
     */
    private function passed(array $check): ?bool
    {
        return array_key_exists('passed', $check) ? $check['passed'] : true;
    }

    /**
     * Family order, then blocking before warning; stable within a group.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sorted(): array
    {
        $order = array_flip(self::FAMILIES);
        $indexed = [];
        foreach ($this->items as $i => $item) {
            $indexed[] = [$order[$item['family']] ?? 99, $item['severity'] === 'danger' ? 0 : 1, $i, $item];
        }
        usort($indexed, fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return array_map(fn (array $row): array => $row[3], $indexed);
    }
}
