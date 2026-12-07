<?php

namespace App\Filament\Resources\NetworkPosts\Pages;

use App\Domain\Meta\MetaError;
use App\Domain\Websites\NetworkPostSync;
use App\Domain\Websites\WebsiteSender;
use App\Filament\Resources\NetworkPosts\NetworkPostResource;
use App\Models\Brand;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class ListNetworkPosts extends ListRecords
{
    protected static string $resource = NetworkPostResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        $notes = NetworkPostResource::overLimitNotes();
        $intro = 'Tick a post for a website and it appears there; untick it and it comes off. Nothing is ticked by itself.';

        return $notes === [] ? $intro : $intro.' '.implode(' ', $notes);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refreshFromMeta')
                ->label('Refresh from Meta')
                ->icon(Heroicon::OutlinedArrowPath)
                ->action(function (): void {
                    /** @var Brand $brand */
                    $brand = Filament::getTenant();
                    try {
                        $r = NetworkPostSync::make()->syncBrand($brand);
                    } catch (MetaError $e) {
                        Notification::make()->title('Could not read from Meta')->body($e->plain())->danger()->send();

                        return;
                    }
                    Notification::make()->title("Read from Meta: {$r['new']} new, {$r['updated']} updated, {$r['gone']} deleted")->success()->send();
                }),
            Action::make('sendNow')
                ->label('Send now')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->action(function (): void {
                    set_time_limit(0);
                    $s = WebsiteSender::make()->run();
                    Notification::make()
                        ->title("Websites: {$s['sent']} sent, {$s['removed']} taken off, {$s['failed']} failed")
                        ->status($s['failed'] > 0 ? 'warning' : 'success')
                        ->send();
                }),
        ];
    }
}
