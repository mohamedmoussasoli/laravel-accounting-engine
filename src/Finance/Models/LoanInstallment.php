<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;

/**
 * What has to be paid on one day. The amounts are in minor units of the loan.
 *
 * @property int $id
 * @property int $loan_id
 * @property CarbonImmutable $starts_on the first day its interest is about
 * @property CarbonImmutable $due_on
 * @property int $principal
 * @property int $interest
 * @property int $carried interest that an earlier plan still owed
 * @property int $planned_by number of the movement that made the plan
 * @property int|null $replaced_by number of the movement that ended the plan
 */
class LoanInstallment extends Model
{
    public $timestamps = false;

    protected $table = 'loan_installments';

    protected function casts(): array
    {
        return [
            'starts_on' => AsLedgerDate::class,
            'due_on' => AsLedgerDate::class,
            'principal' => 'integer',
            'interest' => 'integer',
            'carried' => 'integer',
            'planned_by' => 'integer',
            'replaced_by' => 'integer',
        ];
    }
}
