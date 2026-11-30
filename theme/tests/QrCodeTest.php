<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/QrCode.php';
require_once dirname(__DIR__) . '/app/PaymentQr.php';

use TaborovaJizda\Theme\PaymentQr;
use TaborovaJizda\Theme\QrCode;

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

// Reed–Solomon: the 1-M "HELLO WORLD" example of the standard's tutorials.
$data = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17];
if (QrCode::errorCorrection($data, 10) !== [196, 35, 39, 119, 235, 215, 231, 226, 93, 23]) {
    $fail('Reed–Solomon codewords differ from the reference');
}
// Format strings of level M from the standard's table.
$format = [0 => 0b101010000010010, 1 => 0b101000100100101, 4 => 0b100010111111001, 6 => 0b100111110010111, 7 => 0b100101010100000];
foreach ($format as $mask => $bits) {
    if (QrCode::formatBits($mask) !== $bits) {
        $fail("Format bits of mask $mask differ from the standard");
    }
}
// Version information strings from the standard's table.
foreach ([7 => 0x07C94, 8 => 0x085BC, 10 => 0x0A4D3] as $version => $bits) {
    if (QrCode::versionBits($version) !== $bits) {
        $fail("Version bits of version $version differ from the standard");
    }
}

$payload = 'SPD*1.0*ACC:CZ6501000000273094190207*AM:5900.00*CC:CZK*DT:20270630*X-VS:2027000123*MSG:TABOR 2027 ANNA UKAZKOVA';
$matrix = QrCode::matrix($payload);
$size = count($matrix);
if ($size !== 17 + 4 * 7 || count($matrix[0]) !== $size) {
    $fail("A " . strlen($payload) . "-byte payload must make a version 7 symbol (with version bits), got $size modules");
}
// Finder patterns in three corners and the dark module.
foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$x, $y]) {
    if (! $matrix[$y][$x] || ! $matrix[$y + 3][$x + 3] || $matrix[$y + 1][$x + 1] || ! $matrix[$y + 6][$x + 6]) {
        $fail('Finder pattern is wrong');
    }
}
if (! $matrix[$size - 8][8]) {
    $fail('The dark module is missing');
}
$png = QrCode::png($payload);
if (! str_starts_with($png, "\x89PNG\r\n\x1A\n") || unpack('N', substr($png, 16, 4))[1] !== (45 + 8) * 6) {
    $fail('PNG header or size is wrong');
}
if (count(QrCode::matrix(str_repeat('x', 210))) !== 57) {
    $fail('A 210-byte payload must make a version 10 symbol');
}

// QR Platba: the IBAN of 27-3094190207/0100 and the SPD string.
if (PaymentQr::iban('27-3094190207/0100') !== 'CZ7001000000273094190207' || PaymentQr::iban('12/34') !== null) {
    $fail('Unexpected IBAN: ' . PaymentQr::iban('27-3094190207/0100'));
}
$spd = PaymentQr::spd('27-3094190207/0100', 5900, '1234', 'Tábor 2027 Anna Ukázková*');
if ($spd !== 'SPD*1.0*ACC:CZ7001000000273094190207*AM:5900.00*CC:CZK*X-VS:1234*MSG:TABOR 2027 ANNA UKAZKOVA') {
    $fail('Unexpected SPD: ' . $spd);
}
if (PaymentQr::symbol('46') !== '46' || PaymentQr::symbol(PaymentQr::SAMPLE) !== PaymentQr::SAMPLE_SYMBOL || PaymentQr::symbol('165512/1234') !== '') {
    $fail('The variable symbol is the registration number, never a personal ID');
}
if (PaymentQr::spd('27-3094190207/0100', null, '165512/1234', '') !== 'SPD*1.0*ACC:CZ7001000000273094190207' || PaymentQr::spd('27-3094190207/0100', null, '', '') !== 'SPD*1.0*ACC:CZ7001000000273094190207') {
    $fail('Unknown values must stay out of the SPD string');
}

echo "QrCode tests passed\n";
