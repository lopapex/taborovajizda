<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Forms/RegistrationEmail.php';
require_once dirname(__DIR__) . '/app/Season/Season.php';

use TaborovaJizda\Theme\Forms\RegistrationEmail;
use TaborovaJizda\Theme\Season\Season;

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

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

$full = RegistrationEmail::compose($template, $values, true);
if ($full['subject'] !== 'Přihláška na "Zombie Land" (TÁBOR JIŽ OBSAZEN)' || ! str_contains($full['html'], '<p><strong>Obsazeno</strong></p>')) {
    $fail('A full camp must get the notice and the subject suffix');
}

$defaults = RegistrationEmail::defaults();
foreach (array_keys(RegistrationEmail::PLACEHOLDERS) as $placeholder) {
    if ($placeholder !== '{obsazeno}' && ! str_contains($defaults['body'] . $defaults['subject'], $placeholder)) {
        $fail("The default text must use $placeholder like the original e-mail");
    }
}

echo "RegistrationEmail tests passed\n";
