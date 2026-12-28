<?php
declare(strict_types=1);

namespace IwacSeo\Service;

/**
 * What IndexNow answered to one submission. The status alone settles the
 * batch ({@see PingOutcome}); the explanation is for whoever reads the log.
 */
final class PingAnswer
{
    /**
     * @param int $status the HTTP status, or {@see Pinger::NOT_SENT}
     * @param string $explanation the answer's body as one line of plain text,
     *   shortened and without the key; '' when it said nothing readable
     */
    public function __construct(
        public readonly int $status,
        public readonly string $explanation = '',
    ) {
    }
}
