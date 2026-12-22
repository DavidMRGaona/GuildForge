<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Services;

use App\Application\Mail\DTOs\Response\MailStatisticsResponseDTO;
use App\Application\Mail\Services\MailStatisticsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use Illuminate\Support\Carbon;

final readonly class MailStatisticsService implements MailStatisticsServiceInterface
{
    public function __construct(
        private EmailLogRepositoryInterface $emailLogRepository,
        private ?TimezoneServiceInterface $timezone = null,
    ) {}

    public function getStats(): MailStatisticsResponseDTO
    {
        $timezone = $this->timezone ?? app(TimezoneServiceInterface::class);
        $startOfDay = Carbon::instance($timezone->displayDayRange($timezone->today())[0]);
        $startOfMonth = Carbon::instance($timezone->displayMonthRange($timezone->today())[0]);

        $sentToday = $this->emailLogRepository->countTakenByProviderSince($startOfDay);
        $sentThisMonth = $this->emailLogRepository->countTakenByProviderSince($startOfMonth);
        $failedToday = $this->emailLogRepository->countByStatusSince(EmailStatus::Failed, $startOfDay);
        $failedThisMonth = $this->emailLogRepository->countByStatusSince(EmailStatus::Failed, $startOfMonth);

        $bouncedToday = $this->emailLogRepository->countByStatusSince(EmailStatus::Bounced, $startOfDay);

        $totalToday = $sentToday + $failedToday;
        $deliveryRate = $totalToday > 0
            ? round((($sentToday - $bouncedToday) / $totalToday) * 100, 1)
            : 100.0;

        return new MailStatisticsResponseDTO(
            sentToday: $sentToday,
            sentThisMonth: $sentThisMonth,
            failedToday: $failedToday,
            failedThisMonth: $failedThisMonth,
            deliveryRate: $deliveryRate,
        );
    }
}
