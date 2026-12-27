<?php

namespace App\Actions;

use App\Models\SecurityAudit;
use App\Models\User;
use App\Support\ErrorMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * セキュリティ監査 (UI "Security audit"): checks the deployed packages, the
 * server and the site, and records the result. It reads only and changes
 * nothing; no model. The checks of the server run in production only.
 */
class AuditSecurity
{
    /** Where npm answers which of the given versions have advisories. */
    private const NPM_ADVISORIES_URL = 'https://registry.npmjs.org/-/npm/v1/security/advisories/bulk';

    /** Days the apt lists may be old before their answer is not trusted. */
    private const APT_LISTS_MAX_DAYS = 3;

    /** Days left on the certificate that need attention (certbot renews at 30). */
    private const CERTIFICATE_MIN_DAYS = 14;

    /** The units that must be running, besides PHP-FPM. */
    private const SERVICES = ['nginx', 'postgresql', 'cron', 'fail2ban', 'unattended-upgrades', 'genryu-worker@1', 'genryu-worker@2', 'genryu-worker@3'];

    /** Headers the site must send. */
    private const SITE_HEADERS = ['Strict-Transport-Security', 'Content-Security-Policy', 'X-Content-Type-Options', 'X-Frame-Options'];

    /** Files that must not be served; none is a path fail2ban bans for. */
    private const PRIVATE_FILES = ['/composer.json', '/storage/logs/laravel.log'];

    /** Runs every check (the server's in production only), records the audit and deletes those past their days. */
    public function __invoke(bool $production): SecurityAudit
    {
        $checks = [
            'php_packages' => $this->check($this->phpPackages(...)),
            'npm_packages' => $this->check($this->npmPackages(...)),
            'os_packages' => $this->check($this->osPackages(...), $production),
            'restart' => $this->check($this->restart(...), $production),
            'services' => $this->check($this->services(...), $production),
            'certificate' => $this->check($this->certificate(...), $production),
            'settings' => $this->check($this->settings(...), $production),
            'accounts' => $this->check($this->accounts(...), $production),
            'site' => $this->check($this->site(...), $production),
        ];

        SecurityAudit::query()->where('created_at', '<', now()->subDays(SecurityAudit::KEPT_DAYS))->delete();

        return SecurityAudit::query()->create([
            'checks' => $checks,
            'attention_count' => count(array_filter($checks, fn (array $check): bool => in_array($check['status'], ['attention', 'failed'], true))),
        ]);
    }

    /**
     * One check: ok without problems, attention with them, failed when it could not run, skipped outside production.
     *
     * @param  callable(): list<string>  $problems
     * @return array{status: string, details: list<string>}
     */
    private function check(callable $problems, bool $applies = true): array
    {
        if (! $applies) {
            return ['status' => 'skipped', 'details' => []];
        }

        try {
            $details = $problems();

            return ['status' => $details === [] ? 'ok' : 'attention', 'details' => $details];
        } catch (Throwable $exception) {
            return ['status' => 'failed', 'details' => [ErrorMessage::of($exception, 300)]];
        }
    }

    /** @return list<string> advisories on the PHP packages production installs */
    private function phpPackages(): array
    {
        // Its own home: the web server's user cannot write to the default one.
        $home = storage_path('framework/cache/composer');
        File::ensureDirectoryExists($home);
        $result = Process::path(base_path())->env(['COMPOSER_HOME' => $home])->timeout(60)
            ->run(['composer', 'audit', '--locked', '--no-dev', '--abandoned=ignore', '--format=json', '--no-interaction']);
        // The exit code is not zero when there are advisories, so the answer decides.
        $answer = json_decode($result->output(), true);

        if (! is_array($answer) || ! is_array($answer['advisories'] ?? null)) {
            throw new RuntimeException(__('Composer gave no answer: :error', ['error' => Str::limit(trim($result->errorOutput()), 200)]));
        }

        $problems = [];

        foreach ($answer['advisories'] as $package => $advisories) {
            foreach ($advisories as $advisory) {
                $problems[] = self::advisory((string) $package, $advisory['severity'] ?? null, (string) ($advisory['title'] ?? ''));
            }
        }

        return $problems;
    }

    /** @return list<string> advisories on the npm packages of the lock file (the build tools) */
    private function npmPackages(): array
    {
        $lock = json_decode(File::get(base_path('package-lock.json')), true, flags: JSON_THROW_ON_ERROR);
        $versions = [];

        foreach ($lock['packages'] ?? [] as $path => $package) {
            // The root has no path; an alias names its real package.
            if ($path !== '' && isset($package['version'])) {
                $versions[$package['name'] ?? Str::afterLast($path, 'node_modules/')][] = $package['version'];
            }
        }

        $advisories = Http::timeout(30)->asJson()->post(self::NPM_ADVISORIES_URL, $versions)->throw()->json();

        // Anything but an object of advisories is no answer.
        if (! is_array($advisories)) {
            throw new RuntimeException(__('npm gave no answer.'));
        }

        $problems = [];

        foreach ($advisories as $name => $found) {
            foreach ($found as $advisory) {
                $problems[] = self::advisory((string) $name, $advisory['severity'] ?? null, (string) ($advisory['title'] ?? ''));
            }
        }

        return $problems;
    }

    /** An advisory as one line. */
    private static function advisory(string $package, ?string $severity, string $title): string
    {
        return "{$package} (".($severity ?? '—').'): '.$title;
    }

    /** @return list<string> security updates waiting, and every PHP update, which nothing installs by itself */
    private function osPackages(): array
    {
        $updatedAt = CarbonImmutable::createFromTimestamp(File::lastModified('/var/lib/apt/lists'));
        $problems = $updatedAt->lt(now()->subDays(self::APT_LISTS_MAX_DAYS))
            ? [__('The package lists were last updated on :day.', ['day' => $updatedAt->toDateString()])]
            : [];

        $listed = Process::env(['LC_ALL' => 'C'])->timeout(60)->run(['apt', 'list', '--upgradable'])->throw()->output();

        // Lines like "nginx/noble-security 1.2 amd64 [upgradable from: 1.1]".
        preg_match_all('~^([^/\s]+)/(\S+) (\S+) \S+ \[upgradable from: ([^\]]+)\]~m', $listed, $packages, PREG_SET_ORDER);

        foreach ($packages as [, $name, $suites, $new, $installed]) {
            if (str_contains($suites, '-security') || preg_match('/^php\d/', $name) === 1) {
                $problems[] = "{$name}: {$installed} → {$new}";
            }
        }

        return $problems;
    }

    /** @return list<string> whether an installed update waits for a restart */
    private function restart(): array
    {
        return File::exists('/var/run/reboot-required') ? [__('An installed update takes effect only after the server restarts.')] : [];
    }

    /** @return list<string> the units not running */
    private function services(): array
    {
        $units = [...self::SERVICES, 'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'-fpm'];
        // One state per line, in order; the exit code only says that not all are active.
        $states = preg_split('/\R/', trim(Process::timeout(15)->run(['systemctl', 'is-active', ...$units])->output())) ?: [];

        if (count($states) !== count($units)) {
            throw new RuntimeException(__('systemctl gave no answer.'));
        }

        $stopped = array_filter(array_combine($units, $states), fn (string $state): bool => $state !== 'active');

        return array_map(fn (string $unit, string $state): string => "{$unit}: {$state}", array_keys($stopped), $stopped);
    }

    /** @return list<string> whether the certificate visitors get is about to expire */
    private function certificate(): array
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'peer_name' => $host]]);
        // An expired or mismatched certificate fails here, which is reported too.
        $connection = @stream_socket_client("ssl://{$host}:443", $code, $error, 10, STREAM_CLIENT_CONNECT, $context);

        if ($connection === false) {
            throw new RuntimeException(__('No valid TLS connection to :host.', ['host' => $host]).' '.$error);
        }

        $certificate = openssl_x509_parse(stream_context_get_params($connection)['options']['ssl']['peer_certificate']);
        fclose($connection);
        $expires = CarbonImmutable::createFromTimestamp((int) ($certificate['validTo_time_t'] ?? 0));

        return $expires->lt(now()->addDays(self::CERTIFICATE_MIN_DAYS)) ? [__('The certificate expires on :day.', ['day' => $expires->toDateString()])] : [];
    }

    /** @return list<string> settings that must not be so in production */
    private function settings(): array
    {
        return array_keys(array_filter([
            __('APP_DEBUG is on: errors show the code and the settings.') => (bool) config('app.debug'),
            __('Sign-up is open.') => in_array('registration', (array) config('fortify.features'), true),
            __('The session cookie is not limited to HTTPS.') => config('session.secure') === false,
            __('Any user of the server can read .env.') => (File::exists(base_path('.env')) && (fileperms(base_path('.env')) & 0004) !== 0),
        ]));
    }

    /** @return list<string> accounts added since the last audit (sign-up is off, so each one is news) */
    private function accounts(): array
    {
        $since = SecurityAudit::latestRun()->created_at ?? now()->subDay();
        $added = User::query()->where('created_at', '>=', $since)->count();

        return $added > 0 ? [__(':count accounts were added since the last audit.', ['count' => $added])] : [];
    }

    /** @return list<string> missing headers and private files served, as a visitor sees the site */
    private function site(): array
    {
        $url = rtrim((string) config('app.url'), '/');
        $page = Http::timeout(20)->get("{$url}/media")->throw();
        $problems = [];

        foreach (self::SITE_HEADERS as $header) {
            if ($page->header($header) === '') {
                $problems[] = __('The header :header is missing.', ['header' => $header]);
            }
        }

        foreach (self::PRIVATE_FILES as $path) {
            if (Http::timeout(20)->get($url.$path)->successful()) {
                $problems[] = __(':path can be read from outside.', ['path' => $path]);
            }
        }

        return $problems;
    }
}
