<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/PaidStatus.php';

use TaborovaJizda\Theme\PaidStatus;

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$today = new DateTimeImmutable('2026-11-30');
$cases = [
    [['year' => 2027, 'start' => new DateTimeImmutable('2027-08-14'), 'end' => new DateTimeImmutable('2027-08-27')], true],
    [['year' => 2026, 'start' => new DateTimeImmutable('2026-08-15'), 'end' => new DateTimeImmutable('2026-08-28')], false],
    [['year' => 2026, 'start' => new DateTimeImmutable('2026-11-20'), 'end' => new DateTimeImmutable('2026-11-30')], true],
    [['year' => 2027, 'start' => null, 'end' => null], true],
    [['year' => 2025, 'start' => null, 'end' => null], false],
    [['year' => null, 'start' => null, 'end' => null], true],
];
foreach ($cases as $index => [$season, $expected]) {
    if (PaidStatus::tracked($season, $today) !== $expected) {
        $fail("Case $index: a camp is tracked until its last day, past seasons are ignored");
    }
}

$states = [
    [6200, 0, false, 'unpaid'],
    [6200, 3000, false, 'partial'],
    [6200, 6200, false, 'paid'],
    [5700, 6200, false, 'paid'],
    [6200, 0, true, 'paid'],
    [null, 0, false, 'unpaid'],
    [null, 100, false, 'paid'],
];
foreach ($states as [$expected, $received, $manual, $state]) {
    if (PaidStatus::state($expected, $received, $manual) !== $state) {
        $fail("Expected $state for " . json_encode([$expected, $received, $manual]));
    }
}
if (! PaidStatus::matches('partial', PaidStatus::UNPAID) || PaidStatus::matches('partial', PaidStatus::PAID) || ! PaidStatus::matches('paid', PaidStatus::ALL)) {
    $fail('A partial payment counts as unpaid');
}

$contacts = [
    ['email' => 'a@example.com', 'children' => 'Anna, Petr', 'registrations' => [['id' => 1, 'name' => 'Anna'], ['id' => 2, 'name' => 'Petr']]],
    ['email' => 'b@example.com', 'children' => 'Eva', 'registrations' => [['id' => 3, 'name' => 'Eva']]],
];
$statuses = [1 => ['state' => 'paid'], 2 => ['state' => 'partial'], 3 => ['state' => 'paid']];
$unpaid = PaidStatus::filterContacts($contacts, $statuses, PaidStatus::UNPAID);
if (count($unpaid) !== 1 || $unpaid[0]['registrations'] !== [['id' => 2, 'name' => 'Petr']] || $unpaid[0]['children'] !== 'Petr') {
    $fail('Unpaid: only families with an unpaid child, and only those children');
}
if (count(PaidStatus::filterContacts($contacts, $statuses, PaidStatus::PAID)) !== 2 || PaidStatus::filterContacts($contacts, $statuses, PaidStatus::ALL) !== $contacts) {
    $fail('Paid keeps families with a paid child; all keeps everything');
}
if (PaidStatus::filterContacts($contacts, [], PaidStatus::PAID) !== []) {
    $fail('A child without a status is unpaid');
}

echo "PaidStatus tests passed\n";
