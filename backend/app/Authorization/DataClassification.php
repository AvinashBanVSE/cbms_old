<?php

declare(strict_types=1);

namespace App\Authorization;

/** The approved classification and clearance vocabulary, independent of action grants. */
enum DataClassification: string
{
    case Normal = 'normal';
    case Sensitive = 'sensitive';

    public function covers(self $classification): bool
    {
        return $this === self::Sensitive || $classification === self::Normal;
    }
}
