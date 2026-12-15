<?php

namespace App\Support;

use App\Models\ClubPlayer;
use Illuminate\Support\Collection;

/**
 * Single source of truth (backend side) for formation slot roles.
 * Slot index 0 is always the goalkeeper. The frontend mirrors this order.
 */
class Formations
{
    public const POSITIONS = ['GK', 'CB', 'LB', 'RB', 'CDM', 'CM', 'CAM', 'LW', 'RW', 'ST'];

    public const SLOTS = [
        '4-3-3' => ['GK', 'LB', 'CB', 'CB', 'RB', 'CM', 'CDM', 'CM', 'LW', 'ST', 'RW'],
        '4-4-2' => ['GK', 'LB', 'CB', 'CB', 'RB', 'LW', 'CM', 'CM', 'RW', 'ST', 'ST'],
        '3-5-2' => ['GK', 'CB', 'CB', 'CB', 'LB', 'CM', 'CDM', 'CM', 'RB', 'ST', 'ST'],
        '4-2-3-1' => ['GK', 'LB', 'CB', 'CB', 'RB', 'CDM', 'CDM', 'LW', 'CAM', 'RW', 'ST'],
    ];

    public const LINE_MAP = [
        'GK' => 'goalkeeper',
        'CB' => 'defense',
        'LB' => 'defense',
        'RB' => 'defense',
        'CDM' => 'midfield',
        'CM' => 'midfield',
        'CAM' => 'midfield',
        'LW' => 'attack',
        'RW' => 'attack',
        'ST' => 'attack',
    ];

    public static function lineFor(string $position): string
    {
        return self::LINE_MAP[$position] ?? 'midfield';
    }

    public static function names(): array
    {
        return array_keys(self::SLOTS);
    }

    /**
     * Greedy best-XI: for each slot take the highest-rated unused player with the
     * matching position, falling back to the highest-rated unused player.
     *
     * @param  Collection<int, ClubPlayer>  $players
     * @return array<string, int|null> slot index => club_player_id
     */
    public static function autoFill(Collection $players, string $formation): array
    {
        $pool = $players->sortByDesc('overall_rating')->values();
        $used = [];
        $slots = [];

        foreach (self::SLOTS[$formation] as $i => $role) {
            $pick = $pool->first(fn ($p) => ! isset($used[$p->id]) && $p->position === $role)
                ?? $pool->first(fn ($p) => ! isset($used[$p->id]));

            $slots[(string) $i] = $pick?->id;
            if ($pick) {
                $used[$pick->id] = true;
            }
        }

        return $slots;
    }
}
