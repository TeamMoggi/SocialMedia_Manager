<x-filament-panels::page>
    @if ($dryRun)
        <x-filament::section>
            <p>This is the test copy: it sends posts only to the local WordPress copies ({{ implode(', ', (array) config('smm.websites.dry_run_hosts')) }}). Test works with every site.</p>
        </x-filament::section>
    @endif

    @foreach ($sites as $site)
        <x-filament::section :heading="$site->name">
            <x-slot name="afterHeader">
                <div style="display:flex;gap:.5rem">
                    {{ ($this->testSiteAction)(['website' => $site->id]) }}
                    {{ ($this->saveSiteAction)(['website' => $site->id]) }}
                </div>
            </x-slot>
            <p>Address: <b>{{ $site->address }}</b> &middot; shown as <b>{{ $site->short_name }}</b></p>
            <p>Key:
                @if ($site->hasKey())
                    Saved on {{ $site->key_saved_at?->setTimezone($zone)->format('j M Y, g:i a') ?? 'an earlier day' }}
                @else
                    <span style="color:var(--warning-600, #b45309)">No key yet</span>
                @endif
            </p>
            @if ($site->last_test_at)
                <p>Last test {{ $site->last_test_at->setTimezone($zone)->format('j M Y, g:i a') }}: {{ $site->last_test_result }}</p>
            @endif
        </x-filament::section>
    @endforeach

    <x-filament::section heading="How to connect a website" collapsible collapsed>
        <ol style="margin:0;padding-left:1.1rem;display:grid;gap:.35rem;font-size:.9rem">
            <li>On the website, sign in to WordPress as an administrator and open <b>Settings &gt; Social posts</b>. Copy the key shown there.</li>
            <li>Here, press <b>Change</b> on that website, paste the key into <b>Key</b> and save. Paste it only here, never into a chat or an email.</li>
            <li>Press <b>Test</b>. "Key works" means the site accepts posts from this app.</li>
            <li>Then pick posts on the <b>Website posts</b> page.</li>
        </ol>
    </x-filament::section>
</x-filament-panels::page>
