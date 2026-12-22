<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Concerns;

use App\Filament\Support\UploadedProfilePictures;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A picture chosen in the user form is stored before the account is saved: when it is not saved in the end
 * (roles refused, an error, the account anonymized meanwhile), the file goes (core#1095).
 */
trait LetsGoOfUnsavedPictures
{
    /**
     * @param  Closure(): void  $save  Filament's own, transaction included
     */
    private function withoutLeavingPictures(Closure $save): void
    {
        $pictures = app(UploadedProfilePictures::class);

        try {
            $save();
        } catch (Throwable $exception) {
            // The page of a refused field stays open; after any other error the browser keeps what it had
            if ($pictures->letGoOfUnsaved() && $exception instanceof ValidationException) {
                $this->showSavedPicture();
            }

            throw $exception;
        }

        if ($pictures->letGoOfUnsaved()) {
            $this->showSavedPicture();
        }
    }

    /**
     * The form of a refused save stays open and already names the file that goes: saved again, the account
     * would be left with a picture that does not exist.
     */
    private function showSavedPicture(): void
    {
        $account = $this->record instanceof UserModel
            ? UserModel::withTrashed()->whereKey($this->record->getKey())->first()
            : null;

        $this->form->fillPartially(['avatar_public_id' => $account?->avatar_public_id], ['avatar_public_id']);

        // The refusal of an anonymized account already says that nothing can be saved
        if ($account?->anonymized_at === null) {
            Notification::make()
                ->title(__('filament.users.notifications.pictureNotSaved'))
                ->body(__('filament.users.notifications.pictureNotSavedBody'))
                ->warning()
                ->persistent()
                ->send();
        }
    }
}
