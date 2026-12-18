<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

enum WeekPublicationStatus: string
{
    case Empty = 'empty';
    case Draft = 'draft';
    case ModifiedAfterPublish = 'modified_after_publish';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Empty => 'Nicht geplant',
            self::Draft => 'Entwurf - noch nicht freigegeben',
            self::ModifiedAfterPublish => 'Geaendert - Aenderungen nicht freigegeben',
            self::Published => 'Freigegeben',
        };
    }

    public function shortBadgeLabel(): string
    {
        return match ($this) {
            self::Empty => 'Leer',
            self::Draft => 'Entwurf',
            self::ModifiedAfterPublish => 'Unveroeffentlichte Aenderungen',
            self::Published => 'Freigegeben',
        };
    }

    public function isPublished(): bool
    {
        return $this === self::Published || $this === self::ModifiedAfterPublish;
    }

    public function hasUnpublishedChanges(): bool
    {
        return $this === self::Draft || $this === self::ModifiedAfterPublish;
    }
}
