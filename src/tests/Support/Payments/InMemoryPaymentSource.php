<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use RuntimeException;

/**
 * A core payment source whose payments live in memory, as a module's would live in its tables: an
 * example of the contract, what PaymentSourceContractTests is checked against, and what a consumer's
 * test puts payments in, to read them through the real reader:
 *
 *     InMemoryPaymentSource::install($this->app);
 *     InMemoryPaymentSource::put(new PaymentDTO($id, 3000, '2027-01-15', PaymentMethod::Cash, 'Cuota 2027'), 'Ana Pérez');
 *
 * install() empties it, so call it in setUp(). A type nobody registers is what a consumer reads as
 * `Missing`; breakDown() makes this one `Failed`.
 */
final class InMemoryPaymentSource implements PaymentSourceInterface
{
    public const string TYPE = 'core.in-memory';

    public const string NEUTRAL_TITLE = 'Cobro de prueba';

    /** @var array<string, array{?PaymentDTO, string}> record id => payment (null: not paid) and payer's name */
    private static array $payments = [];

    private static bool $broken = false;

    /** Whoever may see the payers; nobody by default */
    private static ?Authenticatable $viewer = null;

    public static function install(Application $app): void
    {
        self::$payments = [];
        self::$broken = false;
        self::$viewer = null;
        $app->make(PaymentSourceRegistryInterface::class)->register(self::class);
    }

    /** Whatever the payment is, so a consumer's test can also put one that breaks the contract */
    public static function put(PaymentDTO $payment, string $payer = 'Ana Pérez'): void
    {
        self::$payments[$payment->id] = [$payment, $payer];
        ksort(self::$payments, SORT_STRING);
    }

    /** A record nobody paid: the source keeps it and never offers it */
    public static function putUnpaid(string $recordId): void
    {
        self::$payments[$recordId] = [null, 'Ana Pérez'];
        ksort(self::$payments, SORT_STRING);
    }

    public static function remove(string $paymentId): void
    {
        unset(self::$payments[$paymentId]);
    }

    public static function letSeePayers(?Authenticatable $viewer): void
    {
        self::$viewer = $viewer;
    }

    /** Every read throws until repair() */
    public static function breakDown(): void
    {
        self::$broken = true;
    }

    public static function repair(): void
    {
        self::$broken = false;
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return 'Cobros de prueba';
    }

    public function payment(string $paymentId): ?PaymentDTO
    {
        $this->assertWorking();

        return self::$payments[$paymentId][0] ?? null;
    }

    public function history(string $since, ?string $cursor, int $limit): PaymentHistoryPageDTO
    {
        $this->assertWorking();

        // The cursor is the last id of the previous page: opaque to the caller
        $after = null;
        if ($cursor !== null) {
            $after = base64_decode($cursor, true);

            // Never start again from the first page: the reader reads a throw as failed
            if ($after === false || $after === '') {
                throw new InvalidArgumentException('Unreadable payment history cursor.');
            }
        }

        $payments = [];
        foreach (self::$payments as [$payment]) {
            if ($payment !== null && $payment->paidOn >= $since && ($after === null || strcmp($payment->id, $after) > 0)) {
                $payments[] = $payment;
            }
        }

        $page = array_slice($payments, 0, $limit);
        $last = array_last($page);

        return new PaymentHistoryPageDTO($page, $last !== null && count($payments) > $limit ? base64_encode($last->id) : null);
    }

    public function describe(array $paymentIds, ?Authenticatable $viewer): array
    {
        $this->assertWorking();

        $seesPayers = $viewer instanceof Authenticatable
            && $viewer->getAuthIdentifier() === self::$viewer?->getAuthIdentifier();
        $described = [];

        foreach ($paymentIds as $id) {
            if (isset(self::$payments[$id][0])) {
                $described[$id] = $seesPayers
                    ? new PaymentDescriptionDTO($id, self::$payments[$id][1], '/admin/cobros/'.$id)
                    : new PaymentDescriptionDTO($id, self::NEUTRAL_TITLE);
            }
        }

        return $described;
    }

    private function assertWorking(): void
    {
        if (self::$broken) {
            throw new RuntimeException('The in-memory payment source is broken down.');
        }
    }
}
