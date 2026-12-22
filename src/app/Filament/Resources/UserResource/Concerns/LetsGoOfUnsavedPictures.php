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
                $this->askToChooseItAgain();
            }

            throw $exception;
        }

        if ($pictures->letGoOfUnsaved()) {
            $this->showSavedPicture();
            $this->askToChooseItAgain();
        }
    }

    /**
     * The form stays open after saving, and may name a file that is gone: the one a refused save had stored,
     * or one the account replaced since. Saved again, the account would be left with a picture that does not
     * exist.
     */
    private function showSavedPicture(): void
    {
        $saved = $this->savedAccount()?->avatar_public_id;

        // Filling the field asks the store whether the file exists
        if ($this->pictureInForm() !== $saved) {
            $this->form->fillPartially(['avatar_public_id' => $saved], ['avatar_public_id']);
        }

        $this->callHook('afterFill');
    }

    private function pictureInForm(): ?string
    {
        $picture = array_first((array) ($this->data['avatar_public_id'] ?? null));

        return is_string($picture) ? $picture : null;
    }

    private function askToChooseItAgain(): void
    {
        // The refusal of an anonymized account already says that nothing can be saved
        if ($this->savedAccount()?->anonymized_at !== null) {
            return;
        }

        Notification::make()
            ->title(__('filament.users.notifications.pictureNotSaved'))
            ->body(__('filament.users.notifications.pictureNotSavedBody'))
            ->warning()
            ->persistent()
            ->send();
    }

    private function savedAccount(): ?UserModel
    {
        return $this->record instanceof UserModel
            ? UserModel::withTrashed()->whereKey($this->record->getKey())->first()
            : null;
    }
}
