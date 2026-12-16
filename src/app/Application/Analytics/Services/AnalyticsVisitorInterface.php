<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

use App\Application\Analytics\DTOs\AnalyticsVisitorDTO;
use Illuminate\Http\Request;

/**
 * Who a request is for usage analytics (core#942), for the browser's tracker and for events sent
 * from the server: whoever queues one captures it here and hands the DTO to the job.
 */
interface AnalyticsVisitorInterface
{
    /**
     * Null when nothing about this request may be measured: analytics off, the browser asks not
     * to be tracked (`DNT: 1` or `Sec-GPC: 1`) or an impersonation is active. Never throws: a
     * failing check measures nothing, and a failing audience check counts as `member`.
     */
    public function current(Request $request): ?AnalyticsVisitorDTO;
}
