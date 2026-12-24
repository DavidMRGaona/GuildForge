<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

/**
 * A line diff by longest common subsequence (core#1061), after trimming the lines both texts share
 * at each end so the table only covers what differs. The caller keeps the texts small
 * (PrivacyPolicyTemplateService::MAX_LINES), so the table stays under a million cells.
 */
final class LineDiff
{
    /** Unchanged lines kept on each side of a change before the rest is folded into a gap */
    private const int CONTEXT = 2;

    /**
     * @param  list<string>  $saved
     * @param  list<string>  $template
     * @return list<array{type: 'same'|'removed'|'added'|'gap', text: string}>
     */
    public static function compare(array $saved, array $template): array
    {
        $operations = self::operations($saved, $template);

        return self::fold($operations);
    }

    /**
     * @param  list<string>  $saved
     * @param  list<string>  $template
     * @return list<array{type: 'same'|'removed'|'added', text: string}>
     */
    private static function operations(array $saved, array $template): array
    {
        $start = 0;
        $savedEnd = count($saved);
        $templateEnd = count($template);

        while ($start < $savedEnd && $start < $templateEnd && $saved[$start] === $template[$start]) {
            $start++;
        }

        while ($savedEnd > $start && $templateEnd > $start && $saved[$savedEnd - 1] === $template[$templateEnd - 1]) {
            $savedEnd--;
            $templateEnd--;
        }

        $head = array_map(static fn (string $line): array => ['type' => 'same', 'text' => $line], array_slice($saved, 0, $start));
        $tail = array_map(static fn (string $line): array => ['type' => 'same', 'text' => $line], array_slice($saved, $savedEnd));

        return [...$head, ...self::middle(array_slice($saved, $start, $savedEnd - $start), array_slice($template, $start, $templateEnd - $start)), ...$tail];
    }

    /**
     * @param  list<string>  $saved
     * @param  list<string>  $template
     * @return list<array{type: 'same'|'removed'|'added', text: string}>
     */
    private static function middle(array $saved, array $template): array
    {
        $rows = count($saved);
        $columns = count($template);

        // length[i][j]: the common subsequence of saved[i..] and template[j..]
        $length = array_fill(0, $rows + 1, array_fill(0, $columns + 1, 0));
        for ($i = $rows - 1; $i >= 0; $i--) {
            for ($j = $columns - 1; $j >= 0; $j--) {
                $length[$i][$j] = $saved[$i] === $template[$j]
                    ? $length[$i + 1][$j + 1] + 1
                    : max($length[$i + 1][$j], $length[$i][$j + 1]);
            }
        }

        $operations = [];
        $i = 0;
        $j = 0;
        while ($i < $rows && $j < $columns) {
            if ($saved[$i] === $template[$j]) {
                $operations[] = ['type' => 'same', 'text' => $saved[$i]];
                $i++;
                $j++;
            } elseif ($length[$i + 1][$j] >= $length[$i][$j + 1]) {
                $operations[] = ['type' => 'removed', 'text' => $saved[$i]];
                $i++;
            } else {
                $operations[] = ['type' => 'added', 'text' => $template[$j]];
                $j++;
            }
        }

        for (; $i < $rows; $i++) {
            $operations[] = ['type' => 'removed', 'text' => $saved[$i]];
        }

        for (; $j < $columns; $j++) {
            $operations[] = ['type' => 'added', 'text' => $template[$j]];
        }

        return $operations;
    }

    /**
     * Unchanged runs longer than the context on both sides become one `gap` line with their count.
     *
     * @param  list<array{type: 'same'|'removed'|'added', text: string}>  $operations
     * @return list<array{type: 'same'|'removed'|'added'|'gap', text: string}>
     */
    private static function fold(array $operations): array
    {
        $count = count($operations);
        $keep = array_fill(0, $count, false);

        foreach ($operations as $index => $operation) {
            if ($operation['type'] === 'same') {
                continue;
            }

            for ($near = max(0, $index - self::CONTEXT); $near <= min($count - 1, $index + self::CONTEXT); $near++) {
                $keep[$near] = true;
            }
        }

        $folded = [];
        $skipped = 0;
        foreach ($operations as $index => $operation) {
            if ($keep[$index]) {
                if ($skipped > 0) {
                    $folded[] = ['type' => 'gap', 'text' => (string) $skipped];
                    $skipped = 0;
                }

                $folded[] = $operation;

                continue;
            }

            $skipped++;
        }

        if ($skipped > 0) {
            $folded[] = ['type' => 'gap', 'text' => (string) $skipped];
        }

        return $folded;
    }
}
