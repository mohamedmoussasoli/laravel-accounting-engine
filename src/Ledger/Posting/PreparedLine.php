<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;

/**
 * A line with its account found and its amount converted.
 */
final readonly class PreparedLine
{
    /**
     * @param  list<DimensionShare>  $shares
     */
    public function __construct(
        public Side $side,
        public Account $account,
        public Money $money,
        public Money $base,
        public string $rate,
        public string $rateDate,
        public string $rateSource,
        public bool $isConverted,
        public ?string $partyType = null,
        public ?string $partyId = null,
        public ?string $description = null,
        public array $shares = [],
        public ?CarbonImmutable $dueOn = null,
        public ?string $reference = null,
    ) {}

    /**
     * @param  list<DimensionShare>  $shares
     */
    public static function converted(LineInput $input, Account $account, Money $base, ExchangeRate $rate, array $shares): self
    {
        return new self(
            $input->side,
            $account,
            $input->money,
            $base,
            $rate->toDecimal(),
            $rate->date->format('Y-m-d'),
            $rate->source,
            self::isRounded($rate->source, $input->money, $base),
            $input->party?->getMorphClass(),
            $input->party === null ? null : (string) $input->party->getKey(),
            $input->description,
            $shares,
            $input->dueOn,
            $input->reference,
        );
    }

    /**
     * Amounts that are both known already.
     *
     * @param  list<DimensionShare>  $shares
     */
    public static function valued(
        Side $side,
        Account $account,
        Money $money,
        Money $base,
        CarbonImmutable $date,
        ?string $partyType = null,
        ?string $partyId = null,
        ?string $description = null,
        array $shares = [],
    ): self {
        $rate = ExchangeRate::implied($money, $base, $date);

        return new self($side, $account, $money, $base, $rate->toDecimal(), $date->format('Y-m-d'), $rate->source, false, $partyType, $partyId, $description, $shares);
    }

    public static function stored(JournalLine $line, ?Side $side = null): self
    {
        [$money, $base] = [$line->money(), $line->baseMoney()];

        return new self(
            $side ?? $line->side(),
            $line->account,
            $money,
            $base,
            $line->exchange_rate,
            $line->rate_date->format('Y-m-d'),
            $line->rate_source,
            self::isRounded($line->rate_source, $money, $base),
            $line->party_type,
            $line->party_id,
            $line->description,
            array_values($line->dimensions->map(fn (LineDimension $share): DimensionShare => DimensionShare::stored($share, $money, $base))->all()),
            $line->due_on,
            $line->reference,
        );
    }

    /**
     * @return array{
     *     entry_id: int, line_no: int, account_id: int, currency: string,
     *     debit: int, credit: int, base_debit: int, base_credit: int,
     *     exchange_rate: string, rate_date: string, rate_source: string,
     *     party_type: string|null, party_id: string|null,
     *     due_on: string|null, reference: string|null, description: string|null,
     * }
     */
    public function toRow(int $entryId, int $lineNo): array
    {
        $isDebit = $this->side === Side::Debit;

        return [
            'entry_id' => $entryId,
            'line_no' => $lineNo,
            'account_id' => $this->account->id,
            'currency' => $this->money->currency->code,
            'debit' => $isDebit ? $this->money->minor : 0,
            'credit' => $isDebit ? 0 : $this->money->minor,
            'base_debit' => $isDebit ? $this->base->minor : 0,
            'base_credit' => $isDebit ? 0 : $this->base->minor,
            'exchange_rate' => $this->rate,
            'rate_date' => $this->rateDate,
            'rate_source' => $this->rateSource,
            'party_type' => $this->partyType,
            'party_id' => $this->partyId,
            'due_on' => $this->dueOn?->format('Y-m-d'),
            'reference' => $this->reference,
            'description' => $this->description,
        ];
    }

    /**
     * Whether a rate produced the base amount, which leaves an error of up to
     * half a minor unit. An amount the caller gave is exact.
     */
    private static function isRounded(string $rateSource, Money $money, Money $base): bool
    {
        return $rateSource !== ExchangeRate::SOURCE_AMOUNT && ! $money->currency->is($base->currency);
    }
}
