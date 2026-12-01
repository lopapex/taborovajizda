<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Mail;

/**
 * A received e-mail (RFC 822 / MIME) taken apart: decoded headers, the text
 * and HTML body in UTF-8 and the attachments. Czech mail often comes in
 * windows-1250 or ISO-8859-2; everything is converted to UTF-8.
 */
final class MimeMessage
{
    /** @var array<string, list<string>> Lower-case name => raw values. */
    public array $headers = [];
    public string $text = '';
    public string $html = '';
    /** @var list<array{index: int, name: string, type: string, size: int, data: string, cid: string, inline: bool}> */
    public array $attachments = [];

    public static function parse(string $raw): self
    {
        $message = new self();
        $raw = str_replace("\r\n", "\n", $raw);
        [$headers, $body] = self::split($raw);
        $message->headers = $headers;
        $message->part($headers, $body, 0, '');

        return $message;
    }

    /** Only the headers (as the list fetches them). */
    public static function parseHeaders(string $raw): self
    {
        $message = new self();
        [$message->headers] = self::split(str_replace("\r\n", "\n", $raw) . "\n\n");

        return $message;
    }

    /** The decoded value of the first header with this name. */
    public function header(string $name): string
    {
        $value = $this->headers[strtolower($name)][0] ?? '';

        return self::decodeHeader($value);
    }

    public function subject(): string
    {
        $subject = trim($this->header('subject'));

        return $subject === '' ? '(bez předmětu)' : $subject;
    }

    /** @return list<array{name: string, email: string}> */
    public function addresses(string $header): array
    {
        $list = [];
        foreach ($this->headers[strtolower($header)] ?? [] as $value) {
            $list = array_merge($list, self::parseAddresses($value));
        }

        return $list;
    }

    public function date(): ?\DateTimeImmutable
    {
        $time = strtotime(preg_replace('/\s*\([^)]*\)\s*$/', '', $this->header('date')) ?? '');

        return $time === false ? null : (new \DateTimeImmutable('@' . $time))->setTimezone(function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('Europe/Prague'));
    }

    /** Whether the message has files attached (judged from the top Content-Type, which is all a list has). */
    public function looksLikeAttachments(): bool
    {
        return (bool) preg_match('~^\s*multipart/(mixed|related)~i', $this->headers['content-type'][0] ?? '');
    }

    /** The text for quoting in a reply: the plain part, else the HTML without tags. */
    public function plainText(): string
    {
        if (trim($this->text) !== '') {
            return trim($this->text);
        }
        $html = preg_replace(['~<(style|script|head)\b[^>]*>.*?</\1>~is', '~<br\s*/?>~i', '~</(p|div|tr|h\d|li|blockquote)>~i'], ['', "\n", "\n"], $this->html) ?? '';

        return trim((string) preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * @param array<string, list<string>> $headers
     * @param string $parent The type of the multipart this part is in ('' at the top).
     */
    private function part(array $headers, string $body, int $depth, string $parent): void
    {
        [$type, $params] = self::contentType($headers['content-type'][0] ?? 'text/plain');
        [$disposition, $dispositionParams] = self::contentType($headers['content-disposition'][0] ?? '');
        if (str_starts_with($type, 'multipart/') && isset($params['boundary']) && $depth < 20) {
            foreach (self::multipart($body, $params['boundary']) as $part) {
                [$partHeaders, $partBody] = self::split($part);
                $this->part($partHeaders, $partBody, $depth + 1, $type);
            }
            return;
        }

        $data = self::decodeBody($body, strtolower(trim($headers['content-transfer-encoding'][0] ?? '')));
        $name = self::decodeHeader($dispositionParams['filename'] ?? $params['name'] ?? '');
        // A forwarded message: its text under ours, its files with ours (no bare .eml to download).
        if ($type === 'message/rfc822' && $disposition !== 'attachment' || $type === 'message/rfc822' && $depth < 20 && $name === '') {
            $this->forwarded(self::parse($data));
            return;
        }
        $isText = $type === 'text/plain' || $type === 'text/html';
        if ($isText && $disposition !== 'attachment' && $name === '') {
            $text = self::utf8($data, $params['charset'] ?? '');
            if ($type === 'text/html' && $this->html === '') {
                $this->html = $text;
            } elseif ($type === 'text/html' && $parent === 'multipart/mixed') {
                // Apple Mail splits the text around pictures into several HTML parts: all of them, in order.
                $this->html .= self::inner($text);
            } elseif ($type === 'text/plain' && $this->text === '') {
                $this->text = $text;
            }
            return;
        }
        // A picture between those parts (no Content-ID) is shown where it was.
        if (str_starts_with($type, 'image/') && $type !== 'image/svg+xml' && $parent === 'multipart/mixed' && $this->html !== '' && $disposition !== 'attachment' && ! isset($headers['content-id'])) {
            $cid = 'tj-inline-' . count($this->attachments);
            $headers['content-id'] = ['<' . $cid . '>'];
            $disposition = 'inline';
            $this->html .= '<p><img src="cid:' . $cid . '" alt="" style="max-width:100%;height:auto"></p>';
        }
        if ($name === '') {
            $name = match (true) {
                $type === 'message/rfc822' => 'zprava.eml',
                str_starts_with($type, 'image/') => 'obrazek.' . substr($type, 6),
                default => 'priloha',
            };
        }
        $this->attachments[] = [
            'index' => count($this->attachments),
            'name' => $name,
            'type' => $type,
            'size' => strlen($data),
            'data' => $data,
            'cid' => trim($headers['content-id'][0] ?? '', " <>\t"),
            'inline' => $disposition === 'inline' || ($disposition === '' && isset($headers['content-id'])),
        ];
    }

    /** The body of an HTML document (what is between <body> and </body>), or all of it. */
    private static function inner(string $html): string
    {
        return preg_match('~<body\b[^>]*>(.*)</body>~is', $html, $match) ? $match[1] : $html;
    }

    /** Appends a forwarded message: a small header, then its HTML or text; its files join ours. */
    private function forwarded(self $inner): void
    {
        $esc = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $from = implode(', ', array_map(static fn (array $person): string => trim($person['name'] . ' <' . $person['email'] . '>'), $inner->addresses('from')));
        $date = $inner->date()?->format('j. n. Y H:i') ?? '';
        $head = '<div style="margin:24px 0 8px;padding:8px 0 0;border-top:1px solid #dcdcde;color:#50575e;font-size:13px">Přeposlaná zpráva<br>'
            . ($from !== '' ? 'Od: ' . $esc($from) . '<br>' : '') . ($date !== '' ? 'Datum: ' . $esc($date) . '<br>' : '') . 'Předmět: ' . $esc($inner->subject()) . '</div>';
        $body = $inner->html !== '' ? self::inner($inner->html) : '<div style="white-space:pre-wrap">' . $esc($inner->text) . '</div>';
        if ($this->html === '') {
            $this->html = $this->text === '' ? '' : '<div style="white-space:pre-wrap">' . $esc($this->text) . '</div>';
        }
        $this->html .= $head . $body;
        $this->text .= "\n\n---------- Přeposlaná zpráva ----------\nPředmět: " . $inner->subject() . "\n\n" . $inner->plainText();
        foreach ($inner->attachments as $file) {
            $file['index'] = count($this->attachments);
            $this->attachments[] = $file;
        }
    }

    /** @return array{0: array<string, list<string>>, 1: string} Headers (unfolded) and body. */
    private static function split(string $raw): array
    {
        $end = strpos($raw, "\n\n");
        $head = $end === false ? $raw : substr($raw, 0, $end);
        $body = $end === false ? '' : substr($raw, $end + 2);
        $head = (string) preg_replace("/\n[ \t]+/", ' ', $head);
        $headers = [];
        foreach (explode("\n", $head) as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false && $colon > 0) {
                $headers[strtolower(trim(substr($line, 0, $colon)))][] = trim(substr($line, $colon + 1));
            }
        }

        return [$headers, $body];
    }

    /** @return list<string> */
    private static function multipart(string $body, string $boundary): array
    {
        $parts = [];
        $current = null;
        foreach (explode("\n", $body) as $line) {
            $trimmed = rtrim($line);
            if ($trimmed === '--' . $boundary . '--') {
                break;
            }
            if ($trimmed === '--' . $boundary) {
                if ($current !== null) {
                    $parts[] = $current;
                }
                $current = '';
                continue;
            }
            if ($current !== null) {
                $current .= $line . "\n";
            }
        }
        if ($current !== null) {
            $parts[] = $current;
        }

        // The line break before a boundary belongs to the boundary.
        return array_map(static fn (string $part): string => str_ends_with($part, "\n") ? substr($part, 0, -1) : $part, $parts);
    }

    /** @return array{0: string, 1: array<string, string>} Lower-case type and parameters (RFC 2231 continuations joined and decoded). */
    public static function contentType(string $value): array
    {
        $parts = explode(';', $value, 2);
        $type = strtolower(trim($parts[0]));
        $params = [];
        $extended = [];
        preg_match_all('/;?\s*([^\s=;]+)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^;]*)/', $parts[1] ?? '', $matches, PREG_SET_ORDER);
        foreach ($matches as [, $key, $raw]) {
            $key = strtolower($key);
            $raw = trim($raw);
            if (str_starts_with($raw, '"')) {
                $raw = stripslashes(substr($raw, 1, -1));
            }
            if (preg_match('/^([^*]+)\*(?:(\d+)\*?)?$/', $key, $star) || preg_match('/^([^*]+)\*(\d+)$/', $key, $star)) {
                $extended[$star[1]][(int) ($star[2] ?? 0)] = [$raw, str_ends_with($key, '*')];
                continue;
            }
            $params[$key] = $raw;
        }
        foreach ($extended as $key => $pieces) {
            ksort($pieces);
            $charset = '';
            $value = '';
            foreach ($pieces as $index => [$piece, $encoded]) {
                if ($encoded && $index === array_key_first($pieces) && preg_match("/^([^']*)'[^']*'(.*)$/s", $piece, $start)) {
                    $charset = $start[1];
                    $piece = $start[2];
                }
                $value .= $encoded ? rawurldecode($piece) : $piece;
            }
            $params[$key] = self::utf8($value, $charset);
        }

        return [$type, $params];
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body) ?? '', false),
            'quoted-printable' => quoted_printable_decode(str_replace("\n", "\r\n", $body)),
            default => $body,
        };
    }

    /** RFC 2047 encoded words (=?utf-8?B?...?=) and raw 8-bit headers to UTF-8. */
    public static function decodeHeader(string $value): string
    {
        // Whitespace between two encoded words is not part of the text.
        $value = (string) preg_replace('/(=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)\s+(?==\?[^?\s]+\?[BbQq]\?)/', '$1', $value);
        $decoded = preg_replace_callback('/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', static function (array $match): string {
            $charset = (string) preg_replace('/\*.*$/', '', $match[1]);
            $data = strtoupper($match[2]) === 'B'
                ? (string) base64_decode($match[3], false)
                : quoted_printable_decode(str_replace('_', ' ', $match[3]));

            return "\x00" . self::utf8($data, $charset) . "\x00";
        }, $value) ?? $value;
        // Raw bytes outside encoded words: Czech senders without encoding use windows-1250.
        $pieces = explode("\x00", $decoded);
        foreach ($pieces as $index => $piece) {
            if ($index % 2 === 0) {
                $pieces[$index] = self::utf8($piece, '');
            }
        }

        return trim(implode('', $pieces));
    }

    /** Text in any charset as valid UTF-8; unknown or broken text is read as windows-1250. */
    public static function utf8(string $text, string $charset): string
    {
        $charset = strtolower(trim($charset, " \"'"));
        if (in_array($charset, ['', 'utf-8', 'utf8', 'us-ascii', 'ascii'], true) && preg_match('//u', $text)) {
            return $text;
        }
        if (in_array($charset, ['', 'utf-8', 'utf8', 'us-ascii', 'ascii', 'unknown-8bit', 'x-unknown'], true)) {
            $charset = 'windows-1250';
        }
        $aliases = ['iso-8859-8-i' => 'iso-8859-8', 'ks_c_5601-1987' => 'cp949', 'x-mac-ce' => 'macCentralEurope', 'cp-850' => 'cp850'];
        $charset = $aliases[$charset] ?? $charset;
        $converted = function_exists('iconv') ? @iconv($charset, 'UTF-8//IGNORE', $text) : false;
        if (($converted === false || $converted === '') && function_exists('mb_convert_encoding') && $text !== '') {
            try {
                $converted = mb_convert_encoding($text, 'UTF-8', $charset);
            } catch (\Throwable) {
                $converted = false;
            }
        }
        if (is_string($converted) && preg_match('//u', $converted)) {
            return $converted;
        }

        return function_exists('mb_scrub') ? mb_scrub($text, 'UTF-8') : (string) @iconv('UTF-8', 'UTF-8//IGNORE', $text);
    }

    /** "Jana Nová" <jana@example.com>, petr@example.com → names and addresses. @return list<array{name: string, email: string}> */
    public static function parseAddresses(string $value): array
    {
        $list = [];
        $current = '';
        $quoted = false;
        $angle = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $char = $value[$i];
            if ($char === '"' && ($i === 0 || $value[$i - 1] !== '\\')) {
                $quoted = ! $quoted;
            } elseif (! $quoted && $char === '<') {
                ++$angle;
            } elseif (! $quoted && $char === '>') {
                $angle = max(0, $angle - 1);
            } elseif (! $quoted && $angle === 0 && ($char === ',' || $char === ';')) {
                $list[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $list[] = $current;

        $addresses = [];
        foreach ($list as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (preg_match('/^(.*)<([^>]+)>\s*$/s', $item, $match)) {
                $name = trim($match[1]);
                $email = trim($match[2]);
            } else {
                $name = '';
                $email = trim((string) preg_replace('/\([^)]*\)/', '', $item));
            }
            $name = self::decodeHeader(stripslashes(trim($name, " \"'\t")));
            $email = strtolower($email);
            if (str_contains($email, '@')) {
                $addresses[] = ['name' => $name, 'email' => $email];
            }
        }

        return $addresses;
    }
}
