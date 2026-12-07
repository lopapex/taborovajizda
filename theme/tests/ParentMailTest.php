<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Home.php';
require_once dirname(__DIR__) . '/app/MailLayout.php';
require_once dirname(__DIR__) . '/app/Payment.php';
require_once dirname(__DIR__) . '/app/ParentMail.php';
require_once dirname(__DIR__) . '/app/Registrations.php';
require_once dirname(__DIR__) . '/app/Forms/RegistrationHandler.php';

use TaborovaJizda\Theme\MailLayout;
use TaborovaJizda\Theme\ParentMail;

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$job = ['body' => "Dobrý den,\nvezměte {deti} kartičku <pojišťovny> & léky.\n\nVíc na https://taborovajizda.cz/dokumenty/.", 'year' => 2027];
$message = ParentMail::message($job, ['children' => 'Anna Nováková, Petr Novák']);
if (! str_contains($message, '<p>Dobrý den,<br>' . "\n" . 'vezměte Anna Nováková, Petr Novák kartičku &lt;pojišťovny&gt; &amp; léky.</p>')) {
    $fail('The placeholder must become the family\'s children and the text must be escaped');
}
if (! str_contains($message, '<a href="https://taborovajizda.cz/dokumenty/">https://taborovajizda.cz/dokumenty/</a>.</p>')) {
    $fail('Links must be clickable without the full stop after them');
}
if (! str_contains($message, 'na tábor Táborová jízda 2027.') || ! str_contains($message, \TaborovaJizda\Theme\Home::logo()['file'])) {
    $fail('The e-mail must have the logo and the footer naming the season');
}
if (! str_contains(ParentMail::footer(null), 'na tábor Táborová jízda.')) {
    $fail('The footer must work without a year');
}
if (MailLayout::textToHtml("Pište na info@taborovajizda.cz") !== '<p>Pište na <a href="mailto:info@taborovajizda.cz">info@taborovajizda.cz</a></p>') {
    $fail('E-mail addresses must become mailto links');
}

if (ParentMail::plainText("a\r\nb\rc <d> & e\x07") !== "a\nb\nc <d> & e") {
    $fail('Plain text keeps < > & and drops control characters');
}
if (ParentMail::plainText("tab\there") !== "tab\there") {
    $fail('Plain text keeps tabs');
}

if (! function_exists('is_email')) {
    function is_email(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
[$valid, $invalid] = ParentMail::customAddresses(" Jana@Example.com; petr@example.com,\njana@example.com  neplatna ");
if ($valid !== ['jana@example.com', 'petr@example.com'] || $invalid !== ['neplatna']) {
    $fail('Vlastní adresy: split by , ; and white space, lower-case, no duplicates, invalid ones listed');
}
$family = ['email' => 'jana@example.com', 'name' => 'Jana', 'children' => 'Eva', 'phone' => '', 'address' => '', 'registrations' => [['id' => 5, 'name' => 'Eva']]];
$own = ParentMail::customContacts($valid, [$family]);
if ($own[0] !== $family || $own[1]['email'] !== 'petr@example.com' || $own[1]['registrations'] !== []) {
    $fail('A family address keeps its children; another address goes without children');
}

echo "ParentMail tests passed\n";
