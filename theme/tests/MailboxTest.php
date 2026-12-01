<?php

declare(strict_types=1);

$app = dirname(__DIR__) . '/app';
foreach (['Mail/ImapException', 'Mail/ImapLiteral', 'Mail/ImapClient', 'Mail/MimeMessage', 'Mail/MimeBuilder', 'MailLayout', 'Mailbox', 'Secret'] as $file) {
    require_once "$app/$file.php";
}

use TaborovaJizda\Theme\Mail\ImapClient;
use TaborovaJizda\Theme\Mail\MimeBuilder;
use TaborovaJizda\Theme\Mail\MimeMessage;
use TaborovaJizda\Theme\Mailbox;
use TaborovaJizda\Theme\Secret;

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

// IMAP responses: lists, quoted strings, NIL, literals and sections with spaces.
$header = "From: =?UTF-8?B?SmFuYSBOb3bDoQ==?= <Jana@Example.com>\r\nSubject: Dotaz\r\n\r\n";
$fetch = '* 3 FETCH (UID 42 FLAGS (\\Seen \\Answered) RFC822.SIZE 1234 INTERNALDATE "01-Dec-2026 10:15:00 +0100" BODY[HEADER.FIELDS (FROM SUBJECT)] {' . strlen($header) . "}\r\n" . $header . ")\r\n";
$data = ImapClient::fetchData($fetch);
if (($data['UID'] ?? null) !== '42' || ($data['FLAGS'] ?? null) !== ['\\Seen', '\\Answered'] || ($data['BODY[HEADER.FIELDS (FROM SUBJECT)]'] ?? null) !== $header) {
    $fail('FETCH data is read with its literal: ' . var_export($data, true));
}
if (ImapClient::parse('(\\HasNoChildren \\Sent) "/" NIL "a \\"b\\""') !== [['\\HasNoChildren', '\\Sent'], '/', null, 'a "b"']) {
    $fail('Lists, quoted strings and NIL are parsed');
}
if (ImapClient::fetchData('* OK still here') !== null) {
    $fail('Other responses are not FETCH data');
}
if (ImapClient::decodeFolder('Odeslan&AOk-') !== 'Odeslané' || ImapClient::decodeFolder('Ko&AWE-') !== 'Koš' || ImapClient::decodeFolder('INBOX') !== 'Doručené' || ImapClient::decodeFolder('A&-B') !== 'A&B') {
    $fail('Folder names are decoded from modified UTF-7');
}

// New and renamed folders are stored in modified UTF-7 and read back the same.
if (ImapClient::encodeFolder('Staré ročníky') !== 'Star&AOk- ro&AQ0-n&AO0-ky' || ImapClient::encodeFolder('A&B') !== 'A&-B' || ImapClient::encodeFolder('Výlety 2027') !== 'V&AP0-lety 2027') {
    $fail('Folder names are encoded to modified UTF-7: ' . ImapClient::encodeFolder('Staré ročníky'));
}
foreach (['Přihlášky 2027', 'Účtenky & faktury', 'Žluťoučký kůň', '日本'] as $name) {
    if (ImapClient::decodeFolder(ImapClient::encodeFolder($name)) !== $name) {
        $fail('Folder name survives encoding: ' . $name);
    }
}

// Headers of the list.
$summary = MimeMessage::parseHeaders($header);
if ($summary->addresses('from') !== [['name' => 'Jana Nová', 'email' => 'jana@example.com']] || $summary->subject() !== 'Dotaz') {
    $fail('Encoded sender names are decoded and addresses lower-cased');
}
if (MimeMessage::parseHeaders("Subject:\r\n\r\n")->subject() !== '(bez předmětu)') {
    $fail('A message without subject says so');
}

// A Czech e-mail: windows-1250 quoted-printable text, HTML, an embedded picture and a file with a RFC 2231 name.
$raw = implode("\r\n", [
    'From: "Novák, Petr" <petr@example.com>, =?iso-8859-2?Q?Eva_=A9t=ECp=E1nkov=E1?= <eva@example.com>',
    'To: info@taborovajizda.cz',
    'Subject: =?windows-1250?Q?P=F8ihl=E1=9Aka?= =?utf-8?B?IOKAkyBkb3Rheg==?=',
    'Date: Tue, 01 Dec 2026 09:15:00 +0000',
    'Message-ID: <abc@example.com>',
    'MIME-Version: 1.0',
    'Content-Type: multipart/mixed; boundary="mix"',
    '',
    '--mix',
    'Content-Type: multipart/related; boundary="rel"',
    '',
    '--rel',
    'Content-Type: multipart/alternative; boundary=alt',
    '',
    '--alt',
    'Content-Type: text/plain; charset=windows-1250',
    'Content-Transfer-Encoding: quoted-printable',
    '',
    'Dobr=FD den, pos=EDl=E1m p=F8ihl=E1=9Aku.=',
    ' Dekuji.',
    '--alt',
    'Content-Type: text/html; charset=utf-8',
    'Content-Transfer-Encoding: base64',
    '',
    base64_encode('<p>Dobrý den <img src="cid:logo@x"></p>'),
    '--alt--',
    '--rel',
    'Content-Type: image/png',
    'Content-Transfer-Encoding: base64',
    'Content-ID: <logo@x>',
    '',
    base64_encode('PNGDATA'),
    '--rel--',
    '--mix',
    'Content-Type: application/pdf',
    'Content-Transfer-Encoding: base64',
    "Content-Disposition: attachment; filename*=UTF-8''Posudek%20l%C3%A9ka%C5%99e.pdf",
    '',
    base64_encode('%PDF-1.4'),
    '--mix--',
    '',
]);
$message = MimeMessage::parse($raw);
if ($message->subject() !== 'Přihláška – dotaz') {
    $fail('Encoded words in different charsets join into one subject: ' . $message->subject());
}
if ($message->addresses('from') !== [['name' => 'Novák, Petr', 'email' => 'petr@example.com'], ['name' => 'Eva Štěpánková', 'email' => 'eva@example.com']]) {
    $fail('A comma inside a quoted name does not split the address: ' . var_export($message->addresses('from'), true));
}
if ($message->text !== 'Dobrý den, posílám přihlášku. Dekuji.') {
    $fail('windows-1250 quoted-printable text becomes UTF-8 with soft breaks joined: ' . var_export($message->text, true));
}
if ($message->html !== '<p>Dobrý den <img src="cid:logo@x"></p>') {
    $fail('The HTML part is decoded');
}
$files = array_column($message->attachments, null, 'name');
if (! isset($files['Posudek lékaře.pdf']) || $files['Posudek lékaře.pdf']['data'] !== '%PDF-1.4' || $files['Posudek lékaře.pdf']['inline']) {
    $fail('The RFC 2231 file name is decoded and the file is an attachment: ' . var_export(array_keys($files), true));
}
$picture = $message->attachments[0];
if ($picture['cid'] !== 'logo@x' || ! $picture['inline'] || $picture['data'] !== 'PNGDATA') {
    $fail('An embedded picture keeps its Content-ID');
}
if ($message->date()?->getTimestamp() !== gmmktime(9, 15, 0, 12, 1, 2026)) {
    $fail('The date is read');
}

// The sandboxed frame: the embedded picture inline, pictures from the internet blocked unless asked for.
$document = Mailbox::document($message, false);
if (! str_contains($document, 'data:image/png;base64,' . base64_encode('PNGDATA')) || ! str_contains($document, "img-src data:\"") || ! str_contains($document, '<base target="_blank">')) {
    $fail('The message frame shows embedded pictures and blocks remote ones');
}
if (! str_contains(Mailbox::document($message, true), 'img-src data: https: http:')) {
    $fail('Remote pictures load on request');
}

// Plain text from HTML-only mail, for quoting.
$htmlOnly = MimeMessage::parse("Content-Type: text/html; charset=utf-8\r\n\r\n<style>p{}</style><p>První&nbsp;řádek</p><p>Druhý<br>řádek</p>");
if ($htmlOnly->plainText() !== "První\u{a0}řádek\nDruhý\nřádek") {
    $fail('HTML becomes text for the quote: ' . var_export($htmlOnly->plainText(), true));
}

// Raw 8-bit header from an old client.
if (MimeMessage::decodeHeader("Dotaz na t\xE1bor") !== 'Dotaz na tábor') {
    $fail('Raw windows-1250 headers become UTF-8');
}

// Who a reply goes to and which parent the message belongs to.
$own = 'info@taborovajizda.cz';
$replyTo = MimeMessage::parse("From: Jana <jana@example.com>\r\nReply-To: Jana Doma <jana.doma@example.com>\r\nTo: $own\r\n\r\nx");
if (array_column(Mailbox::replyTo($replyTo, $own), 'email') !== ['jana.doma@example.com']) {
    $fail('Replies go to Reply-To');
}
$ours = MimeMessage::parse("From: Táborová jízda <$own>\r\nTo: petr@example.com, eva@example.com\r\n\r\nx");
if (array_column(Mailbox::replyTo($ours, $own), 'email') !== ['petr@example.com', 'eva@example.com']) {
    $fail('A reply to our own sent e-mail goes to its recipients');
}
$group = MimeMessage::parse("From: Jana <jana@example.com>\r\nTo: $own, Petr <petr@example.com>\r\nCc: eva@example.com, jana@example.com\r\nSubject: RE: Doprava\r\n\r\nx");
$all = Mailbox::answer($group, 'all', $own);
if ($all['to'] !== ['jana@example.com'] || $all['cc'] !== ['petr@example.com', 'eva@example.com'] || $all['subject'] !== 'RE: Doprava') {
    $fail('Reply to all copies everyone but us and the sender, and keeps Re: ' . var_export($all, true));
}
$forward = Mailbox::answer($group, 'forward', $own);
if ($forward['to'] !== [] || $forward['subject'] !== 'Fwd: RE: Doprava' || Mailbox::answer($group, 'reply', $own)['cc'] !== []) {
    $fail('Forward starts empty with Fwd:, a plain reply copies nobody');
}
$parents = ['petr@example.com' => ['name' => 'Petr Novák', 'phone' => '777 111 222', 'children' => 'Anna Nováková']];
$found = Mailbox::parentFor([['name' => '', 'email' => $own], ['name' => 'Petr', 'email' => 'Petr@Example.com']], $parents, $own);
if (($found['phone'] ?? '') !== '777 111 222' || ($found['email'] ?? '') !== 'petr@example.com') {
    $fail('The parent is found by e-mail regardless of case, skipping our own address');
}
if (Mailbox::parentFor([['name' => '', 'email' => 'cizi@example.com']], $parents, $own) !== null) {
    $fail('An unknown address has no parent');
}

// The quote under a reply.
$quote = Mailbox::quote($message);
if (! str_contains($quote, 'Novák, Petr &lt;petr@example.com&gt; napsal(a):') || ! str_contains($quote, '<blockquote') || ! str_contains($quote, 'posílám přihlášku')) {
    $fail('The reply quotes the original with its author: ' . $quote);
}

// The sent copy reads back as the same e-mail.
$attachment = tempnam(sys_get_temp_dir(), 'tj');
file_put_contents($attachment, 'obsah souboru');
$copy = MimeBuilder::build(
    ['from' => MimeBuilder::address($own, 'Táborová jízda'), 'to' => ['petr@example.com'], 'cc' => ['eva@example.com'], 'subject' => 'Re: Přihláška', 'messageId' => '<1@taborovajizda.cz>', 'inReplyTo' => '<abc@example.com>', 'references' => '<abc@example.com>'],
    '<p>Dobrý den</p>',
    'Dobrý den',
    [['name' => 'pokyny.pdf', 'path' => $attachment]]
);
unlink($attachment);
$back = MimeMessage::parse($copy);
if ($back->subject() !== 'Re: Přihláška' || $back->addresses('from') !== [['name' => 'Táborová jízda', 'email' => $own]] || $back->html !== '<p>Dobrý den</p>' || $back->text !== 'Dobrý den') {
    $fail('The sent copy keeps subject, sender and both bodies');
}
if (($back->attachments[0]['name'] ?? '') !== 'pokyny.pdf' || ($back->attachments[0]['data'] ?? '') !== 'obsah souboru' || ($back->headers['in-reply-to'][0] ?? '') !== '<abc@example.com>') {
    $fail('The sent copy keeps the file and the thread');
}
if (preg_match("/(?<!\r)\n/", $copy)) {
    $fail('The sent copy uses CRLF line ends');
}

// The password typed in Pošta: stored encrypted, opened only with the same key (WordPress ships sodium_compat when PHP has no sodium).
if (function_exists('sodium_crypto_secretbox')) {
    $key = str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $secret = Secret::encrypt('abc def ěš', $key);
    if (str_contains(base64_decode($secret), 'abc def') || Secret::decrypt($secret, $key) !== 'abc def ěš') {
        $fail('The mailbox password is encrypted and decrypted');
    }
    if (Secret::decrypt($secret, str_repeat('x', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)) !== null || Secret::decrypt('nonsense', $key) !== null) {
        $fail('A wrong key or broken value gives no password');
    }
}

echo "Mailbox tests passed\n";
