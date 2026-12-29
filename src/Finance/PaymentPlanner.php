<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPayment;
use MohamedMoussaSoli\Accounting\Exceptions\OpenItemNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\OverSettlement;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\OpenItems;

/**
 * Decides which items a payment settles, and how much of each. Only call it
 * while holding the ledger lock.
 */
final readonly class PaymentPlanner
{
    public function __construct(private Entity $entity, private OpenItems $items, private RateFinder $rates) {}

    /**
     * @param  Money  $funds  the payment with its deductions
     * @return array{list<PlannedSettlement>, Money} the settlements, and what is left of the funds
     */
    public function plan(PaymentRequest $request, Money $funds): array
    {
        $planned = [];
        $left = $funds;

        foreach ($request->allocations as $allocation) {
            foreach ($this->allocate($allocation, $request, $left, $planned) as $settlement) {
                $planned[$settlement->item->id] = $settlement;
                $left = $left->minus($settlement->paying);
            }
        }

        if ($request->settlesOldest) {
            foreach ($this->items->of($request->party, $request->kind->settles(), $funds->currency) as $item) {
                if (! isset($planned[$item->id]) && $left->isPositive() && ($item = $this->items->lock($item))->isOpen()) {
                    $amount = $this->smaller($item->openMoney(), $left);
                    $planned[$item->id] = $this->settlement($item, $amount, $amount);
                    $left = $left->minus($amount);
                }
            }
        }

        return [array_values($planned), $left];
    }

    /**
     * @param  array<int, PlannedSettlement>  $planned
     * @return list<PlannedSettlement>
     */
    private function allocate(PaymentAllocation $allocation, PaymentRequest $request, Money $left, array $planned): array
    {
        $items = $this->openItems($allocation, $request);
        $currency = $items[0]->openMoney()->currency;
        $open = array_reduce($items, fn (Money $sum, OpenItem $item): Money => $sum->plus($item->openMoney()), Money::zero($currency));
        $isForeign = ! $currency->is($left->currency);

        if ($allocation->paying !== null && ($allocation->amount === null || ! $isForeign)) {
            throw new InvalidPayment('Say what an allocation takes from the payment only together with its amount, when that is in another currency.');
        }

        $amount = $allocation->amount ?? ($isForeign ? $open : $this->smaller($open, $left));

        if (! $amount->isPositive()) {
            throw new InvalidPayment("An allocation must be above zero, [{$amount}] given.");
        }

        if ($amount->compareTo($open) > 0) {
            throw new OverSettlement("Only {$open} is open, {$amount} given.", ['open' => (string) $open, 'given' => (string) $amount]);
        }

        $paying = match (true) {
            ! $isForeign => $amount,
            $allocation->paying !== null => $allocation->paying,
            default => $this->rates->find($this->entity, $currency, $left->currency, $request->date)->convert($amount),
        };

        if ($paying->compareTo($left) > 0) {
            throw new OverSettlement("The payment has only {$left} left, but {$paying} is allocated.", ['left' => (string) $left, 'given' => (string) $paying]);
        }

        if (! $paying->isPositive()) {
            throw new InvalidPayment("An allocation must take something from the payment, [{$paying}] given.");
        }

        /** @var non-empty-list<array{OpenItem, Money}> $parts */
        $parts = [];

        foreach ($items as $item) {
            if (isset($planned[$item->id])) {
                throw new InvalidPayment('The payment settles the same item twice.', ['item' => $item->id]);
            }

            if ($amount->isPositive()) {
                $parts[] = [$item, $part = $this->smaller($item->openMoney(), $amount)];
                $amount = $amount->minus($part);
            }
        }

        $payments = $paying->allocate(array_map(fn (array $part): int => $part[1]->minor, $parts));

        return array_map(fn (array $part, Money $paying): PlannedSettlement => $this->settlement($part[0], $part[1], $paying), $parts, $payments);
    }

    /**
     * @return non-empty-list<OpenItem>
     */
    private function openItems(PaymentAllocation $allocation, PaymentRequest $request): array
    {
        $items = [];

        foreach ($this->items->behind($allocation->target) as $item) {
            $item = $this->items->lock($item);

            if ($item->side !== $request->kind->settles() || ! $item->isOpen()) {
                continue;
            }

            if ($item->party_type !== $request->party->getMorphClass() || $item->party_id !== (string) $request->party->getKey()) {
                throw new InvalidPayment('The payment settles an item of another party.', ['item' => $item->id]);
            }

            if ($items !== [] && $items[0]->currency !== $item->currency) {
                throw new CurrencyMismatch('The items of one allocation must share a currency. Allocate them one by one.', ['item' => $item->id]);
            }

            $items[] = $item;
        }

        return $items === []
            ? throw new OpenItemNotFound('There is nothing open to settle.', ['target' => $allocation->target::class, 'key' => (string) $allocation->target->getKey()])
            : $items;
    }

    private function settlement(OpenItem $item, Money $amount, Money $paying): PlannedSettlement
    {
        return new PlannedSettlement($item, $amount, $paying, $this->items->baseShare($item, $amount));
    }

    private function smaller(Money $one, Money $other): Money
    {
        return $one->compareTo($other) > 0 ? $other : $one;
    }
}
