<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Banking;

enum ReconciliationKind: string
{
    /** Entries from before the first statement, which its opening balance covers. */
    case Opening = 'opening';

    /** Found by the package. */
    case Automatic = 'automatic';

    /** Chosen by a person. */
    case Manual = 'manual';

    /** Posted from the statement line itself, such as a bank charge. */
    case Recorded = 'recorded';

    /** An entry and its reversal, which the bank never saw. */
    case Offset = 'offset';
}
