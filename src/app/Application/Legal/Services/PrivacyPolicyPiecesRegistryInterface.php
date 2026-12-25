<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

/**
 * The classes with the pieces of the privacy policy that the enabled modules offer (core#1278). A
 * singleton filled while the modules boot: it keeps classes, never instances, so no request's state reaches
 * another. What reads them is PrivacyPolicyPiecesReaderInterface, which checks them.
 */
interface PrivacyPolicyPiecesRegistryInterface
{
    /**
     * @param  class-string  $class  a PrivacyPolicyPiecesInterface
     */
    public function register(string $class, string $module): void;

    /**
     * @param  array<class-string>  $classes
     */
    public function registerMany(array $classes, string $module): void;

    /**
     * What the module says cannot be trusted: its hook threw (`hook`), or it offers pieces and says it
     * keeps nothing about people (`contradiction`), or it says so and offers personal data sources
     * (`sources_contradiction`, core#1322).
     */
    public function markUnreadable(string $module, string $reason = 'hook'): void;

    /** The module runs, offers no piece and does not say it keeps nothing about people */
    public function markUndeclared(string $module): void;

    public function unregisterModule(string $module): void;

    /**
     * @return array<class-string, string> class => module
     */
    public function classes(): array;

    /**
     * @return array<string, string> module => reason
     */
    public function markedUnreadable(): array;

    /**
     * @return list<string> modules, sorted
     */
    public function undeclared(): array;
}
