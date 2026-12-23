<?php

declare(strict_types=1);

namespace App\Infrastructure\Privacy;

use App\Application\Privacy\Services\RetentionPolicySettingsInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\InvalidRetentionSettingException;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionSetting;
use App\Infrastructure\Persistence\Eloquent\Models\PrivacyRetentionChangeModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Changes the retention periods (core#1056). The settings row is created empty first when missing
 * (a row without a value reads as the defaults), so even the first saves of a site lock it: two
 * saves at once never collide on its key nor record a wrong previous value. A period changed since
 * the caller read it is refused. The change history is written in the same transaction; the log
 * says who changed which period, never the values.
 */
final readonly class RetentionPolicySettings implements RetentionPolicySettingsInterface
{
    public function __construct(private RetentionSettingsStore $store) {}

    public function current(): array
    {
        try {
            return $this->store->read();
        } catch (RetentionPolicyUnavailableException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw RetentionPolicyUnavailableException::unreadable();
        }
    }

    public function save(array $settings, string $actorId, bool $riskAccepted, array $expected): array
    {
        $wanted = $this->checked($settings);

        $changed = DB::transaction(function () use ($wanted, $actorId, $riskAccepted, $expected): array {
            try {
                $current = $this->store->readForUpdate();
            } catch (RetentionPolicyUnavailableException $exception) {
                throw $exception;
            } catch (Throwable) {
                throw RetentionPolicyUnavailableException::unreadable();
            }

            $next = $current;
            foreach ($wanted as $value => [$key, $setting]) {
                $read = $expected[$value] ?? null;
                if (! $read instanceof RetentionSetting || $read->amount !== $current[$value]->amount || $read->enabled !== $current[$value]->enabled) {
                    throw InvalidRetentionSettingException::changedMeanwhile($key);
                }

                if ($setting->enabled) {
                    if ($key->shorteningErases() && $setting->isShorterThan($current[$value]) && ! $riskAccepted) {
                        throw InvalidRetentionSettingException::shorteningNotAccepted($key);
                    }

                    $next[$value] = $setting;

                    continue;
                }

                // Switched off: the stored amount waits for it to come back
                $next[$value] = new RetentionSetting($current[$value]->amount, false);
                if ($current[$value]->enabled && ! $riskAccepted) {
                    throw InvalidRetentionSettingException::disablingNotAccepted($key);
                }
            }

            $changed = [];
            foreach (RetentionPeriodKey::cases() as $key) {
                $before = $current[$key->value]->effectiveAmount();
                $after = $next[$key->value]->effectiveAmount();
                if ($before === $after) {
                    continue;
                }

                $changed[] = $key;
                PrivacyRetentionChangeModel::query()->create([
                    'period' => $key->value,
                    'previous_amount' => $before,
                    'new_amount' => $after,
                    'actor_id' => $actorId,
                ]);
            }

            if ($changed !== []) {
                $this->store->write($next);
            }

            return $changed;
        });

        foreach ($changed as $key) {
            Log::info('Retention period changed', ['actor_id' => $actorId, 'period' => $key->value]);
        }

        return $changed;
    }

    /**
     * Checked before anything is read: unknown periods, amounts out of bounds and switching off a
     * period that may not be.
     *
     * @param  array<string, RetentionSetting>  $settings
     * @return array<string, array{RetentionPeriodKey, RetentionSetting}>
     */
    private function checked(array $settings): array
    {
        $checked = [];
        foreach ($settings as $value => $setting) {
            $key = RetentionPeriodKey::tryFrom($value) ?? throw InvalidRetentionSettingException::unknownPeriod();

            if (! $setting->enabled && ! $key->canBeDisabled()) {
                throw InvalidRetentionSettingException::cannotBeDisabled($key);
            }

            if ($setting->enabled && ! $key->allows($setting->amount)) {
                throw InvalidRetentionSettingException::outOfBounds($key);
            }

            $checked[$key->value] = [$key, $setting];
        }

        return $checked;
    }
}
