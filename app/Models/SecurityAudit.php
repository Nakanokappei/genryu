<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * セキュリティ監査 (UI "Security audit"): one run of App\Actions\AuditSecurity.
 *
 * @property array<string, array{status: string, details: list<string>}> $checks by the keys of LABELS
 * @property int $attention_count checks that need attention or could not run
 * @property CarbonImmutable $created_at
 */
class SecurityAudit extends Model
{
    /** The checks, in the order they are shown (key → UI label). */
    public const LABELS = [
        'php_packages' => 'PHP packages',
        'npm_packages' => 'npm packages',
        'os_packages' => 'OS packages',
        'restart' => 'Restart',
        'services' => 'Services',
        'certificate' => 'TLS certificate',
        'settings' => 'Production settings',
        'accounts' => 'Accounts',
        'site' => 'Site responses',
    ];

    /** Hours after which the latest audit is overdue: a day, and two for a late run. */
    public const OVERDUE_HOURS = 26;

    /** Days an audit is kept. */
    public const KEPT_DAYS = 90;

    protected $fillable = ['checks', 'attention_count'];

    protected function casts(): array
    {
        return ['checks' => 'array'];
    }

    /** The latest audit, if any. */
    public static function latestRun(): ?self
    {
        return self::query()->latest('id')->first();
    }

    /** Whether the daily run after this one did not come. */
    public function isOverdue(): bool
    {
        return $this->created_at->lt(now()->subHours(self::OVERDUE_HOURS));
    }

    /** What the sidebar shows beside セキュリティ監査: the checks needing attention, "!" when overdue, else nothing. */
    public static function badge(): ?string
    {
        $latest = self::latestRun();

        return match (true) {
            $latest === null => null,
            $latest->isOverdue() => '!',
            $latest->attention_count > 0 => (string) $latest->attention_count,
            default => null,
        };
    }
}
