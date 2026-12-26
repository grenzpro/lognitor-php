<?php
declare(strict_types=1);
namespace Lognitor;

/**
 * The API didn't take a batch, so it can be sent again. With $wait the API key sent too many
 * requests this minute, and the API said when it takes the next; without, it can't be reached.
 */
final class NotTakenException extends \RuntimeException
{
    public ?float $wait;

    public function __construct(string $reason, ?float $wait = null)
    {
        parent::__construct($reason);
        $this->wait = $wait;
    }

    /** The limit is counted per minute, so it never takes longer than that. */
    public static function rateLimited(mixed $retryAfter, mixed $resetIn): self
    {
        foreach ([$retryAfter, $resetIn] as $seconds) {
            if (is_numeric($seconds) && $seconds > 0) {
                return new self('Rate limited', min(max((float) $seconds, 1.0), 60.0));
            }
        }
        return new self('Rate limited', 10.0);
    }
}
