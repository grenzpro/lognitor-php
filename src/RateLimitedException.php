<?php
declare(strict_types=1);
namespace Lognitor;

/**
 * The API refused a batch because the API key sent too many requests this minute. It stored none
 * of it, so the batch can be sent again after $wait seconds.
 */
final class RateLimitedException extends \RuntimeException
{
    public float $wait;

    public function __construct(float $wait)
    {
        parent::__construct('Rate limited');
        $this->wait = $wait;
    }

    /** The limit is counted per minute, so it never takes longer than that. */
    public static function after(mixed $retryAfter, mixed $resetIn): self
    {
        foreach ([$retryAfter, $resetIn] as $seconds) {
            if (is_numeric($seconds) && $seconds > 0) {
                return new self(min(max((float) $seconds, 1.0), 60.0));
            }
        }
        return new self(10.0);
    }
}
