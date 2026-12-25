<?php

declare(strict_types=1);

namespace App\Application\Legal\Contracts;

use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;

/**
 * What a module says in the privacy policy about the personal data it keeps (core#1278). The text travels
 * with the module's version, so what the policy says and what the module does change together. The core
 * composes the policy with the pieces of the modules the site has, in a fixed order, and joins what
 * several modules list («mesas, torneos y reservas»).
 *
 * Modules return their classes from ModuleServiceProvider::registerPrivacyPolicyPieces(). A class is
 * built in each request or job that reads it, so it holds no state, and its answers are the same for
 * everybody: they never read the signed-in user, the session or the request. Texts are written in Spanish,
 * in the module's own class and not in its `lang/` files: the policy is assembled in Spanish only, whatever
 * the language of the request or the job that reads it (who needs another language writes their own text).
 * A module that keeps nothing about people says so with keepsNoPersonalData() and offers no piece.
 *
 * Anything a method returns that is not valid (a text too long, markup, a key that is not the module's,
 * a repeated key) makes the whole module unreadable, and so does a class with nothing in it: a module with a
 * part missing would keep a treatment quiet. Extend AbstractPrivacyPolicyPieces and override only what the module has.
 */
interface PrivacyPolicyPiecesInterface
{
    /**
     * The blocks of section 5 («Para qué usamos sus datos») this module explains.
     *
     * @return list<PolicyUseDTO>
     */
    public function uses(): array;

    /**
     * Lines the module adds to section 6 («Categorías de datos personales»).
     *
     * @return list<PolicyCategoryDTO>
     */
    public function categories(): array;

    /**
     * Items the module adds to section 7 («Plazo de conservación»), retention labels allowed.
     *
     * @return list<PolicyLineDTO>
     */
    public function retention(): array;

    /**
     * Items the module adds to section 8 («Destinatarios de los datos»).
     *
     * @return list<PolicyLineDTO>
     */
    public function recipients(): array;

    /**
     * Paragraphs the module adds to section 9 («Transferencias internacionales»).
     *
     * @return list<PolicyLineDTO>
     */
    public function transfers(): array;

    /**
     * Sentences the module adds to what happens when somebody leaves (section 10), besides the places
     * the core lists from PolicyListSlot::Places.
     *
     * @return list<PolicyLineDTO>
     */
    public function leaving(): array;

    /**
     * Phrases the module puts in the sentences of the core that list what several modules do.
     *
     * @return list<PolicyListItemDTO>
     */
    public function listItems(): array;
}
