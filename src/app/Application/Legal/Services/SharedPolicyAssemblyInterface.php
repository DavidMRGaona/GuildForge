<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\PolicyAssemblyAnswerDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;

/**
 * The assembled policy for the whole site (core#1286): each time it is a PHP process that asks every module, so only one
 * runs at a time, whoever asks and from however many tabs, and its answer serves everybody for a few seconds, a failure
 * included. Whoever shows or applies an assembled policy asks here.
 */
interface SharedPolicyAssemblyInterface
{
    /**
     * Never throws.
     *
     * @param  bool  $again  the person asked for a new one: only an answer that ends after this call will do
     * @param  int  $waitSeconds  how long to wait while somebody else puts it together, before answering that it is busy
     */
    public function get(bool $again = false, int $waitSeconds = 0): PolicyAssemblyAnswerDTO;

    /**
     * Something the policy is made of has changed: neither the last answer nor one being put together now serves whoever
     * asks from here on. Never throws. What was put together can still be found by its fingerprint.
     */
    public function forget(): void;

    /**
     * One put together a short while ago, by its fingerprint: how a part of a page hands it to another without the
     * browser saying what the policy is. Null when it is not kept any more or never was.
     */
    public function find(string $fingerprint): ?PolicyAssemblyDTO;
}
