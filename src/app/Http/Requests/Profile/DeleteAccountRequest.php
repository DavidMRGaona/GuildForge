<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Asking for one's own account to be deleted (core#1057): the current password and the box that says
 * what it means. The second factor's code is checked by the controller, after both, so a wrong
 * password never uses one up. Refused while impersonating before looking at anything typed.
 */
final class DeleteAccountRequest extends FormRequest
{
    public function authorize(ImpersonationContextInterface $impersonation): bool
    {
        return ! $impersonation->isActive();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password'],
            'confirmation' => ['accepted'],
            'code' => ['nullable', 'string', 'max:32'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['confirmation.accepted' => __('account_deletion.validation.confirmation')];
    }

    public function code(): string
    {
        return $this->string('code')->trim()->toString();
    }

    protected function failedAuthorization(): never
    {
        $reason = AccountDeletionRefusal::Impersonating;

        throw new HttpResponseException(response()->json(
            ['message' => __('account_deletion.refused.'.$reason->value), 'reason' => $reason->value],
            403,
            ['Cache-Control' => 'no-store, private'],
        ));
    }
}
