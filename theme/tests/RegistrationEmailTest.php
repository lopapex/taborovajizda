<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Home.php';
require_once dirname(__DIR__) . '/app/MailLayout.php';
require_once dirname(__DIR__) . '/app/Registrations.php';
require_once dirname(__DIR__) . '/app/Season/Season.php';
require_once dirname(__DIR__) . '/app/PaymentQr.php';
require_once dirname(__DIR__) . '/app/Payment.php';
require_once dirname(__DIR__) . '/app/Forms/RegistrationHandler.php';
require_once dirname(__DIR__) . '/app/Forms/RegistrationEmail.php';

use TaborovaJizda\Theme\Forms\RegistrationEmail;
use TaborovaJizda\Theme\Season\Season;

function get_option(string $name, mixed $default = false): mixed
{
    return $default;
}
function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

Season::configure(dirname(__DIR__) . '/config/season.json');

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$template = ['subject' => 'Přihláška na "{tabor}"', 'body' => "<p>Dítě: {jmeno_ditete}</p>\n<p>{obsazeno}</p>\n<p>{poznamka}</p><p>{adresa}</p>", 'full' => '<p><strong>Obsazeno</strong></p>'];
$values = ['{tabor}' => 'Zombie Land', '{jmeno_ditete}' => 'Anna <b>Nová</b>', '{poznamka}' => "řádek 1\nřádek 2", '{adresa}' => ''];

$mail = RegistrationEmail::compose($template, $values, false);
if ($mail['subject'] !== 'Přihláška na "Zombie Land"') {
    $fail('Subject placeholders must be replaced as plain text');
}
if (! str_contains($mail['html'], '<p>Dítě: Anna &lt;b&gt;Nová&lt;/b&gt;</p>')) {
    $fail('Registration values must be HTML-escaped');
}
if (! str_contains($mail['html'], 'řádek 1<br>' . "\n" . 'řádek 2')) {
    $fail('Line breaks in the note must stay');
}
if (! str_contains($mail['html'], '<p>-</p>')) {
    $fail('An empty value must show as a dash');
}
if (str_contains($mail['html'], 'Obsazeno') || str_contains($mail['html'], '{obsazeno}') || str_contains($mail['html'], '<p></p>')) {
    $fail('The full-camp text must disappear without an empty paragraph');
}
if (! str_contains($mail['html'], \TaborovaJizda\Theme\Home::logo()['file']) || ! str_contains($mail['html'], 'elektronické přihlášce')) {
    $fail('The e-mail must have the logo and the footer');
}

$full = RegistrationEmail::compose($template, $values, true);
if ($full['subject'] !== 'Přihláška na "Zombie Land" (TÁBOR JIŽ OBSAZEN)' || ! str_contains($full['html'], '<p><strong>Obsazeno</strong></p>')) {
    $fail('A full camp must get the notice and the subject suffix');
}

$defaults = RegistrationEmail::defaults();
foreach (array_keys(RegistrationEmail::PLACEHOLDERS) as $placeholder) {
    // The personal ID, the address and the health notes stay out of the default: the parents know them and e-mail is not encrypted.
    $private = in_array($placeholder, ['{rodne_cislo}', '{adresa}', '{poznamka}'], true);
    $used = str_contains($defaults['body'] . $defaults['subject'], $placeholder);
    if ($private && $used) {
        $fail("The default text must not show $placeholder");
    }
    // The prices are in the payment section of Platba, the child's details in {souhrn_deti}.
    $elsewhere = ['{mapa_cz}', '{ucet}', '{splatnost}', '{email_tabora}', '{web}', '{pocet_deti}', '{cena}', '{cena_sourozenec}', '{datum_narozeni}', '{spolubydlici}', '{nastup}', '{vystup}', '{poznamka}'];
    if (! $private && ! $used && ! in_array($placeholder, $elsewhere, true)) {
        $fail("The default text must use $placeholder");
    }
}

$season = Season::fromArray([
    'year' => 2027, 'slug' => '2027-test', 'title' => 'Test', 'contactEmail' => 'info@example.com',
    'startDate' => null, 'endDate' => null, 'location' => null, 'ageRange' => null, 'mapCoordinates' => null,
    'price' => ['amount' => null, 'currency' => 'CZK'],
    'registration' => ['status' => 'open', 'remainingPlaces' => null, 'externalSeasonKey' => '7'],
]);
$camp = ['id' => 7, 'cena' => '5900', 'termin_od' => '2027-08-14', 'termin_do' => '2027-08-27'];
$values = RegistrationEmail::values($season, $camp, [
    'firstName' => 'Anna', 'lastName' => 'Nová', 'birthDate' => '2016-05-02', 'note' => null,
    'arrival' => 'HK', 'departure' => 'TÁBOR', 'contactPhone' => '+420777111222',
]);
$expected = [
    '{tabor}' => 'Test', '{rok}' => '2027', '{termin}' => "\u{200C}14. 8. – 27. 8.", '{cena}' => '5900', '{cena_sourozenec}' => '5400',
    '{jmeno_ditete}' => 'Anna Nová', '{datum_narozeni}' => '2. 5. 2016', '{poznamka}' => '',
    '{nastup}' => 'Hradec Králové', '{vystup}' => 'Budu vyzvednut na táboře', '{kontakt_telefon}' => '777 111 222',
];
foreach ($expected as $placeholder => $value) {
    if ($values[$placeholder] !== $value) {
        $fail("Unexpected $placeholder: " . var_export($values[$placeholder], true));
    }
}
if ($values['{mapa}'] !== '' || $values['{mapa_cz}'] !== '') {
    $fail('Without a place there is no map link');
}
$placed = RegistrationEmail::campValues(Season::fromArray([
    'year' => 2027, 'slug' => '2027-test', 'title' => 'Test', 'contactEmail' => 'info@example.com',
    'startDate' => null, 'endDate' => null, 'location' => 'Plátěná osada, Splzov', 'ageRange' => null, 'mapCoordinates' => ['lat' => 50.6, 'lon' => 15.2],
    'price' => ['amount' => null, 'currency' => 'CZK'],
    'registration' => ['status' => 'open', 'remainingPlaces' => null, 'externalSeasonKey' => '7'],
]), $camp);
if ($placed['{mapa}'] !== 'https://www.google.com/maps/search/?api=1&query=50.6%2C15.2' || ! str_starts_with($placed['{mapa_cz}'], 'https://mapy.cz/zakladni?x=15.2&y=50.6')) {
    $fail('The map links must be the same as on the home page: ' . $placed['{mapa}'] . ' ' . $placed['{mapa_cz}']);
}
if (array_diff(array_keys(RegistrationEmail::PLACEHOLDERS), array_keys($values), ['{obsazeno}', '{platba}', '{souhrn_deti}']) !== []) {
    $fail('Every documented placeholder must get a value');
}

// Siblings in one registration: one e-mail with every child.
$sibling = RegistrationEmail::values($season, $camp, [
    'firstName' => 'Petr', 'lastName' => 'Nový', 'birthDate' => '2018-01-03', 'note' => 'žádné',
    'arrival' => 'HK', 'departure' => 'ŽBK', 'contactPhone' => '+420777111222',
]);
$third = ['{jmeno_ditete}' => 'Ema Nová'] + $sibling;
$merged = RegistrationEmail::mergeValues([$values, $sibling, $third]);
if ($merged['{jmeno_ditete}'] !== 'Anna Nová, Petr Nový a Ema Nová') {
    $fail('The names of all children must be joined: ' . $merged['{jmeno_ditete}']);
}
if ($merged['{nastup}'] !== 'Hradec Králové' || $merged['{vystup}'] !== "Anna Nová: Budu vyzvednut na táboře\nPetr Nový: Žamberk\nEma Nová: Žamberk") {
    $fail('A shared value shows once, different ones per child: ' . var_export($merged['{vystup}'], true));
}
if ($merged['{kontakt_telefon}'] !== '777 111 222' || RegistrationEmail::mergeValues([$values]) !== $values) {
    $fail('Family values come from the first child; one child stays as it is');
}
$summary = RegistrationEmail::summary([$values, ['{jmeno_ditete}' => 'Petr <Nový>'] + $sibling]);
if (substr_count($summary, '<p><strong>') !== 2 || ! str_contains($summary, 'Petr &lt;Nový&gt;') || str_contains($summary, 'Zdravotní')) {
    $fail('The summary has an escaped paragraph per child and no health notes');
}
$mail = RegistrationEmail::compose(RegistrationEmail::defaults(), $merged, false, [RegistrationEmail::SUMMARY => $summary]);
if (! str_contains($mail['html'], $summary) || str_contains($mail['html'], '<p><p>') || str_contains($mail['html'], '{souhrn_deti}')) {
    $fail('The summary replaces its own paragraph in the default text');
}

echo "RegistrationEmail tests passed\n";
