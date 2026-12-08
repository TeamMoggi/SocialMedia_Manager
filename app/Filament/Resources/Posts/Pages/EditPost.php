<?php

namespace App\Filament\Resources\Posts\Pages;

use App\Domain\Posts\Approval;
use App\Domain\Posts\ApprovalRefused;
use App\Domain\Websites\Picks;
use App\Enums\Network;
use App\Enums\PostState;
use App\Filament\Resources\Posts\PostResource;
use App\Filament\Resources\Posts\Schemas\PostForm;
use App\Models\Activity;
use App\Models\Post;
use App\Models\WebsitePick;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class EditPost extends EditRecord
{
    protected static string $resource = PostResource::class;

    /** The whole save (post, versions, photos and videos) is one database transaction: it succeeds or changes nothing. */
    protected ?bool $hasDatabaseTransactions = true;

    private array $targetData = [];

    /** A changed time, applied through Approval::reschedule (the same rules and log as the calendar). */
    private ?array $timeChange = null;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $data + PostForm::fillTargets($this->post());
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        [$data, $this->targetData] = PostForm::splitTargets($data);

        $this->timeChange = null;
        if (array_key_exists('scheduled_at', $data)) {
            $new = blank($data['scheduled_at']) ? null : CarbonImmutable::parse((string) $data['scheduled_at'], (string) config('app.timezone'))->utc();
            $old = $this->post()->scheduled_at;
            if (! ($new === null && $old === null) && ! ($new !== null && $old !== null && $new->equalTo($old))) {
                $this->timeChange = [$new];
            }
            unset($data['scheduled_at']);
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $post = $this->post();
        $approved = $post->state === PostState::Approved;
        $hadLinkedIn = $post->targets()->where('network', Network::LinkedInOrganization)->exists();
        PostForm::saveTargets($post, $this->targetData);
        $hasLinkedIn = $post->targets()->where('network', Network::LinkedInOrganization)->exists();
        // The LinkedIn version has its own approval: adding or removing it never touches the post's approval.
        if ($approved && $hasLinkedIn !== $hadLinkedIn) {
            Activity::record($post->brand, $post, $hasLinkedIn ? 'LinkedIn version added, waiting for approval' : 'LinkedIn version removed', [], $this->who());
        }
        if ($this->timeChange !== null) {
            [$new] = $this->timeChange;
            if ($new === null) {
                $post->update(['scheduled_at' => null]);
                Activity::record($post->brand, $post, 'time removed', [], $this->who());
                app(Approval::class)->withdraw($post->fresh(), $this->who(), 'the time was removed');
            } else {
                app(Approval::class)->reschedule($post->fresh(), $new, $this->who());
            }
        }
        if (app(Approval::class)->reopenIfChanged($post->fresh(), $this->who())) {
            Notification::make()->title('The post changed, so it needs your approval again')->warning()->send();
        }
        $this->getRecord()->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('submit')
                ->label('Send for approval')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->visible(fn (): bool => $this->post()->state === PostState::Draft)
                ->action(function (): void {
                    app(Approval::class)->submit($this->post(), $this->who());
                    $this->getRecord()->refresh();
                    Notification::make()->title('Sent for approval')->success()->send();
                }),
            Action::make('approve')
                ->label('Approve')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (): bool => in_array($this->post()->state, [PostState::Draft, PostState::AwaitingApproval], true))
                ->disabled(fn (): bool => PostResource::hasBlocks($this->post()))
                ->tooltip(fn (): ?string => PostResource::hasBlocks($this->post()) ? 'Fix the red checks below first.' : null)
                ->modalHeading('Approve this post')
                ->modalDescription('Approves the post as last saved. Nothing is published until its time.')
                ->modalSubmitActionLabel('Approve')
                ->schema(fn (): array => [$this->checklistField()])
                ->action(function (array $data, Action $action): void {
                    try {
                        app(Approval::class)->approve($this->post(), (array) $data['ticked'], $this->who());
                    } catch (ApprovalRefused $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }
                    $this->getRecord()->refresh();
                    Notification::make()->title('Approved')->success()->send();
                }),
            Action::make('approveLinkedIn')
                ->label('Approve LinkedIn version')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (): bool => $this->linkedInWaiting())
                ->modalHeading('Approve the LinkedIn version')
                ->modalDescription('Approves the LinkedIn version as last saved. The rest of the post stays as it is. Nothing is published until its time.')
                ->modalSubmitActionLabel('Approve LinkedIn version')
                ->schema(fn (): array => [$this->checklistField()])
                ->action(function (array $data, Action $action): void {
                    try {
                        app(Approval::class)->approveLinkedIn($this->post(), (array) $data['ticked'], $this->who());
                    } catch (ApprovalRefused $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }
                    $this->getRecord()->refresh();
                    Notification::make()->title('LinkedIn version approved')->success()->send();
                }),
            Action::make('withdraw')
                ->label('Withdraw approval')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->visible(fn (): bool => $this->post()->state === PostState::Approved)
                ->requiresConfirmation()
                ->action(function (): void {
                    app(Approval::class)->withdraw($this->post(), $this->who(), 'withdrawn by you');
                    $this->getRecord()->refresh();
                    Notification::make()->title('Approval withdrawn')->success()->send();
                }),
            Action::make('showOnWebsite')
                ->label('Show on website')
                ->icon(Heroicon::OutlinedGlobeAlt)
                ->color('gray')
                ->modalHeading('Show on website')
                ->modalDescription('Pick the websites for this post. It goes there once it is live (the site needs its link). These details are not part of the post, so its approval stays as it is.')
                ->fillForm(fn (): array => $this->websiteFormData())
                ->schema(fn (): array => [
                    CheckboxList::make('websites')
                        ->label('Websites')
                        ->options(fn (): array => $this->post()->brand->websites()->orderBy('id')->pluck('name', 'id')->all()),
                    Textarea::make('website_caption')->label('Website caption (empty = the post caption without hashtags)')->rows(3)->maxLength(600),
                    TextInput::make('website_alt')->label('Picture description (empty = a standard one)')->maxLength(250),
                    Toggle::make('website_ai')->label('Picture made with AI and shows a person'),
                ])
                ->action(function (array $data): void {
                    $post = $this->post();
                    $ids = array_map('intval', (array) ($data['websites'] ?? []));
                    $row = Picks::liveRow($post);
                    if ($row !== null) {
                        foreach ($post->brand->websites as $site) {
                            $current = (bool) $row->picks()->where('website_id', $site->id)->value('wanted');
                            if ($current !== in_array($site->id, $ids, true)) {
                                Picks::set($row, $site, ! $current, $this->who());
                            }
                        }
                        Picks::details($row, $data['website_caption'] ?? null, $data['website_alt'] ?? null, (bool) ($data['website_ai'] ?? false), $this->who());
                    } else {
                        Picks::setForPost($post, $ids, $this->who());
                        $post->update([
                            'website_caption' => filled($data['website_caption'] ?? null) ? trim($data['website_caption']) : null,
                            'website_alt' => filled($data['website_alt'] ?? null) ? trim($data['website_alt']) : null,
                            'website_ai' => (bool) ($data['website_ai'] ?? false),
                        ]);
                    }
                    $this->getRecord()->refresh();
                    Notification::make()->title('Website choice saved')->body(Picks::stateLine($post->fresh()))->success()->send();
                }),
            DeleteAction::make()
                ->before(function (Post $record): void {
                    Activity::record($record->brand, null, 'post deleted', ['caption' => Str::limit((string) $record->caption, 80)], $this->who());
                }),
        ];
    }

    private function checklistField(): CheckboxList
    {
        return CheckboxList::make('ticked')
            ->label('Brand rules: tick each one you have checked')
            ->options(fn (): array => array_combine($rules = $this->post()->brand->approvalChecklist(), $rules))
            ->required()
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                $rules = $this->post()->brand->approvalChecklist();
                if (count(array_intersect((array) $value, $rules)) !== count($rules)) {
                    $fail('Tick every brand rule before approving.');
                }
            });
    }

    private function linkedInWaiting(): bool
    {
        return app(Approval::class)->linkedInWaiting($this->post()->fresh());
    }

    private function websiteFormData(): array
    {
        $post = $this->post();
        $row = Picks::liveRow($post);
        $picks = $row !== null ? $row->picks() : WebsitePick::query()->where('post_id', $post->id);

        return [
            'websites' => $picks->where('wanted', true)->pluck('website_id')->all(),
            'website_caption' => $row !== null ? $row->website_caption : $post->website_caption,
            'website_alt' => $row !== null ? $row->alt : $post->website_alt,
            'website_ai' => (bool) ($row !== null ? $row->ai : $post->website_ai),
        ];
    }

    private function post(): Post
    {
        /** @var Post $post */
        $post = $this->getRecord();

        return $post;
    }

    private function who(): string
    {
        return auth()->user()?->name ?? 'owner';
    }
}
