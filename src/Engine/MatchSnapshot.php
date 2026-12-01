<?php

declare(strict_types=1);

namespace Volley\Engine;

use Volley\Model\TeamId;

/**
 * Read-only projection of the full match state for API responses.
 */
final readonly class MatchSnapshot
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(public array $data)
    {
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }

    public function score(TeamId $team): int
    {
        return $this->data['sets'][$this->data['currentSet']]['score'][$team->value];
    }
}
