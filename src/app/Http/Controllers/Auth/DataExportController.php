<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Application\PersonalData\DTOs\DataExportFileDTO;
use App\Application\PersonalData\Services\DataExportsInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\TwoFactor\Services\SecondFactorProof;
use App\Domain\PersonalData\Exceptions\DataExportRefusedException;
use App\Domain\PersonalData\Exports\DataExportRefusal;
use App\Domain\TwoFactor\Exceptions\TwoFactorException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Http\Requests\Profile\DataExportRequest;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Descargar mis datos» (core#1058) from the account settings. Asking takes the password and, with
 * two-factor authentication on, a code. Downloading takes the signed address and the session of the
 * account that asked: anybody else, an administrator impersonating it included, gets the 404 of a page
 * that does not exist, whatever failed.
 */
final class DataExportController extends Controller
{
    private const array NO_STORE = ['Cache-Control' => 'no-store, private'];

    private const int CHUNK_BYTES = 65536;

    public function __construct(
        private readonly DataExportsInterface $exports,
        private readonly SecondFactorProof $secondFactor,
        private readonly TimezoneServiceInterface $timezone,
    ) {}

    public function store(DataExportRequest $request): JsonResponse|Response
    {
        $userId = $this->userId($request);

        try {
            // Asked before the code, so a request that would be refused uses none up; decided again,
            // under the account's lock, when it is registered
            $availableAt = $this->exports->nextRequestAt($userId);
            if ($availableAt instanceof DateTimeImmutable) {
                throw DataExportRefusedException::tooSoon($availableAt);
            }

            $this->proveSecondFactor($userId, $request->code());
            $this->exports->request($userId);
        } catch (TwoFactorException) {
            // Whether a code is needed cannot be read: never taken as «it is not»
            return self::refusal(DataExportRefusal::Unavailable);
        } catch (DataExportRefusedException $exception) {
            return self::refusal(
                $exception->reason,
                $exception->availableAt instanceof DateTimeImmutable ? $this->timezone->format($exception->availableAt) : '',
            );
        }

        return response()->noContent();
    }

    public function download(Request $request, string $export): StreamedResponse|RedirectResponse
    {
        // Signing in from the mail's link gets here on an Inertia visit, which cannot take a file. Before
        // looking at anything, so the answer says nothing about the address
        if ($request->hasHeader('X-Inertia')) {
            return to_route('profile.show');
        }

        $file = $request->hasValidSignature() ? $this->exports->open($this->userId($request), $export) : null;

        if (! $file instanceof DataExportFileDTO) {
            abort(404);
        }

        if (! is_resource($file->stream)) {
            return to_route('profile.show')->with('error', __('personal_data.exports.file_gone'));
        }

        return $this->stream($file->stream, $file);
    }

    public static function refusal(DataExportRefusal $reason, string $when = ''): JsonResponse
    {
        $status = match ($reason) {
            DataExportRefusal::Impersonating => 403,
            DataExportRefusal::TooSoon => 409,
            DataExportRefusal::Unavailable => 503,
        };

        return response()->json(
            ['message' => __('personal_data.exports.refused.'.$reason->value, ['when' => $when]), 'reason' => $reason->value],
            $status,
            self::NO_STORE,
        );
    }

    /**
     * @throws ValidationException
     * @throws TwoFactorException
     */
    private function proveSecondFactor(string $userId, #[\SensitiveParameter] string $code): void
    {
        if (! $this->secondFactor->isRequired($userId)) {
            return;
        }

        if ($code === '') {
            throw ValidationException::withMessages(['code' => __('validation.required', ['attribute' => __('two_factor.panel.app_code')])]);
        }

        if (! $this->secondFactor->accepts($userId, $code)) {
            throw ValidationException::withMessages(['code' => __('two_factor.profile.invalid_code')]);
        }
    }

    /**
     * @param  resource  $stream
     */
    private function stream($stream, DataExportFileDTO $file): StreamedResponse
    {
        // The day it was prepared, and nothing of the person: the name stays in download lists
        $name = __('personal_data.exports.download_name').'-'.$this->timezone->format($file->readyAt, 'Y-m-d').'.zip';

        return new StreamedResponse(static function () use ($stream): void {
            while (! feof($stream)) {
                echo fread($stream, self::CHUNK_BYTES);
                flush();
            }

            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $file->bytes,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => KeepOutOfSearchEngines::VALUE,
            ...self::NO_STORE,
        ]);
    }

    private function userId(Request $request): string
    {
        /** @var UserModel $user */
        $user = $request->user();

        return (string) $user->id;
    }
}
