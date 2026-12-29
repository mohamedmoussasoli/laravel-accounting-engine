<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetControl;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetScope;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;

/**
 * @property int $id
 * @property int $entity_id
 * @property int $fiscal_year_id
 * @property string $name
 * @property BudgetControl $control
 * @property BudgetScope $scope
 * @property-read FiscalYear $fiscalYear
 */
class Budget extends Model
{
    protected $table = 'budgets';

    protected function casts(): array
    {
        return ['control' => BudgetControl::class, 'scope' => BudgetScope::class];
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @return HasMany<BudgetLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }
}
