<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Tax;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidTax;
use MohamedMoussaSoli\Accounting\Exceptions\TaxNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\TaxRateNotFound;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;
use MohamedMoussaSoli\Accounting\Finance\Models\TaxRate;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;

/**
 * The taxes of one entity and their rates over time.
 */
final readonly class Taxes
{
    public function __construct(
        private Entity $entity,
        private AccountRoles $roles,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
    ) {}

    /**
     * A tax that is added to documents, such as VAT.
     *
     * @param  array<string, string>|string  $name
     * @param  string  $percent  "14" is fourteen percent
     * @param  string|null  $salesRole  the account role it is collected in, null when it is never charged on sales
     * @param  string|null  $purchaseRole  the account role it is recovered from, null when it cannot be recovered and is part of the cost
     * @param  bool  $includedInBase  taxes after it on the same line are charged on top of it
     */
    public function create(
        string $code,
        array|string $name,
        string $percent,
        DateTimeInterface|string $from,
        ?string $salesRole = 'vat_output',
        ?string $purchaseRole = 'vat_input',
        bool $includedInBase = false,
    ): Tax {
        return $this->store($code, $name, $percent, $from, ['sales_role' => $salesRole, 'purchase_role' => $purchaseRole, 'is_included_in_base' => $includedInBase]);
    }

    /**
     * A tax that the payer keeps back, such as withholding tax.
     *
     * @param  array<string, string>|string  $name
     */
    public function createWithheld(
        string $code,
        array|string $name,
        string $percent,
        DateTimeInterface|string $from,
        ?string $salesRole = 'withholding_receivable',
        ?string $purchaseRole = 'withholding_payable',
    ): Tax {
        return $this->store($code, $name, $percent, $from, ['sales_role' => $salesRole, 'purchase_role' => $purchaseRole, 'is_withheld' => true]);
    }

    /**
     * Sets the rate from a day on. Issued documents keep what they were
     * charged.
     */
    public function setRate(Tax|string $tax, string $percent, DateTimeInterface|string $from): TaxRate
    {
        $tax = $this->resolve($tax);
        $percent = $this->percent($percent);
        $from = LedgerDate::parse($from);

        return DB::transaction(function () use ($tax, $percent, $from): TaxRate {
            $rate = TaxRate::query()->updateOrCreate(['tax_id' => $tax->id, 'effective_on' => $from->format('Y-m-d')], ['percent' => $percent]);
            $this->audit->record($this->entity->id, 'tax.rate_set', $tax, ['code' => $tax->code, 'percent' => $percent, 'from' => $from->format('Y-m-d')]);

            return $rate;
        });
    }

    /**
     * A retired tax stays on the documents that have it.
     */
    public function setActive(Tax|string $tax, bool $active): Tax
    {
        $tax = $this->resolve($tax);

        DB::transaction(function () use ($tax, $active): void {
            $tax->update(['is_active' => $active]);
            $this->audit->record($this->entity->id, 'tax.status_changed', $tax, ['code' => $tax->code, 'active' => $active]);
        });

        return $tax;
    }

    /**
     * @return Collection<int, Tax>
     */
    public function all(): Collection
    {
        return Tax::query()->where('entity_id', $this->entity->id)->with('rates')->orderBy('code')->get();
    }

    /**
     * The percentage that applies on a day.
     */
    public function rateOn(Tax|string $tax, DateTimeInterface|string $date): string
    {
        $tax = $this->resolve($tax);
        $date = LedgerDate::parse($date)->format('Y-m-d');

        return TaxRate::query()->where('tax_id', $tax->id)->where('effective_on', '<=', $date)->orderByDesc('effective_on')->first()->percent
            ?? throw new TaxRateNotFound("Tax [{$tax->code}] has no rate on {$date}.", ['tax' => $tax->code, 'date' => $date]);
    }

    /**
     * The taxes of a document line on its date.
     *
     * @internal
     *
     * @param  list<Tax|string>  $taxes
     * @return list<AppliedTax>
     */
    public function apply(array $taxes, bool $onSale, CarbonImmutable $date): array
    {
        $applied = [];

        foreach ($taxes as $tax) {
            $this->features->ensure('taxes');
            $tax = $this->resolve($tax);

            $problem = match (true) {
                ! $tax->is_active => 'it is not active',
                $tax->is_withheld => 'it is withheld from payments',
                $onSale && $tax->sales_role === null => 'it is not charged on sales',
                isset($applied[$tax->id]) => 'it is there twice',
                default => null,
            };

            if ($problem !== null) {
                throw new InvalidTax("Tax [{$tax->code}] cannot be on the line: {$problem}.", ['tax' => $tax->code]);
            }

            $applied[$tax->id] = new AppliedTax($tax, $this->rateOn($tax, $date));
        }

        return array_values($applied);
    }

    /**
     * How much of a payment to keep back. Pass it to PaymentBuilder::deduct().
     *
     * @param  Money  $taxable  what it is charged on, usually the net amount of the documents
     */
    public function withheld(Tax|string $tax, Money $taxable, DateTimeInterface|string $date): Money
    {
        $this->features->ensure('taxes');
        $tax = $this->resolve($tax);

        if (! $tax->is_withheld || ! $tax->is_active) {
            throw new InvalidTax("Tax [{$tax->code}] is not an active withholding tax.", ['tax' => $tax->code]);
        }

        $exact = BigRational::of($taxable->minor)->multipliedBy($this->rateOn($tax, $date))->dividedBy(100);

        return Money::ofMinor($exact->toScale(0, config('accounting.rounding'))->toBigInteger(), $taxable->currency);
    }

    public function resolve(Tax|string $tax): Tax
    {
        $code = is_string($tax) ? $tax : $tax->code;

        return Tax::query()->where('entity_id', $this->entity->id)->where(is_string($tax) ? ['code' => $tax] : ['id' => $tax->id])->first()
            ?? throw new TaxNotFound("Entity [{$this->entity->code}] has no tax [{$code}].", ['entity' => $this->entity->code, 'tax' => $code]);
    }

    /**
     * @param  array<string, string>|string  $name
     * @param  array<string, string|bool|null>  $attributes
     */
    private function store(string $code, array|string $name, string $percent, DateTimeInterface|string $from, array $attributes): Tax
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$/D', $code) !== 1) {
            throw new InvalidTax("[{$code}] is not a valid tax code.", ['tax' => $code]);
        }

        foreach (array_filter([$attributes['sales_role'], $attributes['purchase_role']], is_string(...)) as $role) {
            $this->roles->resolve($role);
        }

        return DB::transaction(function () use ($code, $name, $percent, $from, $attributes): Tax {
            $this->sequences->lockLedger($this->entity);

            if (Tax::query()->where('entity_id', $this->entity->id)->where('code', $code)->exists()) {
                throw new InvalidTax("Tax [{$code}] already exists.", ['tax' => $code]);
            }

            $tax = Tax::query()->create(['entity_id' => $this->entity->id, 'code' => $code, 'name' => $name] + $attributes);
            $this->audit->record($this->entity->id, 'tax.created', $tax, ['code' => $code]);
            $this->setRate($tax, $percent, $from);

            return $tax;
        });
    }

    private function percent(string $percent): string
    {
        try {
            $value = BigDecimal::of($percent)->strippedOfTrailingZeros();
        } catch (MathException) {
            throw new InvalidTax("[{$percent}] is not a percentage.", ['percent' => $percent]);
        }

        if ($value->isNegative() || $value->getScale() > 10 || $value->isGreaterThan(1000)) {
            throw new InvalidTax("A tax rate must be between 0 and 1000 percent, [{$percent}] given.", ['percent' => $percent]);
        }

        return (string) ($value->getScale() < 0 ? $value->toScale(0) : $value);
    }
}
