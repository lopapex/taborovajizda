<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Home.php';
require_once dirname(__DIR__) . '/app/MailLayout.php';
require_once dirname(__DIR__) . '/app/Season/Season.php';
require_once dirname(__DIR__) . '/app/QrCode.php';
require_once dirname(__DIR__) . '/app/PaymentQr.php';
require_once dirname(__DIR__) . '/app/Payment.php';
require_once dirname(__DIR__) . '/app/ParentMail.php';
require_once dirname(__DIR__) . '/app/Registrations.php';
require_once dirname(__DIR__) . '/app/Forms/RegistrationHandler.php';

use TaborovaJizda\Theme\ParentMail;
use TaborovaJizda\Theme\Payment;
use TaborovaJizda\Theme\Season\Season;

$options = [];
function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['options'][$name] ?? $default;
}
function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}
function esc_attr(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}
function esc_url(string $url): string
{
    return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}
function admin_url(string $path): string
{
    return 'https://example.test/wp-admin/' . $path;
}
function home_url(string $path): string
{
    return 'https://example.test' . $path;
}
function add_query_arg(array $args, string $url): string
{
    return $url . '?' . http_build_query($args);
}
function wp_salt(string $scheme): string
{
    return 'salt';
}

Season::configure(dirname(__DIR__) . '/config/season.json');

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$settings = Payment::defaults();
$camp = ['id' => 7, 'cena' => '5900'];
// The sibling discount is the active season's (season.json), so it can change from year to year.
$siblingPrice = 5900 - Season::current()->siblingDiscount();
if (Payment::amounts($settings, $camp) !== [5900, $siblingPrice]) {
    $fail('Without own prices the camp price and the season\'s sibling discount apply');
}
if (Payment::amounts(['price' => 6200, 'sibling' => 5600] + $settings, $camp) !== [6200, 5600]) {
    $fail('The prices set in Platba win');
}
if (Payment::problem($settings, null) !== 'Vyplňte cenu tábora.' || Payment::problem(['account' => '12/34'] + $settings, $camp) === null || Payment::problem($settings, $camp) !== null) {
    $fail('Payment needs a valid account and a price');
}

$settings['due'] = '2027-06-30';
$section = Payment::section($settings, $camp, [['reference' => '41', 'name' => 'Anna <Nová>'], ['reference' => '42', 'name' => 'Petr Nový']]);
if (substr_count($section, '<img ') !== 2 || ! str_contains($section, 'Anna &lt;Nová&gt;')) {
    $fail('Every child gets an escaped name and its own code');
}
if (! str_contains($section, "5\u{00A0}900\u{00A0}Kč") || ! str_contains($section, number_format($siblingPrice, 0, '', "\u{00A0}") . "\u{00A0}Kč")) {
    $fail('The first child pays the price, a sibling the sibling price');
}
if (! str_contains($section, 'r=41&amp;u=27-3094190207%2F0100&amp;a=5900&amp;s=') || ! str_contains($section, 'r=42&amp;u=27-3094190207%2F0100&amp;a=' . $siblingPrice . '&amp;s=')) {
    $fail('The code links carry the registration, account and amount; the date is set when the code is drawn');
}
if (str_contains($section, '{') || str_contains($section, '<p><table')) {
    $fail('All payment placeholders must be replaced and the codes must not sit in a paragraph');
}
if (! str_contains($section, '30. 6. 2027') || ! str_contains($section, '<strong>27-3094190207/0100</strong>')) {
    $fail('The text must show the due date and the account');
}

if (Payment::forRegistration($camp, [['reference' => '41', 'name' => 'Anna']], false) !== Payment::defaults()['off']) {
    $fail('Switched off, the confirmation gets the sentence that the payment will follow');
}
$draft = ['off' => '<p>Návrh</p>'] + $settings;
if (Payment::forRegistration($camp, [['reference' => '41', 'name' => 'Anna']], false, $draft) !== '<p>Návrh</p>' || Payment::forRegistration($camp, [], true, $draft) !== '') {
    $fail('The e-mail editor previews its draft settings; a full camp still gets nothing');
}
if (! str_contains(Payment::forRegistration($camp, [['reference' => '41', 'name' => 'Anna']], false, ['enabled' => true] + $settings), 'r=41')) {
    $fail('A draft switched on previews the QR code before it is saved');
}
$options['tj_payment_bulk'] = ['account' => '19-2000145399/0800'];
if (Payment::settings(Payment::BULK)['account'] !== '19-2000145399/0800' || Payment::settings()['account'] !== '27-3094190207/0100' || Payment::settings(Payment::BULK)['text'] !== Payment::defaults()['text']) {
    $fail('Napsat rodičům keeps its own payment settings on the same defaults');
}
unset($options['tj_payment_bulk']);
$options['tj_payment'] = ['enabled' => true] + $settings;
if (! str_contains(Payment::forRegistration($camp, [['reference' => '41', 'name' => 'Anna']], false), 'r=41') || Payment::forRegistration($camp, [['reference' => '41', 'name' => 'Anna']], true) !== '') {
    $fail('Switched on, the confirmation gets the code; a full camp gets nothing');
}

$options['tj_payment_sent'] = [41];
$contacts = [
    ['email' => 'a@example.com', 'registrations' => [['id' => 41, 'name' => 'Anna'], ['id' => 42, 'name' => 'Petr']]],
    ['email' => 'b@example.com', 'registrations' => [['id' => 41, 'name' => 'Anna']]],
];
$left = Payment::withoutSent($contacts);
if (count($left) !== 1 || $left[0]['registrations'] !== [['id' => 42, 'name' => 'Petr']]) {
    $fail('Children who got the payment in the confirmation are skipped, and so are families left with none');
}

$job = ['body' => "Dobrý den,\n\n{platba}\n\nTěšíme se", 'year' => 2027, 'payment' => ['settings' => $settings, 'camp' => $camp]];
$message = ParentMail::message($job, ['children' => 'Petr', 'registrations' => [['id' => 42, 'name' => 'Petr']]]);
if (! str_contains($message, 'r=42') || str_contains($message, '{platba}') || strpos($message, 'r=42') > strpos($message, 'Těšíme se')) {
    $fail('The bulk e-mail puts the section where {platba} is');
}
$job['body'] = 'Dobrý den';
if (! str_contains(ParentMail::message($job, ['children' => 'Petr', 'registrations' => [['id' => 42, 'name' => 'Petr']]]), 'r=42')) {
    $fail('Without {platba} the section goes at the end');
}
$job['payment'] = null;
$job['body'] = "Dobrý den\n\n{platba}";
if (str_contains(ParentMail::message($job, ['children' => 'Petr']), '{platba}')) {
    $fail('Without payment {platba} disappears');
}

$siblings = Payment::siblingsOf([
    ['id' => 1, 'kontakt_email' => 'Jana@Example.com ', 'kontakt_tel' => '+420 777 111 222'],
    ['id' => 2, 'kontakt_email' => 'karel@example.com', 'kontakt_tel' => '777111222'],
    ['id' => 3, 'kontakt_email' => 'jana@example.com', 'kontakt_tel' => ''],
    ['id' => 4, 'kontakt_email' => 'eva@example.com', 'kontakt_tel' => ''],
    ['id' => 5, 'kontakt_email' => '', 'kontakt_tel' => ''],
    ['id' => 6, 'kontakt_email' => '', 'kontakt_tel' => ''],
]);
if ($siblings !== [2 => true, 3 => true]) {
    $fail('A sibling has an earlier registration with the same e-mail or phone; empty contacts match nobody: ' . json_encode($siblings));
}
$section = Payment::section($settings, $camp, [['reference' => '43', 'name' => 'Ota', 'sibling' => true]]);
if (! str_contains($section, 'a=' . $siblingPrice) || ! str_contains($section, '(sourozenec)') || ! str_contains($section, 'stejným e-mailem nebo telefonem')) {
    $fail('A detected sibling pays the sibling price and the e-mail says why');
}
$section = Payment::section($settings, $camp, [['reference' => '44', 'name' => 'Ema', 'sibling' => true], ['reference' => '45', 'name' => 'Max', 'sibling' => false]]);
if (! str_contains($section, 'r=44&amp;u=27-3094190207%2F0100&amp;a=' . $siblingPrice) || ! str_contains($section, 'r=45&amp;u=27-3094190207%2F0100&amp;a=5900')) {
    $fail('The sibling flags win over the order of the children');
}

$section = Payment::section($settings, $camp, [['reference' => '46', 'name' => 'Eva'], ['reference' => 'x', 'name' => 'Jan']]);
if (! str_contains($section, 'Variabilní symbol: <strong>46</strong>') || substr_count($section, '<br>Variabilní symbol:') !== 1) {
    $fail('Every child shows its registration number as the variable symbol; without one, nothing');
}
$job = ['body' => 'Dobrý den', 'year' => 2027, 'payment' => ['settings' => $settings, 'camp' => $camp]];
if (! str_contains(ParentMail::message($job, ['children' => 'Eva', 'registrations' => [['id' => 46, 'name' => 'Eva']]]), 'Variabilní symbol: <strong>46</strong>')) {
    $fail('The bulk e-mail shows the registration number as the variable symbol');
}

$one = Payment::section($settings, $camp, [['reference' => '48', 'name' => 'Eva']]);
if (! str_contains($one, 'Variabilní symbol: <strong>48</strong></li>') || str_contains($one, '<br>Variabilní symbol:')) {
    $fail('One child: the text shows the number itself, not again under the code');
}
$old = ['text' => str_replace('<strong>{variabilni_symbol}</strong>', '<strong>rodné číslo dítěte</strong> bez lomítka.', $settings['text'])] + $settings;
if (! str_contains(Payment::section($old, $camp, [['reference' => '48', 'name' => 'Eva']]), '<strong>48</strong>')) {
    $fail('A text saved before the placeholder gets the number too');
}

$rest = Payment::section($settings, $camp, [['reference' => '49', 'name' => 'Eva', 'sibling' => false, 'amount' => 3200]]);
if (! str_contains($rest, 'a=3200') || ! str_contains($rest, '(doplatek)')) {
    $fail('After a partial payment the code asks for the rest');
}

echo "Payment tests passed\n";
