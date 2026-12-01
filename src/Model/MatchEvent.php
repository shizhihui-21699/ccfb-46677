<?php

declare(strict_types=1);

namespace Volley\Model;

/**
 * Immutable envelope for every fact reported by the recording desk.
 *
 * The event log is append-only and is the single source of truth: any state
 * can be rebuilt by replaying it. That replay is what lets the engine locate
 * the exact moment of a rotational fault (Rule 7.7.2) instead of trusting a
 * flag held in mutable state.
 */
final readonly class MatchEvent
{
    public const TYPE_LINEUP = 'lineup_submitted';
    public const TYPE_SET_START = 'set_started';
    public const TYPE_SERVICE_HIT = 'service_hit';
    public const TYPE_POINT = 'point';
    public const TYPE_SUBSTITUTION = 'substitution';
    public const TYPE_LIBERO_REPLACEMENT = 'libero_replacement';
    public const TYPE_ROTATION_FAULT = 'rotation_fault_sanctioned';
    public const TYPE_SET_END = 'set_ended';

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public int $seq,
        public int $setIndex,
        public string $type,
        public array $payload,
        public string $recordedAt,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'seq' => $this->seq,
            'set_index' => $this->setIndex,
            'type' => $this->type,
            'payload' => $this->payload,
            'recorded_at' => $this->recordedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['seq'],
            (int) $data['set_index'],
            (string) $data['type'],
            (array) $data['payload'],
            (string) $data['recorded_at'],
        );
    }
}
