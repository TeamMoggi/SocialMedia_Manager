<?php

namespace App\Filament\Resources\Posts\Pages;

use App\Domain\Websites\Picks;
use App\Filament\Resources\Posts\PostResource;
use App\Filament\Resources\Posts\Schemas\PostForm;
use App\Models\Activity;
use App\Models\Post;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreatePost extends CreateRecord
{
    protected static string $resource = PostResource::class;

    /** Creating the post, its versions and its copied photos and videos is one database transaction. */
    protected ?bool $hasDatabaseTransactions = true;

    /** The Facebook and Instagram versions from the form, saved after the post exists. */
    private array $targetData = [];

    /** The websites ticked in the "Show on website" section (SM-012), saved as picks after the post exists. */
    private array $websiteIds = [];

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        [$data, $this->targetData] = PostForm::splitTargets($data);
        $this->websiteIds = (array) ($data['website_ids'] ?? []);
        unset($data['website_ids']);
        foreach (['website_caption', 'website_alt'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? trim((string) $data[$field]) : null;
        }
        // The post belongs to the brand being worked in.
        $data['brand_id'] = Filament::getTenant()?->getKey();

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var Post $post */
        $post = $this->getRecord();
        PostForm::saveTargets($post, $this->targetData);
        if ($this->websiteIds !== []) {
            Picks::setForPost($post, $this->websiteIds, auth()->user()?->name ?? 'owner');
        }
        Activity::record($post->brand, $post, 'post created', [], auth()->user()?->name ?? 'owner');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
