<?php

declare(strict_types=1);

namespace Tests\Support\Moderation;

use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/**
 * Reads the notices of a decision as they really leave: the mails sent and the rows of the bell. With
 * holdTheQueue() they wait in the database queue until workTheQueue(), so something can happen meanwhile.
 */
trait ReadsDecisionNotices
{
    protected const string REVIEW_ADDRESS = 'revision@example.test';

    protected function reviewsAt(string $address = self::REVIEW_ADDRESS): void
    {
        app(SettingsServiceInterface::class)->set('legal_entity_email', $address);
    }

    protected function holdTheQueue(): void
    {
        config()->set('queue.default', 'database');
    }

    protected function workTheQueue(int $tries = 3): void
    {
        for ($turn = 0; $turn < 30 && DB::table('jobs')->exists(); $turn++) {
            // Whatever waits for another try is due now
            DB::table('jobs')->update(['available_at' => 0, 'reserved_at' => null]);
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => $tries, '--sleep' => 0]);
        }
    }

    /**
     * What is waiting to be delivered of the notices of decisions, as it is stored.
     *
     * @return list<string>
     */
    protected function waitingNotices(): array
    {
        return array_values(DB::table('jobs')->where('payload', 'like', '%DeliverDecisionNoticeJob%')->pluck('payload')->map(static fn (mixed $payload): string => (string) $payload)->all());
    }

    /** Whatever was mailed until now has nothing to do with the decision */
    protected function forgetMailsSent(): void
    {
        $this->mails()->flush();
    }

    private function mails(): ArrayTransport
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport;
    }

    /**
     * @return list<array{subject: string, text: string, html: string}>
     */
    protected function mailsTo(UserModel $person): array
    {
        $mails = [];
        foreach ($this->mails()->messages() as $sent) {
            $mail = $sent->getOriginalMessage();
            if ($mail instanceof Email && $mail->getTo()[0]->getAddress() === $person->email) {
                $mails[] = ['subject' => (string) $mail->getSubject(), 'text' => (string) $mail->getTextBody(), 'html' => (string) $mail->getHtmlBody()];
            }
        }

        return $mails;
    }

    /**
     * @return list<SiteNotificationModel>
     */
    protected function bellOf(UserModel $person, string $category): array
    {
        return array_values(SiteNotificationModel::query()->where('user_id', $person->id)->where('category', $category)->orderBy('created_at')->get()->all());
    }
}
