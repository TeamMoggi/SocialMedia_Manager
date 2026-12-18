<?php

namespace App\Filament\Resources\Posts;

use App\Domain\Posts\Approval;
use App\Domain\Posts\MediaRules;
use App\Enums\Network;
use App\Enums\PostState;
use App\Enums\TargetState;
use App\Filament\Resources\Posts\Pages\CreatePost;
use App\Filament\Resources\Posts\Pages\EditPost;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Filament\Resources\Posts\Schemas\PostForm;
use App\Models\Post;
use App\Models\PostTarget;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Posts: write once with a version per network, check against Meta's rules, and approve against the brand rules. */
class PostResource extends Resource
{
    /** The State filter's extra choice: approved and published on every network (not a stored state). */
    public const POSTED = 'posted';

    protected static ?string $model = Post::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static ?string $navigationLabel = 'Posts';

    protected static ?string $modelLabel = 'post';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return PostForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('scheduled_at')
                    ->label('Time')
                    ->dateTime('D j M Y, H:i')
                    ->timezone(fn (): string => Filament::getTenant()?->timezone ?: (string) config('smm.display_timezone'))
                    ->placeholder('No time yet')
                    ->sortable(),
                TextColumn::make('caption')->label('Caption')->limit(60)->placeholder('No caption yet')->wrap(),
                TextColumn::make('networks')
                    ->label('Networks')
                    ->state(fn (Post $record): array => self::sendingSummary($record))
                    ->badge(),
                TextColumn::make('state')
                    ->label('State')
                    ->badge()
                    ->formatStateUsing(fn (Post $record, PostState $state): string => $record->isPosted() ? 'Posted' : $state->getLabel())
                    ->color(fn (Post $record, PostState $state): string => $record->isPosted() ? 'info' : $state->getColor()),
                TextColumn::make('red_checks')
                    ->label('Red checks')
                    // A posted post has nothing left to check (its time has passed, which is no fault).
                    ->state(fn (Post $record): int => $record->isPosted() ? 0
                        : count(array_filter(app(Approval::class)->problems($record), fn ($p) => $p->blocks())))
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'success'),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('State')
                    ->options([
                        PostState::Draft->value => PostState::Draft->getLabel(),
                        PostState::AwaitingApproval->value => PostState::AwaitingApproval->getLabel(),
                        PostState::Approved->value => PostState::Approved->getLabel(),
                        self::POSTED => 'Posted',
                    ])
                    // Approved and Posted do not overlap: Approved is what is still to go out on some network.
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        self::POSTED => $query->posted(),
                        PostState::Approved->value => $query->approvedNotPosted(),
                        default => $query->where('state', $data['value']),
                    }),
            ])
            ->recordActions([EditAction::make()->label('Open')])
            ->defaultSort('scheduled_at')
            ->emptyStateHeading('No posts yet')
            ->emptyStateDescription('Press "New post" to write one. Nothing is sent before you approve it.');
    }

    /** @return list<string> each network and where its sending stands, for example "Facebook: Published" */
    public static function sendingSummary(Post $post): array
    {
        $linkedInWaiting = app(Approval::class)->linkedInWaiting($post);

        return $post->targets
            ->sortBy(fn (PostTarget $t): string => $t->network->value)
            ->map(fn (PostTarget $t): string => match ($t->network) {
                Network::FacebookPage => 'Facebook',
                Network::LinkedInOrganization => 'LinkedIn',
                default => 'Instagram',
            }.match (true) {
                $t->network === Network::LinkedInOrganization && $linkedInWaiting => ': waiting for approval',
                $t->state === TargetState::Waiting => '',
                default => ': '.$t->state->label(),
            })
            ->values()
            ->all();
    }

    public static function hasBlocks(Post $post): bool
    {
        return MediaRules::hasBlock(app(Approval::class)->problems($post));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPosts::route('/'),
            'create' => CreatePost::route('/create'),
            'edit' => EditPost::route('/{record}/edit'),
        ];
    }
}
