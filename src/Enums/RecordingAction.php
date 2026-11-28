<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Enums;

use Illuminate\Support\Facades\Lang;

enum RecordingAction: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Moved = 'moved';
    case Archived = 'archived';
    case Discarded = 'discarded';
    case Restored = 'restored';
    case Recovered = 'recovered';
    case RolledBack = 'rolled_back';
    case LinksChanged = 'links_changed';

    /**
     * @return list<self>
     */
    public static function versionActions(): array
    {
        return [
            self::Created,
            self::Updated,
            self::RolledBack,
        ];
    }

    public function label(): string
    {
        return Lang::get("haztakki-recordings::actions.{$this->value}");
    }

    public function isVersion(): bool
    {
        return in_array($this, self::versionActions(), true);
    }
}
