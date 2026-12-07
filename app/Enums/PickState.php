<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Where one post stands on one website (SM-012). */
enum PickState: string implements HasLabel
{
    case Waiting = 'waiting';
    case OnSite = 'on_site';
    case Failed = 'failed';
    case Removing = 'removing';
    case Off = 'off';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'waiting',
            self::OnSite => 'on the site',
            self::Failed => 'failed',
            self::Removing => 'being taken off',
            self::Off => 'not on the site',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }
}
