<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Server address</x-slot>
        <x-slot name="description">Paste this into ChatGPT or Claude. Sign-in goes through OAuth: you approve the app here in Zenister, with your superadmin account.</x-slot>

        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
            <code class="block grow break-all rounded-lg bg-gray-100 px-3 py-2 font-mono text-sm dark:bg-white/5">{{ $this->serverUrl() }}</code>
            <x-filament::button
                color="gray"
                icon="heroicon-o-clipboard-document"
                x-data="{}"
                x-on:click="window.navigator.clipboard.writeText(@js($this->serverUrl())); $tooltip('Copied', { timeout: 1500 })"
            >
                Copy
            </x-filament::button>
        </div>
    </x-filament::section>

    <div class="grid gap-6 md:grid-cols-2">
        <x-filament::section>
            <x-slot name="heading">Claude (claude.ai)</x-slot>
            <ol class="list-decimal space-y-1 ps-5 text-sm">
                <li>Settings, Connectors, <strong>Add custom connector</strong>.</li>
                <li>Name it "Zenister Admin" and paste the server address. Leave the OAuth client fields empty.</li>
                <li>Press Connect, sign in to Zenister if asked, and press Allow.</li>
            </ol>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">ChatGPT</x-slot>
            <ol class="list-decimal space-y-1 ps-5 text-sm">
                <li>Settings, Apps &amp; Connectors, Advanced: turn on <strong>Developer mode</strong>.</li>
                <li>Back in Apps &amp; Connectors, press <strong>Create</strong>, paste the server address and choose OAuth.</li>
                <li>Sign in to Zenister when asked and press Allow.</li>
            </ol>
        </x-filament::section>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        Every change an app makes is in the audit log under your name. If your superadmin access is removed or your account is suspended, every app stops working at once.
    </p>

    {{ $this->table }}
</x-filament-panels::page>
