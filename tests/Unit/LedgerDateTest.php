<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;

it('keeps the calendar day a date shows in its own timezone', function () {
    $lateInCairo = new DateTimeImmutable('2027-01-31 23:30', new DateTimeZone('Africa/Cairo'));

    expect(LedgerDate::parse($lateInCairo)->format('Y-m-d H:i e'))->toBe('2027-01-31 00:00 UTC')
        ->and(LedgerDate::parse('2028-02-29')->format('Y-m-d'))->toBe('2028-02-29');
});

it('refuses anything but a real Y-m-d day', function (string $date) {
    LedgerDate::parse($date);
})->with(['2027-02-29', '2027-13-01', '2027-1-1', '01/02/2027', 'tomorrow', '', '2027-01-01 10:00', "2027-01-01\n"])->throws(InvalidDate::class);

it('takes today from the application timezone', function () {
    config(['app.timezone' => 'Africa/Cairo']);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-31 23:30', 'UTC'));

    expect(LedgerDate::today()->format('Y-m-d'))->toBe('2027-02-01');
});
