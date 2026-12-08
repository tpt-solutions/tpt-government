<?php
/**
 * Repeatable pseudo-random integers. Draw n is SHA-256 of "seed:n", so the sequence depends only on
 * the seed. It does not touch PHP's global random state, and it is the same on every PHP version.
 * It is not cryptographic and must not be used for secrets.
 */

namespace Core\Synthetic;

class SeededRandom
{
    private int $seed;
    private int $counter = 0;

    public function __construct(int $seed)
    {
        $this->seed = $seed;
    }

    public function int(int $min, int $max): int
    {
        if ($max < $min) {
            throw new \InvalidArgumentException('max must be at least min');
        }
        $span = $max - $min + 1;
        $digest = hash('sha256', $this->seed . ':' . $this->counter++, true);
        // Mask to 52 bits: always non-negative (unpack 'J' can be negative), and enough for small spans
        $value = unpack('J', substr($digest, 0, 8))[1] & 0x000FFFFFFFFFFFFF;
        return $min + ($value % $span);
    }
}
