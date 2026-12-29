<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Contracts\Postable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Linking\HasAccountingEntries;
use MohamedMoussaSoli\Accounting\Linking\PostingData;

/**
 * A document of the host application.
 *
 * @property int $id
 * @property string $issued_on
 * @property string $currency
 * @property string $net
 * @property string $tax
 * @property string|null $category
 * @property-read Customer $customer
 */
class Invoice extends Model implements Postable
{
    use HasAccountingEntries;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function issue(array $attributes = []): self
    {
        return self::query()->create($attributes + [
            'customer_id' => Customer::query()->create(['name' => 'Ali'])->id,
            'issued_on' => '2027-01-10',
            'currency' => 'EGP',
            'net' => '100.00',
            'tax' => '14.00',
        ]);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function toPosting(string $event): PostingData
    {
        $this->loadMissing('customer');

        $data = PostingData::make()
            ->on($this->issued_on)
            ->currency($this->currency)
            ->party($this->customer)
            ->reference("INV-{$this->id}")
            ->amount('net', $this->net)
            ->amount('tax', $this->tax)
            ->amount('gross', Money::of($this->net, $this->currency)->plus(Money::of($this->tax, $this->currency)));

        return $this->category === null ? $data : $data->context('category', $this->category);
    }
}
