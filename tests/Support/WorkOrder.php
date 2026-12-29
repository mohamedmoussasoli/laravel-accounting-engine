<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Contracts\Postable;
use MohamedMoussaSoli\Accounting\Linking\HasAccountingEntries;
use MohamedMoussaSoli\Accounting\Linking\PostingData;

/**
 * A document of a factory, which knows what its events cost.
 *
 * @property int $id
 * @property array<string, array<string, string>> $amounts by event
 * @property array<string, string> $days by event
 * @property string|null $cost_center
 */
final class WorkOrder extends Model implements Postable
{
    use HasAccountingEntries;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['amounts' => 'array', 'days' => 'array'];

    public function toPosting(string $event): PostingData
    {
        $data = PostingData::make()->on($this->days[$event])->currency('EGP')->reference("WO-{$this->id}");

        foreach ($this->amounts[$event] as $name => $amount) {
            $data->amount($name, $amount);
        }

        return $this->cost_center === null ? $data : $data->dimension('cost_center', $this->cost_center);
    }
}
