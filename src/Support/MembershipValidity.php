<?php

namespace Iquesters\Community\Support;

use Illuminate\Support\Collection;
use Iquesters\Community\Models\Membership;
use Iquesters\Community\Models\MembershipPeriod;

/**
 * How long a membership is good for, from its paid periods (membership_periods): the one that
 * covers today, else the next one bought, else the last one that ended; and, while one runs,
 * a next one already bought. A membership with no period (free, or added by the admins) has
 * no end. Dates only ('Y-m-d'): a period is whole days.
 *
 * validity: {name ("Membership 2027"), from, until (null: no end), state: active | upcoming |
 * expired | no_end, days_left (active with an end)}
 */
final class MembershipValidity
{
    private const PRODUCT = 'Iquesters\\Commerce\\Models\\Product';

    /** @return array{validity: array<string, mixed>, next: ?array<string, mixed>} */
    public static function of(Membership $membership): array
    {
        $today = now()->toDateString();
        $periods = MembershipPeriod::query()
            ->where('membership_id', $membership->id)
            ->where('status', MembershipPeriod::STATUS_ACTIVE)
            ->get();
        $from = fn (MembershipPeriod $p) => $p->valid_from?->toDateString();
        $until = fn (MembershipPeriod $p) => $p->valid_until?->toDateString();

        $current = $periods->filter(fn ($p) => ($from($p) ?? '') <= $today && ($until($p) ?? '9999-12-31') >= $today)
            ->sortByDesc(fn ($p) => $until($p) ?? '9999-12-31')->first();
        $upcoming = $periods->filter(fn ($p) => ($from($p) ?? '') > $today)->sortBy($from)->first();
        $ended = $periods->filter(fn ($p) => $until($p) !== null && $until($p) < $today)->sortByDesc($until)->first();

        if (! $current && ! $upcoming && ! $ended) {
            return ['validity' => ['name' => null, 'from' => null, 'until' => null, 'state' => 'no_end', 'days_left' => null], 'next' => null];
        }
        $names = self::productNames($periods);
        $main = $current ?? $upcoming ?? $ended;
        $state = $current ? 'active' : ($upcoming ? 'upcoming' : 'expired');

        return [
            'validity' => self::shape($main, $state, $names),
            'next' => $current && $upcoming ? self::shape($upcoming, 'upcoming', $names) : null,
        ];
    }

    /** @param  Collection<int, string>  $names */
    private static function shape(MembershipPeriod $period, string $state, Collection $names): array
    {
        return [
            'name' => $names[$period->product_id] ?? null,
            'from' => $period->valid_from?->toDateString(),
            'until' => $period->valid_until?->toDateString(),
            'state' => $state,
            'days_left' => $state === 'active' && $period->valid_until
                ? (int) now()->startOfDay()->diffInDays($period->valid_until->copy()->startOfDay())
                : null,
        ];
    }

    /** What was bought (the commerce product's name, e.g. "Membership 2027"), by product id. */
    private static function productNames(Collection $periods): Collection
    {
        $product = self::PRODUCT;
        $ids = $periods->pluck('product_id')->filter()->unique()->all();

        return class_exists($product) && $ids !== []
            ? $product::query()->whereIn('id', $ids)->pluck('name', 'id')
            : collect();
    }
}
