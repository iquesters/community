<?php

namespace Iquesters\Community\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Iquesters\Community\Models\MembershipPeriod;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Organisation\Models\Organisation;

/**
 * Buying the membership on its own (no event), from the Membership page: the
 * organisation's membership product on sale now (commerce), one order, the pay
 * page. When the order is paid, OrderMemberships records the period; the
 * application itself is still decided by an admin ("separate").
 * Needs iquesters/commerce; without it nothing is offered.
 */
class MembershipPurchase
{
    private const PRODUCT = 'Iquesters\\Commerce\\Models\\Product';

    private const ORDER = 'Iquesters\\Commerce\\Models\\Order';

    private const SERVICE = 'Iquesters\\Commerce\\Services\\OrderService';

    /** The donation offered with the membership (the organisation's "offer with every paid order"), if any. */
    public static function donation(?Organisation $organisation)
    {
        $product = self::PRODUCT;

        return $organisation && self::available() && method_exists($product, 'donationForEveryOrder')
            ? $product::donationForEveryOrder((int) $organisation->id)
            : null;
    }

    private const LINE = 'Iquesters\Commerce\Models\OrderLine';

    /** Orders of a membership on its own: their ref_type (the pay page's "Change membership"). */
    public const REF_TYPE = 'membership';

    /**
     * Whether membership here is paid: its product has a price and orders can be
     * paid (payment installed). Then applying makes an order, paying approves it,
     * and an admin doesn't approve before. Otherwise (free, or no payment module)
     * the application waits for an admin as before.
     */
    public static function paid(?Organisation $organisation): bool
    {
        $product = self::product($organisation);

        return $product && (float) $product->price > 0 && Route::has('payment.pay');
    }

    /** The membership line (and the donation, if any) of an order. */
    private static function items(Authenticatable $user, Organisation $organisation, $product, float $donation, string $approval, array $person = []): array
    {
        $items = [[
            'product' => $product,
            'meta' => array_filter([
                'person' => $person['name'] ?? $user->name ?? null,
                'email' => $user->email ?? null,
                'phone' => $person['phone'] ?? $user->phone ?? null,
                'user_id' => $user->getAuthIdentifier(),
                'role' => 'registrant',
                // "together": paying approves the application; "separate": an admin decides it.
                'approval' => $approval,
            ], fn ($v) => $v !== null && $v !== ''),
        ]];
        // An optional donation, when the organisation offers one with every paid order.
        if ($donation > 0) {
            $donationProduct = self::donation($organisation);
            if (! $donationProduct) {
                throw new \DomainException('Donations are not taken with the membership.');
            }
            $items[] = ['product' => $donationProduct, 'amount' => $donation];
        }

        return $items;
    }

    /** Change an unpaid membership order before paying (the donation, the person's name / mobile): the same order. */
    public static function change($order, Authenticatable $user, Organisation $organisation, float $donation, array $person = [])
    {
        $product = self::product($organisation);
        if (! $product) {
            throw new \DomainException('Membership is not on sale right now.');
        }
        $order = app(self::SERVICE)->change($order, self::items($user, $organisation, $product, $donation, 'together', $person), [
            'by' => (int) $user->getAuthIdentifier(),
            'note' => 'Membership changed by the applicant.',
        ]);
        $order->forceFill(array_filter(['buyer_name' => $person['name'] ?? null, 'buyer_phone' => $person['phone'] ?? null]))->save();

        return $order;
    }

    /** The donation on an order (0 when none): to show it back on the form. */
    public static function donationOn($order): float
    {
        return $order ? (float) $order->lines->where('product_type', 'donation')->sum('line_total') : 0.0;
    }

    /**
     * A membership of theirs already in an order that isn't paid yet (e.g.
     * registered for an event with the membership, payment sent or due): the
     * line for them (by their account, or their email on a guest's line), with
     * its order. They needn't apply meanwhile; once paid, OrderMemberships
     * makes the membership.
     *
     * @return array{order: object, line: object}|null
     */
    public static function inOpenOrder(Authenticatable $user, ?Organisation $organisation = null): ?array
    {
        $line = self::openLines($user, $organisation)->first();

        return $line ? ['order' => $line->order, 'line' => $line] : null;
    }

    /**
     * Every organisation they're joining in an order that isn't paid yet, the latest line
     * for each (My communities lists those too).
     *
     * @return Collection<int, array{order: object, line: object}> by organisation id
     */
    public static function openOrders(Authenticatable $user): Collection
    {
        return self::openLines($user, null)
            ->unique(fn ($line) => (int) $line->order->organisation_id)
            ->mapWithKeys(fn ($line) => [(int) $line->order->organisation_id => ['order' => $line->order, 'line' => $line]]);
    }

    /** Their membership lines in orders not paid yet, the latest first. */
    private static function openLines(Authenticatable $user, ?Organisation $organisation): Collection
    {
        if (! self::available()) {
            return collect();
        }
        $lineClass = self::LINE;
        $userId = (int) $user->getAuthIdentifier();
        $email = mb_strtolower(trim((string) ($user->email ?? '')));

        // Only theirs are loaded (the platform may have thousands not paid yet); checked again below.
        return $lineClass::query()
            ->where('product_type', 'membership')
            // Its notes (commerce order_line_metas): the buyer's account or email.
            ->where(fn ($q) => $q->whereHas('metas', fn ($m) => $m->where('meta_key', 'user_id')->where('meta_value', (string) $userId))
                ->when($email !== '', fn ($q) => $q->orWhereHas('metas', fn ($m) => $m->where('meta_key', 'email')->whereRaw('lower(meta_value) = ?', [$email]))))
            ->whereHas('order', fn ($q) => $q->whereIn('status', ['awaiting_payment', 'under_review', 'rejected'])
                ->when($organisation, fn ($q) => $q->where('organisation_id', $organisation->id)))
            ->with('order.organisation')
            ->latest('id')
            ->get()
            ->filter(function ($line) use ($userId, $email) {
                $meta = (array) $line->meta;

                return ((int) ($meta['user_id'] ?? 0) === $userId)
                    || ($email !== '' && mb_strtolower((string) ($meta['email'] ?? '')) === $email);
            })
            ->values();
    }

    public static function available(): bool
    {
        return class_exists(self::SERVICE);
    }

    /** The organisation's membership product to sell now (the latest period on sale), if any. */
    public static function product(?Organisation $organisation)
    {
        if (! $organisation || ! self::available()) {
            return null;
        }
        $product = self::PRODUCT;

        return $product::query()
            ->where('organisation_id', $organisation->id)
            ->where('type', 'membership')
            ->where('status', 'active')
            ->where('visibility', 'public')
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', now()->toDateString()))
            ->orderByDesc('valid_from')
            ->get()
            ->first(fn ($p) => $p->isOnSale());
    }

    /** Their period for that product (paid), if any. */
    public static function period(Authenticatable $user, $product): ?MembershipPeriod
    {
        return MembershipPeriod::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('product_id', $product->id)
            ->where('status', MembershipPeriod::STATUS_ACTIVE)
            ->first();
    }

    /** Their unpaid order for that product (to pay instead of making another). */
    public static function pendingOrder(Authenticatable $user, $product)
    {
        $order = self::ORDER;

        return $order::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('status', ['awaiting_payment', 'under_review', 'rejected'])
            ->whereHas('lines', fn ($q) => $q->where('product_id', $product->id))
            ->latest('id')
            ->first();
    }

    /**
     * @throws \DomainException
     */
    public static function buy(Authenticatable $user, Organisation $organisation, float $donation = 0, string $approval = 'separate', array $person = [])
    {
        $product = self::product($organisation);
        if (! $product) {
            throw new \DomainException('Membership is not on sale right now.');
        }
        if (self::period($user, $product)) {
            throw new \DomainException('You have already paid this membership.');
        }
        if ($pending = self::pendingOrder($user, $product)) {
            return $pending;
        }

        $order = app(self::SERVICE)->create($organisation, [
            'user_id' => $user->getAuthIdentifier(),
            'name' => $person['name'] ?? $user->name ?? null,
            'email' => $user->email ?? null,
            'phone' => $person['phone'] ?? $user->phone ?? null,
        ], self::items($user, $organisation, $product, $donation, $approval, $person), ['prefix' => 'MEM', 'source' => 'membership', 'ref_type' => self::REF_TYPE]);
        // Only for a new order: going back to an unpaid one sends nothing again.
        Hook::fire('community.membership.ordered', $order, ['product' => $product, 'user' => $user]);

        return $order;
    }
}
