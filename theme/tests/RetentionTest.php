<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Retention.php';

use TaborovaJizda\Theme\Retention;

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$season = ['start' => new DateTimeImmutable('2026-08-15'), 'end' => new DateTimeImmutable('2026-08-28')];
if (Retention::due($season, Retention::SENSITIVE, new DateTimeImmutable('2027-02-27'))) {
    $fail('The sensitive details stay until half a year after the camp');
}
if (! Retention::due($season, Retention::SENSITIVE, new DateTimeImmutable('2027-02-28'))) {
    $fail('Half a year after the last day the sensitive details may go');
}
if (Retention::due($season, Retention::ALL, new DateTimeImmutable('2029-08-27')) || ! Retention::due($season, Retention::ALL, new DateTimeImmutable('2029-08-28'))) {
    $fail('The whole season goes three years after the camp');
}
if (Retention::due(['start' => null, 'end' => null], Retention::SENSITIVE)) {
    $fail('Without dates nothing is due');
}
if (! in_array('rc', Retention::SENSITIVE_COLUMNS, true) || ! in_array('poznamka', Retention::SENSITIVE_COLUMNS, true)) {
    $fail('Personal ID and health notes are sensitive');
}

echo "Retention tests passed\n";
