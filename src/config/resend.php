<?php

declare(strict_types=1);

use App\Http\Middleware\AcceptSignedResendNotices;

/**
 * Only what differs from the package's own configuration, which is merged with this one.
 */
return [

    // Its address for notices takes only those signed with the secret of the mail settings (core#1127)
    'middleware' => [AcceptSignedResendNotices::class],

    // Seconds to wait for its answer: less than a queue worker gives a job (60), or it could not be told
    // as a failure (core#1130)
    'timeout' => 30,

];
