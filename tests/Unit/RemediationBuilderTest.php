<?php

declare(strict_types=1);

use App\Domain\Approval\VerificationStage;
use App\Models\Verification;
use App\Services\Invoice\InvoiceNoticeService;
use App\Services\Verification\RemediationBuilder;

/**
 * The TECHNIVOLT demo case: fictional vendor (NIU not in the register), no ACF,
 * one VAT calculation error. It used to produce eight rows; it must now show
 * one item per cause.
 */
function technivolt(VerificationStage $stage = VerificationStage::Recording): Verification
{
    return new Verification([
        'stage' => $stage,
        'niu' => 'M091234567812Q',
        'checks' => [
            ['key' => 'document_authenticity', 'label' => 'Authenticité du document', 'article' => 'CGI art. L 94 bis', 'passed' => false, 'detail' => 'x', 'state' => 'absent'],
            ['key' => 'niu_status', 'label' => 'Statut du NIU', 'article' => 'CGI art. 143', 'passed' => false, 'detail' => 'x', 'state' => 'unknown'],
            ['key' => 'niu_existence', 'label' => 'Existence au fichier', 'article' => 'CGI art. L 100', 'passed' => false, 'detail' => 'x', 'state' => 'absent'],
            ['key' => 'acf_validity', 'label' => 'Validité de l’ACF', 'article' => 'CGI art. L 94 bis', 'passed' => false, 'detail' => 'x', 'state' => 'absent'],
        ],
        'invoice_checks' => [
            ['type' => 'fond', 'key' => 'vat_calc', 'label' => 'Calcul de la TVA', 'passed' => false, 'detail' => 'TVA attendue : 481 250 FCFA'],
            ['type' => 'fond', 'key' => 'ttc_calc', 'label' => 'Calcul du total TTC', 'passed' => true, 'detail' => 'ok'],
        ],
        'triggered_rules' => [
            ['code' => 'R2', 'title' => 'NIU introuvable au fichier', 'article' => 'CGI art. L 100 (3)', 'message' => 'm', 'severity' => 'blocking'],
        ],
    ]);
}

it('collapses the TECHNIVOLT case to one item per cause', function () {
    $items = (new RemediationBuilder)->build(technivolt());

    expect(array_column($items, 'cause'))->toBe(['niu_not_found', 'acf_missing', 'invoice_vat_calc']);

    // The merged sources stay visible for the audit trail.
    expect($items[0]['sources'])->toBe(['Existence au fichier', 'Statut du NIU', 'NIU introuvable au fichier'])
        ->and($items[1]['sources'])->toBe(['Authenticité du document', 'Validité de l’ACF'])
        ->and($items[0]['detail'])->toContain('M091234567812Q');
});

it('gives the missing ACF a settlement-specific motif and action', function () {
    $items = (new RemediationBuilder)->build(technivolt(VerificationStage::Settlement));
    $acf = collect($items)->firstWhere('cause', 'acf_missing');

    expect($acf['detail'])->toBe((string) __('app.remediation.cause.acf_missing.motif_settlement'))
        ->and($acf['action'])->toBe((string) __('app.remediation.cause.acf_missing.action_settlement'));
});

it('keeps a rule that states a different fact as its own item', function () {
    $verification = technivolt();
    $verification->triggered_rules = [
        ['code' => 'R9', 'title' => 'Paiement en espèces', 'article' => 'CGI art. 143 (1)(d)', 'message' => 'm', 'severity' => 'blocking'],
    ];

    $items = (new RemediationBuilder)->build($verification);

    expect(array_column($items, 'cause'))->toContain('rule_r9')
        ->and(collect($items)->firstWhere('cause', 'rule_r9')['action'])->toBe((string) __('app.remediation.rule_action.r9'))
        ->and(collect($items)->firstWhere('cause', 'rule_r9')['vendor_action'])->toBeNull();
});

it('does not merge a suspended NIU into anything else', function () {
    $verification = new Verification([
        'stage' => VerificationStage::Recording,
        'niu' => 'M091234567812Q',
        'checks' => [
            ['key' => 'niu_existence', 'label' => 'Existence au fichier', 'passed' => true, 'detail' => 'x', 'state' => 'present'],
            ['key' => 'niu_status', 'label' => 'Statut du NIU', 'passed' => false, 'detail' => 'x', 'state' => 'suspended'],
        ],
        'triggered_rules' => [
            ['code' => 'R3', 'title' => 'NIU suspendu', 'article' => 'CGI art. 143', 'message' => 'm', 'severity' => 'blocking'],
        ],
    ]);

    $items = (new RemediationBuilder)->build($verification);

    expect(array_column($items, 'cause'))->toBe(['niu_suspended'])
        ->and($items[0]['sources'])->toBe(['Statut du NIU', 'NIU suspendu']);
});

it('still shows legacy checks saved without a state code', function () {
    $verification = new Verification([
        'stage' => VerificationStage::Recording,
        'checks' => [
            ['key' => 'niu_status', 'label' => 'Statut du NIU', 'passed' => false, 'detail' => 'old text'],
        ],
    ]);

    $items = (new RemediationBuilder)->build($verification);

    expect($items)->toHaveCount(1)
        ->and($items[0]['detail'])->toBe('old text');
});

it('keeps internal-only items out of the vendor e-mail', function () {
    $items = (new RemediationBuilder)->build(technivolt());
    $items[] = ['label' => 'Interne', 'detail' => 'ne pas montrer', 'action' => 'x', 'vendor_action' => null];

    $draft = (new InvoiceNoticeService)->draft(false, 'TECHNIVOLT', 'SOCIÉTÉ DÉMO', $items);

    expect($draft['body'])->not->toContain('ne pas montrer')
        ->and($draft['body'])->toContain((string) __('app.remediation.cause.acf_missing.vendor'))
        ->and($draft['body'])->toContain('481 250');
});

it('merges buyer differences and missing mentions into one item each', function () {
    app()->setLocale('fr');

    $verification = new Verification([
        'stage' => VerificationStage::Recording,
        'invoice_checks' => [
            ['type' => 'forme', 'key' => 'supplier_rccm', 'label' => 'RCCM du fournisseur', 'passed' => false, 'detail' => 'x'],
            ['type' => 'forme', 'key' => 'supplier_address', 'label' => 'Adresse complète du fournisseur', 'passed' => false, 'detail' => 'x'],
            ['type' => 'fond', 'key' => 'client_niu_match', 'label' => 'Concordance du NIU client', 'passed' => false, 'detail' => 'Facture : A. Attendu : B.'],
            ['type' => 'fond', 'key' => 'client_identity_match', 'label' => 'Concordance du nom du client', 'passed' => false, 'detail' => 'Facture : C. Attendu : D.'],
        ],
    ]);

    $items = (new RemediationBuilder)->build($verification);

    expect(array_column($items, 'cause'))->toBe(['invoice_mentions', 'invoice_buyer'])
        ->and($items[0]['vendor_action'])->toContain('« RCCM du fournisseur », « Adresse complète du fournisseur »')
        ->and($items[1]['detail'])->toContain('Facture : A. Attendu : B.')
        ->and($items[1]['detail'])->toContain('Facture : C. Attendu : D.')
        ->and($items[1]['sources'])->toBe(['Concordance du NIU client', 'Concordance du nom du client']);
});
