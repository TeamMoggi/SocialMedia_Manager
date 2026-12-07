<?php

namespace App\Filament\Pages;

use App\Domain\Websites\SiteClient;
use App\Domain\Websites\SiteError;
use App\Models\Activity;
use App\Models\Brand;
use App\Models\Website;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * Websites (SM-012, tracker #47): each of the brand's websites with its address and its own receiver key
 * (WordPress > Settings > Social posts). The key is stored locked and never shown again; Test checks it.
 */
class WebsiteSettings extends Page
{
    protected string $view = 'filament.pages.website-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $navigationLabel = 'Websites';

    protected static ?string $title = 'Websites';

    protected static ?string $slug = 'websites';

    protected static ?int $navigationSort = 82;

    public function saveSiteAction(): Action
    {
        return Action::make('saveSite')
            ->label('Change')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->size('sm')
            ->modalHeading(fn (array $arguments): string => 'Website: '.($this->site($arguments)?->name ?? ''))
            ->modalDescription('The key is on the site itself: WordPress > Settings > Social posts (administrators only). It is stored locked on this laptop and never shown again. Leave the key empty to keep the saved one. Never paste it into a chat.')
            ->fillForm(fn (array $arguments): array => [
                'name' => $this->site($arguments)?->name,
                'short_name' => $this->site($arguments)?->short_name,
                'address' => $this->site($arguments)?->address,
                'key' => '',
            ])
            ->schema([
                TextInput::make('name')->label('Name')->required()->maxLength(100),
                TextInput::make('short_name')->label('Short name (shown in states)')->required()->maxLength(20),
                TextInput::make('address')
                    ->label('Address')
                    ->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (! self::addressAllowed((string) $value)) {
                            $fail('Use the site\'s https address, for example https://moggies.in (http only for the local copies '.implode(', ', (array) config('smm.websites.dry_run_hosts')).').');
                        }
                    }),
                TextInput::make('key')
                    ->label('Key')
                    ->password()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (trim((string) $value) !== '' && strlen(trim((string) $value)) < 32) {
                            $fail('This is too short for a site key: copy the whole key from Settings > Social posts.');
                        }
                    }),
            ])
            ->action(function (array $data, array $arguments): void {
                $site = $this->site($arguments);
                if ($site === null) {
                    return;
                }
                $site->fill([
                    'name' => trim($data['name']),
                    'short_name' => trim($data['short_name']),
                    'address' => rtrim(trim($data['address']), '/'),
                ]);
                $newKey = trim((string) ($data['key'] ?? ''));
                if ($newKey !== '') {
                    $site->key = $newKey;
                    $site->key_saved_at = now();
                }
                $site->save();
                Activity::record($this->brand(), $site, $newKey !== '' ? 'website.key_saved' : 'website.changed', ['site' => $site->short_name], 'owner');
                Notification::make()->title('Website saved')->success()->send();
            });
    }

    public function testSiteAction(): Action
    {
        return Action::make('testSite')
            ->label('Test')
            ->icon(Heroicon::OutlinedSignal)
            ->size('sm')
            ->action(function (array $arguments): void {
                $site = $this->site($arguments);
                if ($site === null) {
                    return;
                }
                if (! $site->hasKey()) {
                    Notification::make()->title('Save the key first')->warning()->send();

                    return;
                }
                try {
                    $count = count(SiteClient::make()->list($site));
                    $result = "Key works: the site holds {$count} ".($count === 1 ? 'post' : 'posts').' from the app.';
                    $ok = true;
                } catch (SiteError $e) {
                    $result = $e->plain();
                    $ok = false;
                }
                $site->update(['last_test_at' => now(), 'last_test_result' => $result]);
                Notification::make()->title($ok ? 'Key works' : 'Test failed')->body($result)->status($ok ? 'success' : 'danger')->send();
            });
    }

    public static function addressAllowed(string $address): bool
    {
        $parts = parse_url(trim($address));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host !== '' && ($scheme === 'https'
            || ($scheme === 'http' && in_array($host, (array) config('smm.websites.dry_run_hosts'), true)));
    }

    private function brand(): Brand
    {
        /** @var Brand $brand */
        $brand = Filament::getTenant();

        return $brand;
    }

    /** Only this brand's websites can be changed from its page. */
    private function site(array $arguments): ?Website
    {
        return $this->brand()->websites()->whereKey($arguments['website'] ?? 0)->first();
    }

    /** @return Collection<int, Website> */
    private function sites(): Collection
    {
        return $this->brand()->websites()->orderBy('id')->get();
    }

    protected function getViewData(): array
    {
        return [
            'sites' => $this->sites(),
            'zone' => $this->brand()->timezone ?? (string) config('smm.display_timezone'),
            'dryRun' => config('smm.publish_mode') !== 'live',
        ];
    }
}
