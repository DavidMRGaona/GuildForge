<?php

declare(strict_types=1);

namespace App\Infrastructure\Proposals\Services;

use App\Application\Proposals\Contracts\EventProposalRequestInterface;
use App\Application\Proposals\DTOs\ProposalRequestFieldDTO;
use App\Application\Proposals\Services\EventProposalRequestRegistryInterface;
use App\Domain\Proposals\Enums\ProposalRequestFieldType;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventProposalRequestModel;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * What people wrote in the module requests of their event proposals (core#1198), to hand it over
 * and to take it away. The type each module declares for a field decides: a yes or no, a number and
 * an option of a list say what was asked for and stay, a text may say anything. Whatever cannot be
 * recognised (its module is not running or offers no fields now, a field or an option that is gone,
 * a type added later, a value that is not of its type) counts as text: better to lose what was asked
 * for than to keep a phone number.
 */
final readonly class ProposalRequestTexts
{
    private const int CHUNK = 200;

    public function __construct(private EventProposalRequestRegistryInterface $registry) {}

    /**
     * The texts of the requests of one event, by the label of their field. A request without any is
     * left out; $label is null when its module is not running.
     *
     * @return list<array{label: ?string, requested: array<string, string>, approved: array<string, string>}>
     */
    public function of(string $eventId): array
    {
        $texts = [];

        foreach (EventProposalRequestModel::query()->where('event_id', $eventId)->orderBy('request_key')->get() as $row) {
            $request = $this->registry->request($row->request_key);
            $fields = $this->fieldsOf($request);
            $requested = $this->textsIn($row->requested_values, $fields);
            $approved = $this->textsIn($row->approved_values ?? [], $fields);

            if ($requested !== [] || $approved !== []) {
                $texts[] = ['label' => $this->labelOf($request), 'requested' => $requested, 'approved' => $approved];
            }
        }

        return $texts;
    }

    /**
     * Empties the texts of the requests of some events. Every field stays, null when it was
     * emptied, as an empty one is stored.
     *
     * @param  Builder<EventModel>  $events
     * @param  bool  $dryRun  only counts them
     * @return int how many requests held any
     */
    public function forget(Builder $events, bool $dryRun = false): int
    {
        $forgotten = 0;

        EventProposalRequestModel::query()
            ->select('id')
            ->whereIn('event_id', $events->select('id'))
            ->chunkById(self::CHUNK, function (iterable $rows) use (&$forgotten, $dryRun): void {
                foreach ($rows as $row) {
                    $forgotten += $this->forgetOne($row->id, $dryRun) ? 1 : 0;
                }
            });

        return $forgotten;
    }

    /**
     * What forget() would empty without knowing it to be a text, by request key: the names of the
     * fields, never what they hold. It may be the space or the places somebody asked for.
     *
     * @param  Builder<EventModel>  $events
     * @return array<string, list<string>>
     */
    public function unrecognisedIn(Builder $events): array
    {
        $unrecognised = [];

        EventProposalRequestModel::query()
            ->whereIn('event_id', $events->select('id'))
            ->chunkById(self::CHUNK, function (iterable $rows) use (&$unrecognised): void {
                foreach ($rows as $row) {
                    $fields = $this->fieldsOf($this->registry->request($row->request_key));

                    foreach ([$row->requested_values, $row->approved_values ?? []] as $values) {
                        foreach ($values as $name => $value) {
                            $field = $fields[$name] ?? null;

                            if ($field?->type !== ProposalRequestFieldType::Text && $this->mayBeText($field, $value)) {
                                $unrecognised[$row->request_key][$name] = (string) $name;
                            }
                        }
                    }
                }
            });

        ksort($unrecognised);

        return array_map(array_values(...), $unrecognised);
    }

    private function forgetOne(string $id, bool $dryRun): bool
    {
        return DB::transaction(function () use ($id, $dryRun): bool {
            $row = EventProposalRequestModel::query()->lockForUpdate()->find($id);

            if (! $row instanceof EventProposalRequestModel) {
                return false;
            }

            $fields = $this->fieldsOf($this->registry->request($row->request_key));
            $requested = $this->withoutTexts($row->requested_values, $fields);
            $approved = $row->approved_values === null ? null : $this->withoutTexts($row->approved_values, $fields);

            if ($requested === $row->requested_values && $approved === $row->approved_values) {
                return false;
            }

            return $dryRun || $row->forceFill(['requested_values' => $requested, 'approved_values' => $approved])->save();
        });
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, ProposalRequestFieldDTO>  $fields
     * @return array<string, string>
     */
    private function textsIn(array $values, array $fields): array
    {
        $texts = [];

        foreach ($values as $name => $value) {
            $field = $fields[$name] ?? null;

            if (! $this->mayBeText($field, $value)) {
                continue;
            }

            // Most likely the option of a list whose module is not running: it means nothing to anybody
            if (! $field instanceof ProposalRequestFieldDTO && Str::isUuid($value)) {
                continue;
            }

            $label = $field instanceof ProposalRequestFieldDTO ? $field->label : __('personal_data.sources.proposals.fields.request_text');
            $text = is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
            $texts[$label] = isset($texts[$label]) ? $texts[$label].', '.$text : $text;
        }

        return $texts;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, ProposalRequestFieldDTO>  $fields
     * @return array<string, mixed>
     */
    private function withoutTexts(array $values, array $fields): array
    {
        foreach ($values as $name => $value) {
            if ($this->mayBeText($fields[$name] ?? null, $value)) {
                $values[$name] = null;
            }
        }

        return $values;
    }

    private function mayBeText(?ProposalRequestFieldDTO $field, mixed $value): bool
    {
        // A yes or no tells nothing of anybody, whatever its field is
        if ($value === null || $value === '' || is_bool($value)) {
            return false;
        }

        return match ($field?->type) {
            ProposalRequestFieldType::Number => ! is_int($value),
            // An id outlives its option (a space that closed) and tells nothing of anybody
            ProposalRequestFieldType::Select => ! is_string($value) || (! array_key_exists($value, $field->options) && ! Str::isUuid($value)),
            default => true,
        };
    }

    /**
     * By name; none when the module is not running or its fields cannot be read.
     *
     * @return array<string, ProposalRequestFieldDTO>
     */
    private function fieldsOf(?EventProposalRequestInterface $request): array
    {
        $fields = [];

        foreach ($this->ask($request, static fn (EventProposalRequestInterface $asked): array => $asked->fields()) ?? [] as $field) {
            $fields[$field->name] = $field;
        }

        return $fields;
    }

    private function labelOf(?EventProposalRequestInterface $request): ?string
    {
        return $this->ask($request, static fn (EventProposalRequestInterface $asked): string => $asked->label());
    }

    /**
     * @template T
     *
     * @param  Closure(EventProposalRequestInterface): T  $question
     * @return T|null
     */
    private function ask(?EventProposalRequestInterface $request, Closure $question): mixed
    {
        if (! $request instanceof EventProposalRequestInterface) {
            return null;
        }

        try {
            return $question($request);
        } catch (Throwable $exception) {
            // The class only: a message may carry what somebody wrote
            Log::warning('[Proposals] A module request could not say what its fields are; every value counts as text.', [
                'request' => $request::class,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }
}
