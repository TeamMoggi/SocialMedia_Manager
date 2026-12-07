<?php

namespace App\Filament\Resources\NetworkPosts;

use App\Domain\Websites\Picks;
use App\Domain\Websites\SitePayload;
use App\Enums\Network;
use App\Filament\Resources\NetworkPosts\Pages\ListNetworkPosts;
use App\Models\Brand;
use App\Models\NetworkPost;
use App\Models\Website;
use App\Models\WebsitePick;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Website posts (SM-012, #48/#49): every live Instagram and Facebook post of the brand, whoever made it, with one
 * tick per website (all off to start with), the website details, and where each post stands on each site.
 */
class NetworkPostResource extends Resource
{
    protected static ?string $model = NetworkPost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $navigationLabel = 'Website posts';

    protected static ?string $modelLabel = 'website post';

    protected static ?string $pluralModelLabel = 'Website posts';

    protected static ?string $slug = 'website-posts';

    protected static ?int $navigationSort = 11;

    protected static ?string $tenantOwnershipRelationshipName = 'brand';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->listed();
    }

    public static function table(Table $table): Table
    {
        $columns = [
            ImageColumn::make('picture_url')->label('')->imageHeight(56)->extraImgAttributes(['loading' => 'lazy']),
            TextColumn::make('posted_at')
                ->label('Date')
                ->formatStateUsing(fn ($state): string => $state?->setTimezone('Asia/Kolkata')->format('j M Y') ?? '')
                ->sortable(),
            TextColumn::make('kind')
                ->label('Post')
                ->state(fn (NetworkPost $record): string => ($record->network === Network::Instagram ? 'Instagram' : 'Facebook').' '.$record->kind)
                ->description(fn (NetworkPost $record): ?string => $record->post_target_id ? 'made in the app' : null),
            TextColumn::make('caption')
                ->label('Caption')
                ->state(fn (NetworkPost $record): string => blank($record->picture_url)
                    ? 'no picture from Meta: '.mb_substr(SitePayload::caption($record), 0, 80)
                    : mb_substr(SitePayload::caption($record), 0, 90))
                ->url(fn (NetworkPost $record): ?string => $record->permalink, shouldOpenInNewTab: true)
                ->wrap(),
        ];
        foreach (self::websites() as $site) {
            $columns[] = ToggleColumn::make('site_'.$site->id)
                ->label($site->short_name)
                ->getStateUsing(fn (NetworkPost $record): bool => (bool) $record->picks->firstWhere('website_id', $site->id)?->wanted)
                ->disabled(fn (NetworkPost $record): bool => blank($record->picture_url))
                ->updateStateUsing(function (NetworkPost $record, $state) use ($site) {
                    if (blank($record->picture_url)) {
                        return false;
                    }
                    Picks::set($record, $site, (bool) $state, auth()->user()?->name ?? 'owner');

                    return (bool) $state;
                });
        }
        $columns[] = TextColumn::make('on_websites')
            ->label('On the websites')
            ->state(fn (NetworkPost $record): string => Picks::stateLine($record))
            ->wrap();

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('picks'))
            ->defaultSort('posted_at', 'desc')
            ->columns($columns)
            ->filters([
                SelectFilter::make('network')->label('Network')->options([Network::Instagram->value => 'Instagram', Network::FacebookPage->value => 'Facebook']),
                Filter::make('made_in_app')->label('Made in the app')->query(fn (Builder $q): Builder => $q->whereNotNull('post_target_id')),
                ...array_map(fn (Website $site) => Filter::make('ticked_'.$site->id)
                    ->label('Ticked for '.$site->short_name)
                    ->query(fn (Builder $q): Builder => $q->whereHas('picks', fn ($p) => $p->where('website_id', $site->id)->where('wanted', true))),
                    self::websites()),
            ])
            ->recordActions([
                Action::make('websiteDetails')
                    ->label('Website details')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->modalDescription('What the websites show for this post. Empty fields use the post\'s own caption (without hashtags) and a standard picture description.')
                    ->fillForm(fn (NetworkPost $record): array => [
                        'website_caption' => SitePayload::caption($record),
                        'alt' => SitePayload::alt($record),
                        'ai' => (bool) $record->ai,
                    ])
                    ->schema([
                        Textarea::make('website_caption')->label('Website caption')->rows(4)->maxLength(600),
                        TextInput::make('alt')->label('Picture description (for screen readers)')->maxLength(250),
                        Toggle::make('ai')->label('Picture made with AI and shows a person (the site shows "Visual made with AI")'),
                    ])
                    ->action(function (NetworkPost $record, array $data): void {
                        Picks::details($record, $data['website_caption'] ?? null, $data['alt'] ?? null, (bool) ($data['ai'] ?? false), auth()->user()?->name ?? 'owner');
                        Notification::make()->title('Website details saved')->success()->send();
                    }),
            ]);
    }

    /** @return list<Website> the current brand's websites */
    public static function websites(): array
    {
        /** @var Brand|null $brand */
        $brand = Filament::getTenant();

        return $brand === null ? [] : $brand->websites()->orderBy('id')->get()->all();
    }

    /** A note per site with more wanted picks than the site keeps. @return list<string> */
    public static function overLimitNotes(): array
    {
        $keep = (int) config('smm.websites.keep', 30);
        $notes = [];
        foreach (self::websites() as $site) {
            $count = WebsitePick::query()->where('website_id', $site->id)->where('wanted', true)->count();
            if ($count > $keep) {
                $notes[] = "{$site->short_name}: {$count} posts ticked. The site keeps the newest {$keep}.";
            }
        }

        return $notes;
    }

    public static function getPages(): array
    {
        return ['index' => ListNetworkPosts::route('/')];
    }
}
