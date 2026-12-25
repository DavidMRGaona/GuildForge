<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\KeptPolicyPiecesSetDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use Throwable;

/**
 * Where the copies of what the modules said in the privacy policy are (core#1288), one per module with the
 * version that said it. A copy lives while the module is installed or is noted as uninstalled leaving data
 * (UninstalledModulesInterface): the module manager and PolicyPiecesKeeperInterface see to it, and nobody
 * else writes here.
 */
interface KeptPolicyPiecesInterface
{
    /**
     * Never throws. What is stored is checked again whole, with the rules of the pieces a module offers: it
     * comes from the database, and the policy draws it as HTML. A copy that breaks any rule is unreadable, and
     * so is every module asked for when the copies cannot be read, each warned once a day.
     *
     * @param  list<string>  $modules
     */
    public function read(array $modules): KeptPolicyPiecesSetDTO;

    /**
     * Throws when the copies cannot be read, so whoever is about to delete a module's files stops first.
     *
     * @throws Throwable
     */
    public function assertAvailable(): void;

    /**
     * Only with pieces already checked (PiecesBuilder). Answers whether anything changed.
     */
    public function keep(PolicyPiecesDTO $pieces, string $version): bool;

    /**
     * Notes, on the copy a module has, that this version of it could run (core#1319). Without a copy it does
     * nothing: there is no text whose version would have to be told apart.
     */
    public function noteThatRan(string $module, string $version): void;

    /**
     * Answers whether there was a copy.
     */
    public function forget(string $module): bool;
}
