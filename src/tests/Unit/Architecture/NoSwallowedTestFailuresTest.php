<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use Exception;
use FilesystemIterator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Exception as AnyPhpunitException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Exception as PhpunitFrameworkException;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Tests\Support\Files\ReadsFiles;
use Throwable;

/**
 * PHPUnit's failures are RuntimeExceptions, so a wide catch after a fail() or an assertion takes
 * them too and the test stays green when the code stops throwing (core#1255). Such a catch looks
 * at what it caught (its message, usually), fails or throws; or it names a narrower exception.
 */
final class NoSwallowedTestFailuresTest extends TestCase
{
    use ReadsFiles;

    /** What a failed assertion is, from its own class up */
    private const array CATCHES_FAILURES = [
        ExpectationFailedException::class,
        AssertionFailedError::class,
        PhpunitFrameworkException::class,
        AnyPhpunitException::class,
        RuntimeException::class,
        Exception::class,
        Throwable::class,
    ];

    public function test_no_test_swallows_its_own_failures(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/tests', FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            foreach ($this->swallowedIn(self::readFile($file->getPathname())) as $line) {
                $offenders[] = substr($file->getPathname(), strlen($root) + 1).':'.$line;
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, "These catches also take the test's own failures; check the message of what they caught: ".implode(', ', $offenders));
    }

    #[DataProvider('swallowedFailures')]
    public function test_it_finds_swallowed_failures(string $code): void
    {
        $this->assertCount(1, $this->swallowedIn("<?php {$code}"));
    }

    #[DataProvider('harmlessCatches')]
    public function test_it_leaves_the_rest_alone(string $code): void
    {
        $this->assertSame([], $this->swallowedIn("<?php {$code}"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function swallowedFailures(): array
    {
        return [
            'nothing in the catch' => ['try { $a->run(); $this->fail("x"); } catch (\RuntimeException) {}'],
            'an imported name' => ['use RuntimeException; try { $a->run(); $this->fail("x"); } catch (RuntimeException) {}'],
            'any exception' => ['try { $a->run(); self::fail("x"); } catch (\Throwable) {}'],
            'an exception nobody looks at' => ['try { $a->run(); $this->fail("x"); } catch (\Exception $e) {}'],
            'another assertion in the catch' => ['try { $a->run(); $this->fail("x"); } catch (\RuntimeException) { $this->assertTrue($b); }'],
            'one of several types' => ['try { $a->run(); $this->fail("x"); } catch (\LogicException|\RuntimeException) {}'],
            'after a narrower catch' => ['try { $a->run(); $this->fail("x"); } catch (\LogicException $e) { throw $e; } catch (\Throwable) {}'],
            'an assertion inside a closure' => ['try { run(function () { $this->assertNull($a); throw new \RuntimeException("x"); }); } catch (\RuntimeException) {}'],
            'an assertion of a fake' => ['try { Event::assertNothingDispatched(); } catch (\RuntimeException) {}'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function harmlessCatches(): array
    {
        return [
            'its message is checked' => ['try { $a->run(); $this->fail("x"); } catch (\RuntimeException $e) { $this->assertSame("y", $e->getMessage()); }'],
            'kept to check it later' => ['try { $a->run(); $this->fail("x"); } catch (\RuntimeException $e) { $caught = $e; }'],
            'a narrower exception' => ['try { $a->run(); $this->fail("x"); } catch (\Illuminate\Database\QueryException) {}'],
            'an exception of its own with that name' => ['use App\RuntimeException; try { $this->fail("x"); } catch (RuntimeException) {}'],
            'no assertion in the try' => ['try { $a->run(); } catch (\RuntimeException) {} $this->assertTrue($b);'],
            'it fails in other words' => ['try { $this->assertTrue($a); } catch (\Throwable) { $this->fail("x"); }'],
            'it throws another' => ['try { $this->assertTrue($a); } catch (\Throwable) { throw new \LogicException("x"); }'],
        ];
    }

    /**
     * The lines of the catches that take a failure of the test and let it go.
     *
     * @return list<int>
     */
    private function swallowedIn(string $source): array
    {
        if (! str_contains($source, 'catch')) {
            return [];
        }

        $finder = new NodeFinder;
        $tree = (new NodeTraverser(new NameResolver))->traverse((new ParserFactory)->createForHostVersion()->parse($source) ?? []);
        $lines = [];

        foreach ($finder->findInstanceOf($tree, TryCatch::class) as $try) {
            if (! $finder->findFirst($try->stmts, $this->isAssertion(...)) instanceof Node) {
                continue;
            }

            // Only the first one that fits gets the failure
            $catch = array_find($try->catches, $this->catchesFailures(...));

            if ($catch !== null && ! $finder->findFirst($catch->stmts, fn (Node $node): bool => $this->answersFor($node, $catch)) instanceof Node) {
                $lines[] = $catch->getStartLine();
            }
        }

        return $lines;
    }

    private function isAssertion(Node $node): bool
    {
        return preg_match('/^(fail|assert[A-Z]\w*)$/', $this->calledMethod($node)) === 1;
    }

    private function calledMethod(Node $node): string
    {
        return ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier
            ? $node->name->name
            : '';
    }

    private function catchesFailures(Catch_ $catch): bool
    {
        return array_any($catch->types, static fn (Node\Name $type): bool => in_array($type->toString(), self::CATCHES_FAILURES, true));
    }

    /** It looks at the exception, throws or fails */
    private function answersFor(Node $node, Catch_ $catch): bool
    {
        return $node instanceof Expr\Throw_
            || ($node instanceof Expr\Variable && $node->name === $catch->var?->name)
            || $this->calledMethod($node) === 'fail';
    }
}
