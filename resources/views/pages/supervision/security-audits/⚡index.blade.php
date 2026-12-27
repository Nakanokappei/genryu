<?php

use App\Models\SecurityAudit;
use Flux\Flux;
use Illuminate\Support\Facades\Artisan;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

// セキュリティ監査 (Security audit): what the daily audit found, the latest first.
new #[Title('セキュリティ監査')] class extends Component {
    /** How many audits the list shows. */
    private const LISTED = 30;

    /** The audit in view; null for the latest. */
    #[Url]
    public ?int $audit = null;

    /** @return \Illuminate\Support\Collection<int, SecurityAudit> the latest audits */
    #[Computed]
    public function audits()
    {
        return SecurityAudit::query()->latest('id')->limit(self::LISTED)->get();
    }

    // The audit in view.
    #[Computed]
    public function current(): ?SecurityAudit
    {
        return $this->audits->firstWhere('id', $this->audit) ?? $this->audits->first();
    }

    // Queue an audit now.
    public function run(): void
    {
        Artisan::queue('security:audit');
        $this->audit = null;

        Flux::toast(variant: 'success', text: __('The audit is queued; its result appears here in about a minute.'));
    }

    // Show one audit of the list.
    public function show(int $id): void
    {
        $this->audit = $id;
        unset($this->current);
    }
}; ?>

<section class="w-full space-y-6" wire:poll.15s>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">{{ __('Security audit') }}</flux:heading>
        <flux:button wire:click="run" icon="shield-check">{{ __('Audit now') }}</flux:button>
    </div>

    <flux:text>{{ __('Every day the server checks its own packages, settings, services and responses. It changes nothing: what needs attention is for a person to act on.') }}</flux:text>

    {{-- The daily run did not come. --}}
    @if ($this->audits->first()?->isOverdue())
        <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('The daily audit has not run since :time.', ['time' => $this->audits->first()->created_at->display()])" />
    @endif

    @if ($this->current !== null)
        <flux:text class="tabular-nums">{{ $this->current->created_at->display() }}</flux:text>

        <x-pages::table :columns="[__('Check'), __('Status'), __('What was found')]" :empty="false">
            @foreach (SecurityAudit::LABELS as $key => $label)
                @php($check = $this->current->checks[$key] ?? ['status' => 'skipped', 'details' => []])
                <tr wire:key="check-{{ $key }}">
                    <td class="whitespace-nowrap px-3 py-2 align-top">{{ __($label) }}</td>
                    <td class="whitespace-nowrap px-3 py-2 align-top">
                        <flux:badge size="sm" :color="match ($check['status']) { 'ok' => 'green', 'attention' => 'red', 'failed' => 'amber', default => 'zinc' }">{{ __('audit.'.$check['status']) }}</flux:badge>
                    </td>
                    <td class="break-words px-3 py-2">
                        @forelse ($check['details'] as $detail)
                            <div>{{ $detail }}</div>
                        @empty
                            —
                        @endforelse
                    </td>
                </tr>
            @endforeach
        </x-pages::table>
    @endif

    <x-pages::table :columns="[__('Audited at'), __('Needs attention')]" :empty="$this->audits->isEmpty()">
        @foreach ($this->audits as $listed)
            <tr wire:key="audit-{{ $listed->id }}" wire:click="show({{ $listed->id }})" @class(['cursor-pointer', 'font-semibold' => $listed->is($this->current)])>
                <td class="whitespace-nowrap px-3 py-2 tabular-nums">{{ $listed->created_at->display() }}</td>
                <td class="px-3 py-2 tabular-nums">{{ $listed->attention_count }}</td>
            </tr>
        @endforeach
    </x-pages::table>
</section>
