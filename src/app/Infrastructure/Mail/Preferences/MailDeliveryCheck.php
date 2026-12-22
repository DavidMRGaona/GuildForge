<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Mail\Contracts\MailDeliveryRuleInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks every delivery rule whether a mail reaches a person. A rule that fails lets the mail
 * through, since missing a cancellation is worse than one reminder too many, except where mail
 * only goes to whoever asked for it (core#1071): there the answer is Unknown, which is not sent
 * and tells the daily digest to keep the notice. A clear no from another rule still wins.
 *
 * Asked inside a transaction, each rule runs in a savepoint (core#1085): on PostgreSQL a failed query
 * spoils the whole transaction, and the failure is swallowed here, so the caller would go on and lose
 * whatever it writes. One that takes the transaction with it (a lost connection) is not swallowed.
 */
final readonly class MailDeliveryCheck
{
    /**
     * @param  iterable<MailDeliveryRuleInterface>  $rules  Resolved when a mail is checked, so a rule tagged later counts too
     */
    public function __construct(
        private iterable $rules,
    ) {}

    public function ask(object $user, MailCategoryDTO $category, ?MailSubjectDTO $subject = null): MailDeliveryAnswer
    {
        // A category shown only on the site is never mailed (core#491)
        if (! $category->mail) {
            return MailDeliveryAnswer::Unwanted;
        }

        if ($category->isMandatory() || ! $user instanceof UserModel) {
            return MailDeliveryAnswer::Deliver;
        }

        $answer = MailDeliveryAnswer::Deliver;
        $level = DB::transactionLevel();

        foreach ($this->rules as $rule) {
            try {
                if (! $this->allows($rule, $user, $category, $subject)) {
                    return MailDeliveryAnswer::Unwanted;
                }
            } catch (Throwable $exception) {
                // The caller's transaction is gone: whatever it wrote next would be saved on its own
                if (DB::transactionLevel() < $level) {
                    throw $exception;
                }

                $message = $category->mailOffByDefault
                    ? 'A mail delivery rule failed; the mail, off by default, is not sent.'
                    : 'A mail delivery rule failed; the mail is sent.';
                Log::warning($message, [
                    'rule' => $rule::class,
                    'category' => $category->key,
                    'user_id' => $user->id,
                    'exception' => $exception,
                ]);

                if ($category->mailOffByDefault) {
                    $answer = MailDeliveryAnswer::Unknown;
                }
            }
        }

        return $answer;
    }

    private function allows(MailDeliveryRuleInterface $rule, UserModel $user, MailCategoryDTO $category, ?MailSubjectDTO $subject): bool
    {
        if (DB::transactionLevel() === 0) {
            return $rule->allows($user, $category, $subject);
        }

        return DB::transaction(static fn (): bool => $rule->allows($user, $category, $subject));
    }
}
