<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Database;

use App\Infrastructure\Database\PostgresErrorText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What is kept of an error of PostgreSQL (core#1291): what helps to find it, never the values of the query.
 */
final class PostgresErrorTextTest extends TestCase
{
    #[DataProvider('errorsWithValues')]
    public function test_the_values_are_left_out(string $sqlState, string $message, string $kept): void
    {
        $this->assertSame($kept, PostgresErrorText::withoutValues($message, $sqlState));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function errorsWithValues(): iterable
    {
        yield 'a repeated key' => [
            '23505',
            "ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (email)=(jane@example.test) already exists.",
            'ERROR:  duplicate key value violates unique constraint "users_email_unique"',
        ];
        yield 'a missing value' => [
            '23502',
            "ERROR:  null value in column \"name\" of relation \"users\" violates not-null constraint\nDETAIL:  Failing row contains (jane@example.test, null).",
            'ERROR:  null value in column "name" of relation "users" violates not-null constraint',
        ];
        yield 'a value of another type' => [
            '22P02',
            "ERROR:  invalid input syntax for type integer: \"jane@example.test\"\nCONTEXT:  unnamed portal parameter $2 = '...'",
            'ERROR:  invalid input syntax for type integer: …',
        ];
        yield 'a value of several lines' => [
            '22P02',
            "ERROR:  invalid input syntax for type uuid: \"Jane \"J\" Example\njane@example.test\"",
            'ERROR:  invalid input syntax for type uuid: …',
        ];
        yield 'a value before the rest of the sentence' => [
            '22003',
            'ERROR:  value "600123456789" is out of range for type integer',
            'ERROR:  value … is out of range for type integer',
        ];
        yield 'a server that speaks Spanish' => [
            '22P02',
            "ERROR:  la sintaxis de entrada no es válida para tipo integer: «jane@example.test»\nCONTEXTO:  portal sin nombre",
            'ERROR:  la sintaxis de entrada no es válida para tipo integer: …',
        ];
        yield 'an unknown state' => ['', "ERROR:  something\nDETAIL:  jane@example.test", 'ERROR:  something'];
    }

    /**
     * Laravel tells a lost connection by its words, in any line, and none of them is a value.
     */
    #[DataProvider('connectionErrors')]
    public function test_the_errors_of_the_connection_stay_whole(string $sqlState): void
    {
        $message = "FATAL:  terminating connection\nserver closed the connection unexpectedly";

        $this->assertSame($message, PostgresErrorText::withoutValues($message, $sqlState));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function connectionErrors(): iterable
    {
        yield 'no state of its own' => ['HY000'];
        yield 'connection failure' => ['08006'];
        yield 'server shutting down' => ['57P01'];
    }
}
