<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalLabels;

final readonly class LegalLabelGroup
{
    /**
     * @param  list<LegalLabelRow>  $rows
     */
    public function __construct(
        public string $title,
        public array $rows,
    ) {}
}
