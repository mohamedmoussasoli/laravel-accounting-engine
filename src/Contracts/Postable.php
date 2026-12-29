<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

use MohamedMoussaSoli\Accounting\Linking\PostingData;

/**
 * A model of the host application with financial events, such as an invoice.
 */
interface Postable
{
    /**
     * The amounts of one event, by name. Which accounts they reach is up to the
     * posting rule of the event.
     */
    public function toPosting(string $event): PostingData;
}
