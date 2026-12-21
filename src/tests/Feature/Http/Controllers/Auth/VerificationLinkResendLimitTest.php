<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Auth;

use App\Application\Services\VerificationLinkLimiterInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Asking for another verification link (core#1032): one a minute, five an hour and ten a day per
 * account, the link sent on registering counting as the first. A refused request sends nothing and
 * says when another link can be asked for (`Retry-After`), so the page can count down.
 */
final class VerificationLinkResendLimitTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_one_link_a_minute(): void
    {
        $user = $this->signIn();

        $this->resend()->assertRedirect()->assertSessionHas('success');
        $this->assertRefusedFor($this->resend(), 60);

        Notification::assertSentToTimes($user, VerifyEmail::class, 1);

        $this->travel(61)->seconds();

        $this->resend()->assertRedirect()->assertSessionHas('success');
        Notification::assertSentToTimes($user, VerifyEmail::class, 2);
    }

    public function test_five_links_an_hour(): void
    {
        $user = $this->signIn();

        for ($sent = 1; $sent <= VerificationLinkLimiterInterface::PER_HOUR; $sent++) {
            $this->resend()->assertSessionHas('success');
            $this->travel(61)->seconds();
        }

        // About 55 minutes are left of the hour that started with the first link
        $wait = (int) $this->resend()->assertTooManyRequests()->headers->get('Retry-After');
        $this->assertGreaterThan(50 * 60, $wait);
        $this->assertLessThanOrEqual(3600, $wait);

        Notification::assertSentToTimes($user, VerifyEmail::class, VerificationLinkLimiterInterface::PER_HOUR);
    }

    public function test_ten_links_a_day(): void
    {
        $user = $this->signIn();

        for ($sent = 1; $sent <= VerificationLinkLimiterInterface::PER_DAY; $sent++) {
            $this->resend()->assertSessionHas('success');
            // Past each hour's limit, so only the day's counts
            $this->travel(13)->minutes();
        }

        $wait = (int) $this->resend()->assertTooManyRequests()->headers->get('Retry-After');
        $this->assertGreaterThan(3600, $wait);
        $this->assertLessThanOrEqual(86400, $wait);

        Notification::assertSentToTimes($user, VerifyEmail::class, VerificationLinkLimiterInterface::PER_DAY);
    }

    public function test_the_limit_is_per_account(): void
    {
        $this->signIn();
        $this->resend()->assertSessionHas('success');

        $other = $this->signIn();
        $this->resend()->assertSessionHas('success');

        Notification::assertSentToTimes($other, VerifyEmail::class, 1);
    }

    public function test_the_link_sent_on_registering_counts_as_the_first(): void
    {
        $this->post('/registro', [
            'name' => 'Nuevo usuario',
            'display_name' => 'Lady Ana',
            'email' => 'nuevo@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertRedirect();

        $user = UserModel::query()->where('email', 'nuevo@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);

        $this->assertRefusedFor($this->resend(), 60);
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
    }

    public function test_nothing_is_sent_when_the_limits_cannot_be_read(): void
    {
        $user = $this->signIn();
        $this->app->instance(VerificationLinkLimiterInterface::class, new class implements VerificationLinkLimiterInterface
        {
            public function secondsUntilAvailable(string $userId): int
            {
                throw new RuntimeException('Cache unreachable');
            }

            public function take(string $userId): int
            {
                throw new RuntimeException('Cache unreachable');
            }

            public function record(string $userId): void
            {
                throw new RuntimeException('Cache unreachable');
            }
        });

        $this->resend()->assertStatus(503);

        Notification::assertNotSentTo($user, VerifyEmail::class);
    }

    public function test_a_verified_account_is_sent_home_without_using_up_a_link(): void
    {
        $user = UserModel::factory()->create();
        $this->actingAs($user);

        $this->resend()->assertRedirect(route('home'));

        $this->assertSame(0, app(VerificationLinkLimiterInterface::class)->secondsUntilAvailable((string) $user->id));
    }

    private function signIn(): UserModel
    {
        $user = UserModel::factory()->unverified()->create();
        $this->actingAs($user);

        return $user;
    }

    /**
     * @return TestResponse<Response>
     */
    private function resend(): TestResponse
    {
        return $this->from(route('profile.show'))->post(route('verification.send'));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertRefusedFor(TestResponse $response, int $atMost): void
    {
        $response->assertTooManyRequests();
        $wait = (int) $response->headers->get('Retry-After');

        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual($atMost, $wait);
    }
}
