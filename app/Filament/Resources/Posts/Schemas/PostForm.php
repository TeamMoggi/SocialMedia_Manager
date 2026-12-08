<?php

namespace App\Filament\Resources\Posts\Schemas;

use App\Domain\LinkedIn\LittleText;
use App\Domain\Posts\CaptionStats;
use App\Domain\Posts\PostMediaCopier;
use App\Domain\Publishing\TargetCleanup;
use App\Enums\AccountStatus;
use App\Enums\Network;
use App\Enums\PostType;
use App\Models\Brand;
use App\Models\ConnectedAccount;
use App\Models\MediaItem;
use App\Models\Post;
use App\Models\PostMedia;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * Writing a post: one main caption, the photos and videos in order, a time, and a version for Facebook, for
 * Instagram and for LinkedIn (SM-013; LinkedIn has its own approval). The network versions are saved as post targets (saveTargets), not as post columns.
 */
final class PostForm
{
    /** Form fields that belong to the network versions, not to the post itself. */
    public const TARGET_FIELDS = ['fb_on', 'fb_type', 'fb_caption', 'fb_link', 'ig_on', 'ig_type', 'ig_caption', 'li_on', 'li_type', 'li_caption', 'li_title'];

    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Textarea::make('caption')
                ->label('Main caption')
                ->rows(8)
                ->live(debounce: 500)
                ->hint(fn (?string $state): string => CaptionStats::hint($state))
                ->helperText('Used on every network unless a version below has its own text.'),
            DateTimePicker::make('scheduled_at')
                ->label('Time')
                ->timezone(fn (): string => self::zone())
                ->seconds(false)
                ->helperText(fn (): string => 'In '.self::zone().' time.')
                // A new time must be in the future (a time saved earlier may stay as it is).
                ->rule(fn (mixed $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    if (blank($value)) {
                        return;
                    }
                    $new = CarbonImmutable::parse((string) $value, self::zone());
                    if ($record instanceof Post && $record->scheduled_at !== null && $record->scheduled_at->equalTo($new)) {
                        return;
                    }
                    if ($new->lessThanOrEqualTo(CarbonImmutable::now())) {
                        $fail('Pick a time in the future.');
                    }
                }),
            Repeater::make('media')
                ->label('Photos and videos, in order')
                ->relationship('media')
                ->orderColumn('position')
                ->reorderable()
                ->defaultItems(0)
                ->addActionLabel('Add a photo or video')
                ->schema([
                    Select::make('media_item_id')
                        ->label('From the Library')
                        ->searchable()
                        ->required()
                        ->getSearchResultsUsing(fn (string $search): array => self::searchLibrary($search))
                        ->getOptionLabelUsing(fn ($value): ?string => ($item = MediaItem::find($value)) ? self::label($item) : null)
                        ->rule(fn (mixed $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            // A file already in the post stays as it is: its copy is in the post's own folder, even if
                            // the original has since been moved or deleted.
                            if ($record instanceof PostMedia && (int) $record->media_item_id === (int) $value) {
                                return;
                            }
                            $item = MediaItem::query()->where('brand_id', self::brand()->id)->find($value);
                            if ($item === null || $item->isMissing() || ! is_file($item->fullPath())) {
                                $fail('This file is no longer in its folder; press "Look for new files" in the Library, then pick it again.');
                            } elseif (! $item->kind->isAttachable()) {
                                $fail('Only photos and videos can go in a post.');
                            } elseif ($item->kind->isImage() && $item->facts_error !== null) {
                                $fail('This picture could not be read; pick another one.');
                            } elseif (in_array(strtolower(pathinfo($item->relative_path, PATHINFO_EXTENSION)), ['png', 'webp'], true)
                                && ! PostMediaCopier::convertible($item->width, $item->height)) {
                                $fail("This picture is too large to post ({$item->width}×{$item->height} pixels); save a smaller copy, for example 2000 pixels wide, and pick that.");
                            }
                        }),
                ]),
            Section::make('Facebook')
                ->schema([
                    Toggle::make('fb_on')->label('Post on the Facebook Page')->live(),
                    Select::make('fb_type')
                        ->label('Kind of post')
                        ->options(PostType::forNetwork(Network::FacebookPage))
                        ->live()
                        ->visible(fn (Get $get): bool => (bool) $get('fb_on'))
                        ->required(fn (Get $get): bool => (bool) $get('fb_on')),
                    Textarea::make('fb_caption')
                        ->label('Facebook text')
                        ->placeholder('Leave empty to use the main caption')
                        ->rows(4)
                        ->visible(fn (Get $get): bool => (bool) $get('fb_on')),
                    TextInput::make('fb_link')
                        ->label('Link')
                        ->url()
                        ->placeholder('https://')
                        ->visible(fn (Get $get): bool => $get('fb_on') && $get('fb_type') === PostType::FacebookLink->value),
                ]),
            Section::make('Instagram')
                ->schema([
                    Toggle::make('ig_on')->label('Post on Instagram')->live(),
                    Select::make('ig_type')
                        ->label('Kind of post')
                        ->options(PostType::forNetwork(Network::Instagram))
                        ->live()
                        ->visible(fn (Get $get): bool => (bool) $get('ig_on'))
                        ->required(fn (Get $get): bool => (bool) $get('ig_on')),
                    Textarea::make('ig_caption')
                        ->label('Instagram text')
                        ->placeholder('Leave empty to use the main caption')
                        ->rows(4)
                        ->hint(fn (?string $state): ?string => filled($state) ? CaptionStats::hint($state) : null)
                        ->live(debounce: 500)
                        ->visible(fn (Get $get): bool => (bool) $get('ig_on')),
                ]),
            Section::make('LinkedIn')
                ->schema([
                    Toggle::make('li_on')
                        ->label('Post on the LinkedIn company page')
                        ->live()
                        // An existing LinkedIn version can always be switched off, even after LinkedIn was disconnected.
                        ->disabled(fn (Get $get): bool => ! self::linkedInConnected() && ! $get('li_on'))
                        ->helperText(fn (): ?string => self::linkedInConnected() ? 'LinkedIn has its own approval: approving the post approves it too; a LinkedIn version added later waits for "Approve LinkedIn version".' : 'Connect LinkedIn on the LinkedIn page first.')
                        ->afterStateUpdated(function (?bool $state, Get $get, Set $set): void {
                            if ($state && blank($get('li_type'))) {
                                $set('li_type', self::defaultLinkedInType((array) $get('media')));
                            }
                        }),
                    Select::make('li_type')
                        ->label('Kind of post')
                        ->options(PostType::forNetwork(Network::LinkedInOrganization))
                        ->live()
                        ->visible(fn (Get $get): bool => (bool) $get('li_on'))
                        ->required(fn (Get $get): bool => (bool) $get('li_on')),
                    Textarea::make('li_caption')
                        ->label('LinkedIn text (empty = the main caption)')
                        ->rows(6)
                        ->live(debounce: 500)
                        ->hint(fn (?string $state, Get $get): string => self::linkedInCount(filled($state) ? $state : (string) $get('caption')))
                        ->visible(fn (Get $get): bool => (bool) $get('li_on')),
                    TextInput::make('li_title')
                        ->label('Document title')
                        ->helperText('LinkedIn shows it on the document. Up to 100 characters.')
                        ->maxLength(100)
                        ->visible(fn (Get $get): bool => $get('li_on') && $get('li_type') === PostType::LinkedInDocument->value)
                        ->required(fn (Get $get): bool => $get('li_on') && $get('li_type') === PostType::LinkedInDocument->value),
                ]),
            // Website posts (SM-012): on a new post here; on a saved post with the "Show on website" button.
            Section::make('Show on website')
                ->description('Nothing goes to a website unless you tick it. The post goes there once it is live. Not part of the post, so it never changes its approval.')
                ->collapsible()
                ->visible(fn (?Post $record): bool => $record === null)
                ->schema([
                    CheckboxList::make('website_ids')
                        ->label('Websites')
                        ->options(fn (): array => Filament::getTenant()?->websites()->orderBy('id')->pluck('name', 'id')->all() ?? []),
                    Textarea::make('website_caption')->label('Website caption (empty = the post caption without hashtags)')->rows(3)->maxLength(600),
                    TextInput::make('website_alt')->label('Picture description (empty = a standard one)')->maxLength(250),
                    Toggle::make('website_ai')->label('Picture made with AI and shows a person'),
                ]),
            View::make('filament.posts.preview')
                ->visible(fn (?Post $record): bool => $record !== null),
            View::make('filament.posts.sending')
                ->visible(fn (?Post $record): bool => $record !== null),
            View::make('filament.posts.websites')
                ->visible(fn (?Post $record): bool => $record !== null),
            View::make('filament.posts.history')
                ->visible(fn (?Post $record): bool => $record !== null),
        ]);
    }

    /** @return array{0: array, 1: array} the post's own data, and the network versions' fields */
    public static function splitTargets(array $data): array
    {
        $targets = array_intersect_key($data, array_flip(self::TARGET_FIELDS));

        return [array_diff_key($data, $targets), $targets];
    }

    public static function fillTargets(Post $post): array
    {
        $facebook = $post->targets()->where('network', Network::FacebookPage)->first();
        $instagram = $post->targets()->where('network', Network::Instagram)->first();
        $linkedin = $post->targets()->where('network', Network::LinkedInOrganization)->first();

        return [
            'fb_on' => $facebook !== null,
            'fb_type' => $facebook?->type?->value,
            'fb_caption' => $facebook?->caption,
            'fb_link' => $facebook?->link,
            'ig_on' => $instagram !== null,
            'ig_type' => $instagram?->type?->value,
            'ig_caption' => $instagram?->caption,
            'li_on' => $linkedin !== null,
            'li_type' => $linkedin?->type?->value,
            'li_caption' => $linkedin?->caption,
            'li_title' => $linkedin?->title,
        ];
    }

    public static function saveTargets(Post $post, array $data): void
    {
        $versions = [
            [Network::FacebookPage, 'fb', true],
            [Network::Instagram, 'ig', false],
            [Network::LinkedInOrganization, 'li', false],
        ];
        foreach ($versions as [$network, $key, $hasLink]) {
            if (empty($data["{$key}_on"]) || blank($data["{$key}_type"] ?? null)) {
                foreach ($post->targets()->where('network', $network)->get() as $gone) {
                    // A prepared LinkedIn upload is forgotten first; nothing is public before the post time.
                    if ($network === Network::LinkedInOrganization) {
                        app(TargetCleanup::class)->release($gone);
                    }
                    $gone->delete();
                }

                continue;
            }
            $account = ConnectedAccount::query()
                ->where('brand_id', $post->brand_id)
                ->where('network', $network)
                ->whereIn('status', [AccountStatus::Connected, AccountStatus::Expiring])
                ->first();
            $post->targets()->updateOrCreate(['network' => $network], [
                'type' => $data["{$key}_type"],
                'caption' => blank($data["{$key}_caption"] ?? null) ? null : trim((string) $data["{$key}_caption"]),
                'link' => $hasLink && $data["{$key}_type"] === PostType::FacebookLink->value && filled($data['fb_link'] ?? null)
                    ? trim((string) $data['fb_link']) : null,
                'connected_account_id' => $account?->id,
            ] + ($network === Network::LinkedInOrganization ? [
                'title' => $data['li_type'] === PostType::LinkedInDocument->value && filled($data['li_title'] ?? null) ? trim((string) $data['li_title']) : null,
            ] : []));
        }
        $post->unsetRelation('targets');
    }

    /** @return array<int, string> */
    public static function searchLibrary(string $search): array
    {
        $words = array_filter(preg_split('/\s+/', trim($search)) ?: []);
        $query = MediaItem::query()->with('group')->where('brand_id', self::brand()->id)->attachable();
        foreach ($words as $word) {
            $query->where(fn ($q) => $q->where('relative_path', 'like', "%{$word}%")->orWhere('description', 'like', "%{$word}%"));
        }

        return $query->orderByDesc('mtime')->limit(50)->get()
            ->mapWithKeys(fn (MediaItem $item): array => [$item->id => self::label($item)])
            ->all();
    }

    public static function label(MediaItem $item): string
    {
        $facts = $item->kind->isVideo() && $item->duration !== null
            ? sprintf('%d:%02d', intdiv((int) round($item->duration), 60), (int) round($item->duration) % 60)
            : ($item->width ? "{$item->width}×{$item->height}" : '');

        return trim(($item->group?->name ?? '').' / '.$item->fileName().' ('.$item->kind->label().($facts !== '' ? ', '.$facts : '').')');
    }

    /**
     * LinkedIn's kind for the attached files: Document for 2 or more photos, Photo for 1 photo, Video for 1 video,
     * otherwise Text (spec §7.2).
     *
     * @param  array<array-key, mixed>  $items  the media repeater's rows
     */
    public static function defaultLinkedInType(array $items): string
    {
        $ids = array_filter(array_map(fn ($row): mixed => is_array($row) ? ($row['media_item_id'] ?? null) : null, $items));
        $media = MediaItem::query()->whereIn('id', $ids)->get();
        $videos = $media->filter(fn (MediaItem $m): bool => $m->kind->isVideo())->count();
        $photos = $media->filter(fn (MediaItem $m): bool => $m->kind->isImage())->count();

        return match (true) {
            $videos === 0 && $photos >= 2 => PostType::LinkedInDocument->value,
            $videos === 0 && $photos === 1 => PostType::LinkedInPhoto->value,
            $videos === 1 && $photos === 0 => PostType::LinkedInVideo->value,
            default => PostType::LinkedInText->value,
        };
    }

    /** "1,234 of 3,000 characters", counted as LinkedIn counts them (after the reserved characters are escaped). */
    public static function linkedInCount(string $text): string
    {
        $max = (int) config('smm.limits.linkedin.text.max_chars');

        return number_format(mb_strlen(LittleText::escape(trim($text)))).' of '.number_format($max).' characters (as LinkedIn counts them)';
    }

    private static function linkedInConnected(): bool
    {
        $brand = Filament::getTenant();

        return $brand !== null && ConnectedAccount::query()
            ->where('brand_id', $brand->getKey())
            ->where('network', Network::LinkedInOrganization)
            ->whereIn('status', [AccountStatus::Connected, AccountStatus::Expiring])
            ->exists();
    }

    private static function brand(): Brand
    {
        /** @var Brand $brand */
        $brand = Filament::getTenant();

        return $brand;
    }

    private static function zone(): string
    {
        return Filament::getTenant()?->timezone ?: (string) config('smm.display_timezone');
    }
}
