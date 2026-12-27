<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;

/**
 * A copy of somebody's data ready to be handed over (core#1059). The file is already gone from the
 * server: only this open stream still reads it, once.
 */
final readonly class PersonalDataCopyDTO
{
    /**
     * @param  resource  $stream
     * @param  list<string>  $sourcesToReview  keys of the sources that could not tell whose something is
     * @param  bool|null  $told  whether the person was told by mail; null when it was not asked for
     * @param  int  $filesLeftOut  how many of the person's files did not fit (core#1155)
     */
    public function __construct(
        public mixed $stream,
        public int $bytes,
        public array $sourcesToReview,
        public ModulesLeftOutDTO $modules,
        public ?bool $told,
        public int $filesLeftOut = 0,
    ) {}
}
