<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/ParentMail.php';

use TaborovaJizda\Theme\ParentMail;

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$job = ['body' => "Dobrý den,\nvezměte {deti} kartičku pojišťovny.", 'year' => 2027];
$message = ParentMail::message($job, ['children' => 'Anna Nováková, Petr Novák']);
if (! str_starts_with($message, "Dobrý den,\nvezměte Anna Nováková, Petr Novák kartičku pojišťovny.\n\n-- \n")) {
    $fail('The placeholder must become the family\'s children');
}
if (! str_contains($message, 'na tábor Táborová jízda 2027.')) {
    $fail('The footer must name the season');
}
if (! str_contains(ParentMail::footer(null), 'na tábor Táborová jízda.')) {
    $fail('The footer must work without a year');
}

if (ParentMail::plainText("a\r\nb\rc <d> & e\x07") !== "a\nb\nc <d> & e") {
    $fail('Plain text keeps < > & and drops control characters');
}
if (ParentMail::plainText("tab\there") !== "tab\there") {
    $fail('Plain text keeps tabs');
}

echo "ParentMail tests passed\n";
