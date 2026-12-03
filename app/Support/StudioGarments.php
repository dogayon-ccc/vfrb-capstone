<?php

namespace App\Support;

use App\Services\ReferenceValidator;

// Garment names the Design Studio can submit, with the role each one plays in an order.
// Studio-only names come from the Studio catalog; an approved_set_pairs row is still required for every set.
final class StudioGarments
{
    public const STUDIO_TOPS = [
        'Mandarin Blouse', 'Barong Shirt', 'Peplum Top', 'Open-Front Blazer', 'Asymmetric Collar Blouse',
        'Belted Tunic Blouse', 'Jack Shirt', 'Short-Sleeve Notch Jacket',
    ];

    public const STUDIO_BOTTOMS = ['Pantsuit Trousers', 'Jogger Scrub Pants', "Men's Slacks", 'Creased Trousers', 'Midi Pencil Skirt'];

    public const STUDIO_FULL = ['Maternity Tunic Dress', 'Belted Shift Dress'];

    public static function tops(): array
    {
        return [...ReferenceValidator::TOPS, ...self::STUDIO_TOPS];
    }

    public static function bottoms(): array
    {
        return [...ReferenceValidator::BOTTOMS, ...self::STUDIO_BOTTOMS];
    }

    public static function full(): array
    {
        return [...ReferenceValidator::ONE_PIECE, ...self::STUDIO_FULL];
    }

    /** top | bottom | full, or null for a name the server does not know. */
    public static function role(string $garment): ?string
    {
        return match (true) {
            in_array($garment, self::tops(), true) => 'top',
            in_array($garment, self::bottoms(), true) => 'bottom',
            in_array($garment, self::full(), true) => 'full',
            default => null,
        };
    }
}
