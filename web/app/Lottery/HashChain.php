<?php

namespace App\Lottery;

use App\Chain\Hex;

/**
 * The operator's chain of secrets: link 0 is a random seed and each link is the keccak256 of
 * the one before. The lottery is committed to the last link; each draw reveals the link before
 * the current commitment. Revealing a link discloses nothing about the earlier ones, which are
 * still to come, and no link can be swapped for a value chosen later.
 */
final class HashChain
{
    /** @var list<string> */
    private array $links;

    public function __construct(string $seed, int $length)
    {
        $this->links = [strtolower($seed)];
        for ($i = 1; $i <= $length; $i++) {
            $this->links[] = Hex::keccakBytes($this->links[$i - 1]);
        }
    }

    public function tip(): string
    {
        return $this->links[array_key_last($this->links)];
    }

    /** The secret to reveal while the lottery is committed to `$commitment`, or null if it is not on this chain. */
    public function secretFor(string $commitment): ?string
    {
        $index = array_search(strtolower($commitment), $this->links, true);

        return $index === false || $index === 0 ? null : $this->links[$index - 1];
    }

    public static function links(string $secret, string $commitment): bool
    {
        return Hex::keccakBytes($secret) === strtolower($commitment);
    }
}
