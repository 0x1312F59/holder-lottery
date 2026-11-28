<?php

namespace App\Lottery;

use App\Chain\Signer;
use Illuminate\Support\Facades\Cache;

/** The local demo's players: named Anvil accounts whose keys the app holds. */
final class Players
{
    /** @return list<array{name: string, address: string, visitor: bool, habit: float, key: string}> */
    public static function demo(): array
    {
        if (! config('lottery.demo')) {
            return [];
        }

        return Cache::rememberForever('lottery.demo-players', fn () => array_map(fn (array $player) => [
            'name' => $player['name'],
            'address' => Signer::addressOf($player['key']),
            'visitor' => $player['visitor'] ?? false,
            'habit' => (float) ($player['habit'] ?? 0.6),
            'key' => $player['key'],
        ], config('lottery.demo_players')));
    }

    /** @return array{name: string, address: string, visitor: bool, habit: float, key: string}|null */
    public static function find(string $address): ?array
    {
        foreach (self::demo() as $player) {
            if ($player['address'] === strtolower($address)) {
                return $player;
            }
        }

        return null;
    }

    public static function nameOf(string $address): ?string
    {
        return self::find($address)['name'] ?? null;
    }

    /** @return list<array{name: string, address: string, visitor: bool, habit: float, key: string}> */
    public static function bots(): array
    {
        return array_values(array_filter(self::demo(), fn (array $player) => ! $player['visitor']));
    }

    public static function visitor(): ?array
    {
        foreach (self::demo() as $player) {
            if ($player['visitor']) {
                return $player;
            }
        }

        return null;
    }
}
