<?php

declare(strict_types=1);

use App\Domain\Auth\UserRole;
use App\Domain\Packet\PageClassifier;
use App\Filament\App\Pages\ComplianceEngine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Packet\ClaudePageClassifier;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * One upload for the vendor packet (invoice + ACF + other pages). The browser
 * splits the pages; the server keeps the original packet, its SHA-256 and the
 * confirmed page map as evidence, and sorts scanned pages on request.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['id' => 'packet']);
    tenancy()->initialize($this->tenant);
    Filament::setCurrentPanel('app');
    $this->actingAs(User::query()->create([
        'name' => 'Agent',
        'email' => 'agent',
        'password' => bcrypt('secret'),
        'role' => UserRole::Admin,
    ]));
    Storage::fake('local');
    Storage::fake('livewire-tmp');
});

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each->delete();
});

it('files the original packet and its page map beside the invoice evidence', function () {
    $packet = UploadedFile::fake()->createWithContent('dossier.pdf', '%PDF-1.4 packet bytes');

    Livewire::test(ComplianceEngine::class)
        ->set('packetUpload', $packet)
        ->assertHasNoErrors()
        ->assertSet('packet.sha256', hash('sha256', '%PDF-1.4 packet bytes'))
        ->call('setPacketMap', [
            ['page' => 1, 'type' => 'invoice'],
            ['page' => 2, 'type' => 'acf'],
            ['page' => 3, 'type' => 'bogus'],
        ])
        ->assertSet('packet.map', [['page' => 1, 'type' => 'invoice'], ['page' => 2, 'type' => 'acf']])
        ->set('invoiceUploads', [UploadedFile::fake()->create('dossier - facture.pdf', 40, 'application/pdf')])
        ->call('run')
        ->assertSet('packet', null);

    $files = collect(Storage::disk('local')->allFiles())->filter(fn (string $f) => str_contains($f, 'dossier-fournisseur-'));
    $json = $files->first(fn (string $f) => str_ends_with($f, '.json'));

    expect($files->contains(fn (string $f) => str_ends_with($f, '.pdf')))->toBeTrue()
        ->and($json)->not->toBeNull()
        ->and(json_decode((string) Storage::disk('local')->get($json), true))->toMatchArray([
            'original_name' => 'dossier.pdf',
            'sha256' => hash('sha256', '%PDF-1.4 packet bytes'),
            'pages' => [['page' => 1, 'type' => 'invoice'], ['page' => 2, 'type' => 'acf']],
        ]);

    // Nothing left in staging once committed.
    expect(collect(Storage::disk('local')->allFiles('staging'))->filter(fn (string $f) => str_contains($f, 'dossier')))->toBeEmpty();
});

it('sorts a scanned page through the classifier and refuses anything but a JPEG data URL', function () {
    app()->instance(PageClassifier::class, new class implements PageClassifier
    {
        public function classify(string $bytes, string $mediaType): array
        {
            return ['type' => 'acf', 'niu' => 'M032618476808K'];
        }
    });

    $component = Livewire::test(ComplianceEngine::class);

    expect($component->instance()->classifyPacketPage('data:image/jpeg;base64,'.base64_encode('jpeg')))
        ->toBe(['type' => 'acf', 'niu' => 'M032618476808K'])
        ->and($component->instance()->classifyPacketPage('data:text/html;base64,PGI+'))
        ->toBe(['type' => 'unknown', 'niu' => null]);
});

it('maps the Claude page answer and drops a malformed NIU', function () {
    expect(ClaudePageClassifier::mapResult(['type' => 'invoice', 'niu' => 'm 0326 1847 6808 k']))
        ->toBe(['type' => 'invoice', 'niu' => 'M032618476808K'])
        ->and(ClaudePageClassifier::mapResult(['type' => 'poster', 'niu' => 'X123']))
        ->toBe(['type' => 'unknown', 'niu' => null]);
});

it('asks Claude with a forced tool call', function () {
    Http::fake(['api.anthropic.com/*' => Http::response([
        'content' => [['type' => 'tool_use', 'name' => 'classify_page', 'input' => ['type' => 'other', 'niu' => null]]],
    ])]);

    $answer = (new ClaudePageClassifier('k', 'm'))->classify('jpeg', 'image/jpeg');

    expect($answer)->toBe(['type' => 'other', 'niu' => null]);
    Http::assertSent(fn ($request) => $request['tool_choice']['name'] === 'classify_page'
        && $request['messages'][0]['content'][0]['type'] === 'image');
});
