<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Domain\Legal\Text\LegalTextDiff;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Legal\Policy\AppliedPolicyComparison;
use App\Infrastructure\Legal\Policy\AppliedPolicyRecord;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use App\Infrastructure\Legal\Policy\PolicyCoreTexts;
use App\Infrastructure\Legal\Policy\PolicyWriter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What changed between the applied privacy policy and the one that would come out now, piece by piece (core#1287).
 */
final class AppliedPolicyComparisonTest extends TestCase
{
    /**
     * @param  array<string, string|array{string, PolicyTextOrigin, string}>  $modules  module => its text, or its text, origin and version
     * @param  list<PolicyGapDTO>  $gaps
     * @param  array<string, string>  $core
     */
    private static function policy(array $modules = ['forum' => 'Foro'], array $gaps = [], array $core = ['base' => 'a'], UsageMeasurementDTO $usage = new UsageMeasurementDTO, ?string $html = null, bool $modulesRead = true, bool $measurementRead = true): PolicyAssemblyDTO
    {
        $texts = [];
        $words = [];

        foreach ($modules as $module => $said) {
            [$text, $origin, $version] = is_array($said) ? $said : [$said, PolicyTextOrigin::Own, '1.0.0'];
            $texts[] = new PolicyModuleTextDTO($module, $origin, $version, hash('sha256', $text));
            $words[] = "<p>{$text}</p>";
        }

        $html ??= '<p>'.implode(' ', $core).'</p>'.implode('', $words).($usage->measured ? '<p>'.json_encode($usage).'</p>' : '');

        return new PolicyAssemblyDTO($html, $gaps, [], [], $modulesRead, measurementRead: $measurementRead, moduleTexts: $texts, coreTexts: $core, usage: $usage);
    }

    /**
     * @return list<string>|null each change as «kind module reason»
     */
    private function changes(PolicyAssemblyDTO $applied, PolicyAssemblyDTO $now, ?string $record = null): ?array
    {
        $changes = AppliedPolicyComparison::changes($applied->html, $record ?? AppliedPolicyRecord::encode($applied, new DateTimeImmutable), $now);

        return $changes === null ? null : array_map(
            static fn (PolicyChangeDTO $change): string => implode(' ', array_filter([$change->kind->value, $change->module, $change->reason?->value])),
            $changes,
        );
    }

    public function test_the_same_policy_has_changed_nothing(): void
    {
        $this->assertSame([], $this->changes(self::policy(), self::policy()));
    }

    public function test_it_says_which_modules_came_left_or_say_something_else(): void
    {
        $this->assertSame(
            ['module_added contacts', 'module_changed forum', 'module_removed surveys'],
            $this->changes(self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas']), self::policy(['contacts' => 'Contactos', 'forum' => 'Foro nuevo'])),
        );
    }

    public function test_another_version_with_the_same_text_is_no_change(): void
    {
        $this->assertSame([], $this->changes(self::policy(), self::policy(['forum' => ['Foro', PolicyTextOrigin::Own, '2.0.0']])));
    }

    public function test_a_module_turned_off_with_the_copy_of_what_it_said_is_no_change(): void
    {
        $this->assertSame([], $this->changes(self::policy(), self::policy(['forum' => ['Foro', PolicyTextOrigin::Kept, '1.0.0']])));
    }

    public function test_a_module_turned_off_with_only_the_general_text_of_the_site_is_no_change(): void
    {
        // What was applied is what the module said itself, closer to what it did
        $this->assertSame([], $this->changes(self::policy(), self::policy(['forum' => ['Reserva', PolicyTextOrigin::Reserve, '1.0.0']])));
    }

    public function test_a_module_that_starts_saying_its_own_text_is_a_change(): void
    {
        $this->assertSame(['module_changed forum'], $this->changes(self::policy(['forum' => ['Reserva', PolicyTextOrigin::Reserve, '1.0.0']]), self::policy()));
    }

    public function test_words_that_do_not_change_the_text_are_no_change(): void
    {
        // Another module already said the same phrase, so the policy reads the same
        $this->assertSame([], $this->changes(self::policy(html: '<p>Igual</p>'), self::policy(['contacts' => 'Contactos', 'forum' => 'Foro'], html: '<p>Igual</p>')));
    }

    public function test_the_text_of_the_site_is_told_apart_from_the_modules(): void
    {
        $this->assertSame(['site_text'], $this->changes(self::policy(), self::policy(core: ['base' => 'b'])));
        $this->assertSame(['module_added surveys', 'site_text'], $this->changes(self::policy(), self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas'], core: ['base' => 'b'])));
    }

    public function test_a_shared_block_that_comes_with_a_module_is_not_a_change_of_the_text_of_the_site(): void
    {
        $this->assertSame(['module_added surveys'], $this->changes(self::policy(), self::policy(['forum' => 'Foro', 'surveys' => 'Encuestas'], core: ['base' => 'a', 'places' => 'x'])));
    }

    public function test_a_change_of_order_or_joining_is_the_text_of_the_site(): void
    {
        $this->assertSame(['site_text'], $this->changes(self::policy(html: '<p>Uno</p><p>Dos</p>'), self::policy(html: '<p>Dos</p><p>Uno</p>')));
    }

    public function test_a_link_that_leads_elsewhere_is_a_change(): void
    {
        $this->assertSame(['site_text'], $this->changes(self::policy(html: '<p><a href="/a">Uno</a></p>'), self::policy(html: '<p><a href="/b">Uno</a></p>')));
    }

    /**
     * @return iterable<string, array{UsageMeasurementDTO, UsageMeasurementDTO, list<string>}>
     */
    public static function measurements(): iterable
    {
        $off = new UsageMeasurementDTO;
        $on = new UsageMeasurementDTO(measured: true);

        yield 'it starts' => [$off, $on, ['statistics_added']];
        yield 'it ends' => [$on, $off, ['statistics_removed']];
        yield 'more is measured' => [$on, new UsageMeasurementDTO(measured: true, heatmaps: true), ['statistics_changed']];
        yield 'the same' => [$on, $on, []];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('measurements')]
    public function test_the_statistics_are_a_change_of_their_own_and_never_of_the_text_of_the_site(UsageMeasurementDTO $then, UsageMeasurementDTO $now, array $expected): void
    {
        $this->assertSame($expected, $this->changes(self::policy(usage: $then), self::policy(usage: $now)));
    }

    public function test_a_module_left_without_text_or_that_cannot_be_read_is_told_even_with_the_same_text(): void
    {
        $gaps = [new PolicyGapDTO('dice', PolicyGapReason::NoText, false), new PolicyGapDTO('forum', PolicyGapReason::Unreadable, false, 'invalid', keptTextUsed: true)];

        $this->assertSame(['module_gap dice no_text', 'module_gap forum unreadable'], $this->changes(self::policy(), self::policy(gaps: $gaps)));
    }

    public function test_what_was_already_missing_when_it_was_applied_is_not_told_again(): void
    {
        $gaps = [new PolicyGapDTO('dice', PolicyGapReason::NoText, false)];

        $this->assertSame([], $this->changes(self::policy(gaps: $gaps), self::policy(gaps: $gaps)));
        $this->assertSame([], $this->changes(self::policy(gaps: $gaps), self::policy()));
    }

    public function test_a_module_is_told_once_when_its_text_changes_because_it_cannot_be_read(): void
    {
        $now = self::policy(['forum' => ['Reserva', PolicyTextOrigin::Reserve, '1.0.0']], [new PolicyGapDTO('forum', PolicyGapReason::Unreadable, true)]);

        $this->assertSame(['module_gap forum unreadable'], $this->changes(self::policy(), $now));
    }

    public function test_nothing_is_concluded_when_the_modules_or_the_measurement_cannot_be_read(): void
    {
        $this->assertNull($this->changes(self::policy(), self::policy([], modulesRead: false)));
        $this->assertNull($this->changes(self::policy(), self::policy(usage: new UsageMeasurementDTO(measured: true), measurementRead: false)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function incompleteRecords(): iterable
    {
        $record = json_decode(AppliedPolicyRecord::encode(self::policy(), new DateTimeImmutable), true);
        assert(is_array($record));

        yield 'none' => [''];
        yield 'not one' => ['{'];
        yield 'as written before core#1287' => [json_encode(array_diff_key($record, ['core' => 0, 'usage' => 0]), JSON_THROW_ON_ERROR)];
        yield 'without the modules' => [json_encode(['texts' => null] + $record, JSON_THROW_ON_ERROR)];
        yield 'with something that is not a fingerprint' => [json_encode(['core' => ['base' => 3]] + $record, JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('incompleteRecords')]
    public function test_without_the_whole_record_it_only_says_that_the_text_is_another(string $record): void
    {
        $this->assertSame(['unrecorded'], $this->changes(self::policy(), self::policy(['contacts' => 'Contactos']), $record));
        $this->assertSame([], $this->changes(self::policy(), self::policy(), $record));
    }

    public function test_each_change_has_a_key_of_what_there_is_now(): void
    {
        $keys = static fn (string $text): array => array_map(static fn (PolicyChangeDTO $change): string => $change->key(), AppliedPolicyComparison::changes('<p>Otra</p>', AppliedPolicyRecord::encode(self::policy(), new DateTimeImmutable), self::policy(['forum' => $text])) ?? []);

        $this->assertSame($keys('Foro nuevo'), $keys('Foro nuevo'));
        $this->assertNotSame($keys('Foro nuevo'), $keys('Foro más nuevo'));
    }

    public function test_the_fingerprints_of_the_core_are_only_of_the_blocks_the_site_has(): void
    {
        $bare = PolicyCoreTexts::fingerprints([], new UsageMeasurementDTO);
        $this->assertSame(['base'], array_keys($bare));

        $pieces = new PolicyPiecesDTO('tables', listItems: [new PolicyListItemDTO(PolicyListSlot::Places, 'mesas'), new PolicyListItemDTO(PolicyListSlot::Bookings, 'sus reservas')]);
        $with = PolicyCoreTexts::fingerprints([$pieces], new UsageMeasurementDTO(measured: true, errors: true));
        $this->assertSame(['base', 'places', 'bookings', 'places+bookings', 'statistics', 'statistics+errors'], array_keys($with));
        $this->assertSame($bare['base'], $with['base']);

        // Whatever the module says in the gap
        $other = new PolicyPiecesDTO('others', listItems: [new PolicyListItemDTO(PolicyListSlot::Places, 'torneos')]);
        $this->assertSame($with['places'], PolicyCoreTexts::fingerprints([$other], new UsageMeasurementDTO)['places']);
    }

    public function test_what_the_core_says_in_the_gap_of_a_use_is_a_part_of_its_own(): void
    {
        $use = static fn (string $data): PolicyUseDTO => new PolicyUseDTO('channels.posts', 'Canales', $data, 'Interés legítimo.', [PersonalDataLegalBasis::LegitimateInterests], 'No.', 'Un año.');
        $with = PolicyCoreTexts::parts([new PolicyPiecesDTO('channels', uses: [$use('Un anuncio cuando {{anunciado}}.')])], new UsageMeasurementDTO);

        $this->assertStringContainsString('publica un artículo', $with['announced_gap']);
        $this->assertArrayNotHasKey('announced_gap', PolicyCoreTexts::parts([new PolicyPiecesDTO('channels', uses: [$use('Un anuncio.')])], new UsageMeasurementDTO));
    }

    /**
     * @return iterable<string, array{list<PolicyListSlot>, bool, bool}>
     */
    public static function shapes(): iterable
    {
        $slots = PolicyListSlot::cases();

        foreach ([true, false] as $measured) {
            yield 'every slot'.($measured ? ', measured' : '') => [$slots, true, $measured];

            foreach ($slots as $i => $slot) {
                yield 'all but '.$slot->value.($measured ? ', measured' : '') => [array_values(array_filter($slots, static fn (PolicyListSlot $other): bool => $other !== $slot)), true, $measured];

                foreach (array_slice($slots, $i) as $other) {
                    yield $slot->value.' and '.$other->value.($measured ? ', measured' : '') => [array_unique([$slot, $other], SORT_REGULAR), false, $measured];
                }
            }
        }
    }

    /**
     * Whatever the real writer says of its own has to be in some part, or a change of it could go untold. A text of the
     * core that fails here needs a part in PolicyCoreTexts.
     *
     * @param  list<PolicyListSlot>  $slots
     */
    #[DataProvider('shapes')]
    public function test_every_text_the_writer_puts_of_its_own_is_in_some_part(array $slots, bool $announces, bool $measured): void
    {
        [$modules, $usage] = $this->shape($slots, $announces, $measured);

        $this->assertSame([], $this->outside(PolicyCoreTexts::parts($modules, $usage), (new PolicyWriter($modules, $usage))->write()));
    }

    public function test_a_text_of_the_core_outside_the_parts_would_be_found(): void
    {
        [$modules, $usage] = $this->shape(PolicyListSlot::cases(), true, true);
        $parts = PolicyCoreTexts::parts($modules, $usage);
        $written = (new PolicyWriter($modules, $usage))->write();

        $this->assertContains('algo publica un artículo', $this->outside(array_diff_key($parts, ['announced_gap' => 0]), $written));
        $this->assertSame(['un bloque nuevo que nadie apuntó'], $this->outside($parts, $written.'<p>Un bloque nuevo que nadie apuntó.</p>'));
    }

    /**
     * @param  list<PolicyListSlot>  $slots
     * @return array{list<PolicyPiecesDTO>, UsageMeasurementDTO}
     */
    private function shape(array $slots, bool $announces, bool $measured): array
    {
        $uses = $announces ? [new PolicyUseDTO('one.thing', 'Algo', 'Algo {{anunciado}}.', 'Algo.', [PersonalDataLegalBasis::Contract], 'Algo.', 'Algo.')] : [];
        $items = array_map(static fn (PolicyListSlot $slot): PolicyListItemDTO => new PolicyListItemDTO($slot, $slot->commonPhrase() ?? 'algo'), $slots);

        return [[new PolicyPiecesDTO('one', uses: $uses, listItems: array_values($items))], new UsageMeasurementDTO($measured, $measured, $measured, $measured)];
    }

    /**
     * What a policy says between punctuation marks and conjunctions that no part says.
     *
     * @param  array<string, string>  $parts
     * @return list<string>
     */
    private function outside(array $parts, string $html): array
    {
        $pieces = static fn (string $text): array => array_filter(array_map(trim(...), preg_split('/[.,:;()"]+|\s(?:y|e|o|u)\s/u', mb_strtolower(implode(' . ', LegalTextDiff::blocks($text)))) ?: []));

        return array_values(array_diff($pieces($html), $pieces(implode("\n", $parts))));
    }

    public function test_what_the_policy_was_made_of_travels_with_it(): void
    {
        $policy = self::policy(usage: new UsageMeasurementDTO(measured: true, panel: true));
        $back = PolicyAssemblyOutput::fromOutput(PolicyAssemblyOutput::toLine($policy));

        $this->assertEquals($policy, $back);
    }
}
