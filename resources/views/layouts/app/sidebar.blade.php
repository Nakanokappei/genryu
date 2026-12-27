<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                    {{ __('Dashboard') }}
                </flux:sidebar.item>

                {{-- 編集 (Editorial): the stages that make an article, in flow order (docs/HANDOVER.md); documents are listed and fetched on one screen. --}}
                <flux:sidebar.group :heading="__('Editorial')" class="grid">
                    <flux:sidebar.item icon="globe-alt" :href="route('editorial.sources.index')" :current="request()->routeIs('editorial.sources.*')" wire:navigate>
                        {{ __('Sources') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="chart-bar" :href="route('editorial.benchmarks.index')" :current="request()->routeIs('editorial.benchmarks.*')" wire:navigate>
                        {{ __('Benchmarks') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="document-text" :href="route('editorial.documents.index')" :current="request()->routeIs('editorial.documents.*')" wire:navigate>
                        {{ __('Documents') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="cube" :href="route('editorial.materials.index')" :current="request()->routeIs('editorial.materials.*')" wire:navigate>
                        {{ __('Materials') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="newspaper" :href="route('editorial.articles.index')" :current="request()->routeIs('editorial.articles.*')" wire:navigate>
                        {{ __('Articles') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                {{-- 編成 (Production): the stages that take the written articles on to their publication, in flow order. --}}
                <flux:sidebar.group :heading="__('Production')" class="grid">
                    <flux:sidebar.item icon="check-badge" :href="route('production.quality.index')" :current="request()->routeIs('production.quality.*')" wire:navigate>
                        {{ __('Quality check') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="calendar-days" :href="route('production.schedule.index')" :current="request()->routeIs('production.schedule.*')" wire:navigate>
                        {{ __('Schedule') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="photo" :href="route('production.images.index')" :current="request()->routeIs('production.images.*')" wire:navigate>
                        {{ __('Images') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="newspaper" :href="route('production.articles.index')" :current="request()->routeIs('production.articles.*')" wire:navigate>
                        {{ __('Articles') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                {{-- プレビュー (Preview): the media as a reader sees it, opened in a tab of its own. --}}
                <flux:sidebar.group :heading="__('Preview')" class="grid">
                    <flux:sidebar.item icon="newspaper" :href="route('media.index')" target="_blank">
                        {{ __('Media site') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                {{-- 監督 (Supervision): a person looking over what the stages did, after the fact (human on the loop). --}}
                <flux:sidebar.group :heading="__('Supervision')" class="grid">
                    <flux:sidebar.item icon="clipboard-document-check" :href="route('supervision.spot-checks.index')" :current="request()->routeIs('supervision.spot-checks.*')" wire:navigate>
                        {{ __('Spot check') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="shield-check" :href="route('supervision.security-audits.index')" :current="request()->routeIs('supervision.security-audits.*')" :badge="\App\Models\SecurityAudit::badge()" badge:color="red" wire:navigate>
                        {{ __('Security audit') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                {{-- What the stages decide by (docs/HANDOVER.md §1), one layer per stage. --}}
            </flux:sidebar.nav>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
