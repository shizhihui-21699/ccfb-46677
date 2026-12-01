<?php

declare(strict_types=1);

namespace Volley\Rules;

/**
 * Thrown when a recorded event violates the FIVB 2025-2028 rules.
 *
 * Every violation carries a stable machine-readable code (see the CODE_*
 * constants) plus the rule number(s) it derives from, so the recording desk
 * UI can localize the message and show the referee the legal basis.
 */
final class RulesViolation extends \RuntimeException
{
    // Line-up / registration (Rules 4.1.3, 7.3)
    public const CODE_PLAYER_NOT_REGISTERED = 'PLAYER_NOT_REGISTERED';
    public const CODE_LINEUP_NOT_SUBMITTED = 'LINEUP_NOT_SUBMITTED';
    public const CODE_LINEUP_INVALID = 'LINEUP_INVALID';
    public const CODE_SET_NOT_ACTIVE = 'SET_NOT_ACTIVE';
    public const CODE_SET_ENDED = 'SET_ENDED';

    // Service / rotation (Rules 7.6, 7.7, 12.2)
    public const CODE_WRONG_SERVER = 'WRONG_SERVER';
    public const CODE_LIBERO_CANNOT_SERVE = 'LIBERO_CANNOT_SERVE';
    public const CODE_RALLY_NOT_COMPLETED = 'RALLY_NOT_COMPLETED';

    // Regular substitutions (Rules 15.1, 15.6, 15.9)
    public const CODE_SUBSTITUTION_LIMIT = 'SUBSTITUTION_LIMIT';
    public const CODE_PLAYER_ALREADY_USED = 'PLAYER_ALREADY_USED';
    public const CODE_PAIR_MISMATCH = 'SUBSTITUTION_PAIR_MISMATCH';
    public const CODE_SUB_DURING_RALLY = 'SUBSTITUTION_DURING_RALLY';
    public const CODE_LIBERO_NOT_VIA_SUBSTITUTION = 'LIBERO_NOT_VIA_SUBSTITUTION';

    // Libero replacements (Rule 19.3)
    public const CODE_NO_LIBERO = 'NO_LIBERO';
    public const CODE_LIBERO_REPLACEMENT_RALLY = 'LIBERO_REPLACEMENT_RALLY_GAP';
    public const CODE_LIBERO_BACK_ROW_ONLY = 'LIBERO_BACK_ROW_ONLY';
    public const CODE_LIBERO_ILLEGAL_PAIR = 'LIBERO_ILLEGAL_PAIR';
    public const CODE_TWO_LIBEROS_ON_COURT = 'TWO_LIBEROS_ON_COURT';

    /** @var string */
    private string $violationCode;

    /** @var array<string, scalar|null> */
    private array $context;

    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(string $violationCode, string $message, public readonly string $ruleRef, array $context = [])
    {
        parent::__construct($message);
        $this->violationCode = $violationCode;
        $this->context = $context;
    }

    public function violationCode(): string
    {
        return $this->violationCode;
    }

    /**
     * @return array<string, scalar|null>
     */
    public function context(): array
    {
        return $this->context;
    }
}
