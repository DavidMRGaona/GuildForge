<?php

declare(strict_types=1);

namespace App\Infrastructure\Privacy;

use App\Application\Services\SettingsServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionSetting;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Support\Str;
use JsonException;

/**
 * The retention periods as one settings row (core#1056):
 * `{"version":1,"periods":{"<key>":{"amount":<int>,"enabled":<bool>}}}`.
 *
 * Without the row, or with a row without a value, every period is its default, so each site
 * keeps its own choice and no migration writes one. A period missing from the row takes its
 * default too (a period added in a later version). Anything else it cannot trust (another version, a wrong type, an amount out of
 * bounds, a period switched off that may not be) makes the whole row malformed: never read
 * partly. It reads the table, never the cache: erasing data is decided on what it answers.
 */
final readonly class RetentionSettingsStore
{
    public const string SETTING_KEY = 'privacy_retention';

    private const int VERSION = 1;

    public function __construct(private SettingsServiceInterface $settings) {}

    /**
     * @return array<string, RetentionSetting>
     *
     * @throws RetentionPolicyUnavailableException when the row is malformed; any other failure (the database) is thrown as it is
     */
    public function read(): array
    {
        return $this->decode($this->settings->getStored(self::SETTING_KEY));
    }

    /**
     * The same read, locking the row until the transaction it runs in ends. A missing row is
     * created empty first (left alone when another save created it meanwhile), so there is always
     * a row to lock and two first saves never collide on its key.
     *
     * @return array<string, RetentionSetting>
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function readForUpdate(): array
    {
        $now = now();
        SettingModel::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'key' => self::SETTING_KEY,
            'value' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->decode(SettingModel::query()->where('key', self::SETTING_KEY)->lockForUpdate()->value('value'));
    }

    /**
     * A stored period this version does not know is kept as it is: a site that went back to an earlier
     * version finds its choice again, instead of a default that may erase more.
     *
     * @param  array<string, RetentionSetting>  $settings  every period, keyed by RetentionPeriodKey value
     *
     * @throws RetentionPolicyUnavailableException when the stored row is malformed
     */
    public function write(array $settings): void
    {
        $stored = $this->settings->getStored(self::SETTING_KEY);
        $periods = $stored === null ? [] : $this->storedPeriods($stored);
        foreach (RetentionPeriodKey::cases() as $key) {
            $setting = $settings[$key->value] ?? RetentionSetting::defaultFor($key);
            $periods[$key->value] = ['amount' => $setting->amount, 'enabled' => $setting->enabled];
        }

        $this->settings->set(self::SETTING_KEY, json_encode(['version' => self::VERSION, 'periods' => $periods], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, RetentionSetting>
     *
     * @throws RetentionPolicyUnavailableException
     */
    private function decode(mixed $stored): array
    {
        $periods = $stored === null ? [] : $this->storedPeriods($stored);

        $settings = [];
        foreach (RetentionPeriodKey::cases() as $key) {
            $settings[$key->value] = array_key_exists($key->value, $periods)
                ? $this->setting($key, $periods[$key->value])
                : RetentionSetting::defaultFor($key);
        }

        return $settings;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws RetentionPolicyUnavailableException
     */
    private function storedPeriods(mixed $stored): array
    {
        if (! is_string($stored)) {
            throw RetentionPolicyUnavailableException::malformed();
        }

        try {
            $document = json_decode($stored, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw RetentionPolicyUnavailableException::malformed();
        }

        if (! is_array($document) || ($document['version'] ?? null) !== self::VERSION || ! is_array($document['periods'] ?? null)) {
            throw RetentionPolicyUnavailableException::malformed();
        }

        // An empty object decodes as an empty list; a list with entries is not keyed by period
        if ($document['periods'] !== [] && array_is_list($document['periods'])) {
            throw RetentionPolicyUnavailableException::malformed();
        }

        return $document['periods'];
    }

    /**
     * @throws RetentionPolicyUnavailableException
     */
    private function setting(RetentionPeriodKey $key, mixed $entry): RetentionSetting
    {
        if (! is_array($entry) || ! is_int($entry['amount'] ?? null) || ! is_bool($entry['enabled'] ?? null)) {
            throw RetentionPolicyUnavailableException::malformed();
        }

        if (! $key->allows($entry['amount']) || (! $entry['enabled'] && ! $key->canBeDisabled())) {
            throw RetentionPolicyUnavailableException::malformed();
        }

        return new RetentionSetting($entry['amount'], $entry['enabled']);
    }
}
