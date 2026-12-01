<?php

declare(strict_types=1);

namespace Volley\Engine;

use Volley\Model\TeamId;

/**
 * Result of validating a recorded service hit against Rule 12.2.1.
 *
 * A rotational fault does not stop the rally: the recording desk keeps
 * recording its outcome, and sanctions the fault (immediately or once it is
 * discovered later) through MatchEngine::sanctionRotationFault().
 */
final readonly class ServiceHitResult
{
    public function __construct(
        public TeamId $team,
        public int $actualServer,
        public int $expectedServer,
        public bool $valid,
        public int $eventSeq,
        public ?string $violationCode = null,
    ) {
    }
}
