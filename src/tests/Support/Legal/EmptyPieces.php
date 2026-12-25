<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;

/**
 * What a module left half done declares: a class of the contract that says nothing (core#1312).
 */
final class EmptyPieces extends AbstractPrivacyPolicyPieces {}
