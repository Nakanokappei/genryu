<?php

use App\Actions\AuditSecurity;
use App\Models\SecurityAudit;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

/** Fakes the outside of an audit: composer's and npm's answers. */
function fakeAdvisories(array $php = [], array $npm = []): void
{
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    Http::fake(['registry.npmjs.org/*' => Http::response($npm === [] ? '{}' : $npm)]);
    Process::fake(['*composer*' => Process::result(json_encode(['advisories' => $php]), exitCode: $php === [] ? 0 : 1)]);
}

// Nothing known against the packages; the server's checks are for production only.
it('records an audit without problems', function () {
    fakeAdvisories();

    $audit = app(AuditSecurity::class)(production: false);

    expect($audit->attention_count)->toBe(0)
        ->and($audit->checks['php_packages']['status'])->toBe('ok')
        ->and($audit->checks['npm_packages']['status'])->toBe('ok')
        ->and($audit->checks['services']['status'])->toBe('skipped')
        ->and(array_keys($audit->checks))->toEqualCanonicalizing(array_keys(SecurityAudit::LABELS));
});

// Advisories are listed with their package and severity, though composer exits with an error code.
it('reports advisories on the packages', function () {
    fakeAdvisories(
        ['laravel/framework' => [['severity' => 'high', 'title' => 'A flaw']]],
        ['vite' => [['severity' => 'critical', 'title' => 'Another flaw']]],
    );

    $audit = app(AuditSecurity::class)(production: false);

    expect($audit->attention_count)->toBe(2)
        ->and($audit->checks['php_packages']['details'])->toBe(['laravel/framework (high): A flaw'])
        ->and($audit->checks['npm_packages']['details'])->toBe(['vite (critical): Another flaw']);
});

// A check that cannot run counts as needing attention, never as passed.
it('does not pass a check that could not run', function () {
    Http::fake(['registry.npmjs.org/*' => Http::response('', 503)]);
    Process::fake(['*composer*' => Process::result('', 'no network', 1)]);

    $audit = app(AuditSecurity::class)(production: false);

    expect($audit->attention_count)->toBe(2)
        ->and($audit->checks['php_packages']['status'])->toBe('failed')
        ->and($audit->checks['npm_packages']['status'])->toBe('failed');
});

// In production: stopped units, open settings and new accounts are reported; ordinary OS updates are not.
it('checks the server in production', function () {
    fakeAdvisories();
    config(['app.debug' => true, 'app.url' => 'https://genryu.invalid']);
    User::factory()->create();
    Http::fake(['genryu.invalid/media' => Http::response('ok', 200, ['Content-Security-Policy' => 'x', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'SAMEORIGIN']), 'genryu.invalid/composer.json' => Http::response('{}'), 'genryu.invalid/*' => Http::response('', 404)]);
    Process::fake([
        '*systemctl*' => Process::result(implode("\n", [...array_fill(0, 3, 'active'), 'inactive', ...array_fill(0, 5, 'active')]), exitCode: 3),
        '*apt*' => Process::result("Listing...\nopenssl/noble-security 3.2 amd64 [upgradable from: 3.1]\nvim/noble-updates 9.2 amd64 [upgradable from: 9.1]\nphp8.5-fpm/noble 8.5.14 amd64 [upgradable from: 8.5.13]\n"),
    ]);
    File::partialMock()->shouldReceive('lastModified')->andReturn(now()->getTimestamp());

    $checks = app(AuditSecurity::class)(production: true)->checks;

    expect($checks['services']['details'])->toBe(['fail2ban: inactive'])
        ->and($checks['os_packages']['details'])->toBe(['openssl: 3.1 → 3.2', 'php8.5-fpm: 8.5.13 → 8.5.14'])
        ->and($checks['settings']['status'])->toBe('attention')
        ->and($checks['accounts']['status'])->toBe('attention')
        ->and($checks['site']['details'])->toBe(['ヘッダー Strict-Transport-Security がありません。', '/composer.json が外から読めます。'])
        ->and($checks['certificate']['status'])->toBe('failed');
});

// The screen shows the latest audit, and warns when the daily run stopped.
it('shows the latest audit and warns when it is overdue', function () {
    $this->actingAs(User::factory()->create());
    SecurityAudit::query()->create(['checks' => ['php_packages' => ['status' => 'attention', 'details' => ['laravel/framework (high): A flaw']]], 'attention_count' => 1]);

    Livewire::test('pages::supervision.security-audits.index')->assertSee('laravel/framework (high): A flaw')->assertDontSee(__('The daily audit has not run since :time.', ['time' => '']));
    expect(SecurityAudit::badge())->toBe('1');

    $this->travel(27)->hours();
    $this->get(route('supervision.security-audits.index'))->assertOk()->assertSee('動いていません');
    expect(SecurityAudit::badge())->toBe('!');
});

// Signed-in people only.
it('is closed to visitors', function () {
    $this->get(route('supervision.security-audits.index'))->assertRedirect(route('login'));
});
