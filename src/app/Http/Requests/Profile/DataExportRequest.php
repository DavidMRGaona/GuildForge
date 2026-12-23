<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\PersonalData\Exports\DataExportRefusal;
use App\Http\Controllers\Auth\DataExportController;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Asking for a copy of the account's data (core#1058): the current password always; a code too when
 * two-factor authentication is on, which the controller decides once the password is right, so a wrong
 * one never uses up a code. An administrator looking at the account is refused before anything is
 * checked: the answer must not tell whether a password is the person's.
 */
final class DataExportRequest extends FormRequest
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
            'code' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function code(): string
    {
        return $this->string('code')->trim()->toString();
    }

    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(DataExportController::refusal(DataExportRefusal::Impersonating));
    }
}
