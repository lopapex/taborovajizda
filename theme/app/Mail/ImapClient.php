<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Mail;

/**
 * A small IMAP client in plain PHP over a TLS socket, because PHP 8.4+ has no
 * imap extension. It does only what Přihlášky → Pošta needs: folders, a list
 * of messages, one whole message, flags and saving a sent copy (APPEND).
 */
final class ImapClient
{
    /** @var resource */
    private $stream;
    private int $tag = 0;

    /** @param string $address e.g. ssl://imap.seznam.cz:993 */
    public function __construct(string $address, int $timeout = 20)
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
        $stream = @stream_socket_client($address, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (! is_resource($stream)) {
            throw new ImapException('Nepodařilo se spojit se serverem pošty' . ($error !== '' ? " ($error)" : '') . '.');
        }
        stream_set_timeout($stream, $timeout);
        $this->stream = $stream;
        $greeting = $this->readLine();
        if (! preg_match('/^\* (OK|PREAUTH)\b/i', $greeting)) {
            throw new ImapException('Server pošty neodpověděl jako IMAP.');
        }
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            @fwrite($this->stream, 'Z LOGOUT' . "\r\n");
            fclose($this->stream);
        }
    }

    public function login(string $user, string $password): void
    {
        try {
            $this->run(['LOGIN', self::string($user), self::string($password)]);
        } catch (ImapException) {
            throw new ImapException('Server pošty nepřijal přihlašovací údaje. Zkontrolujte TJ_MAIL_USER a TJ_MAIL_PASSWORD ve wp-config.php.');
        }
    }

    /**
     * @return list<array{name: string, label: string, special: string}> Folders that can hold messages; `special` is
     *   inbox, sent, drafts, junk, trash or ''.
     */
    public function folders(): array
    {
        $folders = [];
        foreach ($this->run(['LIST', '""', '"*"']) as $line) {
            if (! preg_match('/^\* LIST /i', $line)) {
                continue;
            }
            $tokens = self::parse(substr($line, 7));
            [$flags, , $name] = $tokens + [[], null, ''];
            $flags = array_map('strtolower', is_array($flags) ? array_filter($flags, 'is_string') : []);
            if (! is_string($name) || in_array('\\noselect', $flags, true) || in_array('\\nonexistent', $flags, true)) {
                continue;
            }
            $special = strtoupper($name) === 'INBOX' ? 'inbox' : '';
            foreach (['\\sent' => 'sent', '\\drafts' => 'drafts', '\\junk' => 'junk', '\\trash' => 'trash'] as $flag => $use) {
                if (in_array($flag, $flags, true)) {
                    $special = $use;
                }
            }
            $folders[] = ['name' => $name, 'label' => self::decodeFolder($name), 'special' => $special];
        }
        // Servers without SPECIAL-USE: guess by the usual names.
        $names = ['sent' => '/^(sent|odeslan|odeslané)/iu', 'drafts' => '/^(drafts?|koncept)/iu', 'junk' => '/^(spam|junk)/iu', 'trash' => '/^(trash|ko[sš]|deleted)/iu'];
        foreach ($names as $use => $pattern) {
            if (! in_array($use, array_column($folders, 'special'), true)) {
                foreach ($folders as $index => $folder) {
                    if ($folder['special'] === '' && preg_match($pattern, $folder['label'])) {
                        $folders[$index]['special'] = $use;
                        break;
                    }
                }
            }
        }

        return $folders;
    }

    /** Opens a folder; read-only (EXAMINE) never changes flags. @return int Messages in the folder. */
    public function select(string $folder, bool $readOnly = false): int
    {
        $count = 0;
        foreach ($this->run([$readOnly ? 'EXAMINE' : 'SELECT', self::string($folder)]) as $line) {
            if (preg_match('/^\* (\d+) EXISTS/i', $line, $match)) {
                $count = (int) $match[1];
            }
        }

        return $count;
    }

    /** @return list<int> UIDs, newest first. Without text every message. */
    public function search(string $text = ''): array
    {
        $command = ['UID', 'SEARCH'];
        if ($text !== '') {
            $command = array_merge($command, preg_match('/[^\x20-\x7e]/', $text) ? ['CHARSET', 'UTF-8'] : [], ['TEXT', self::string($text)]);
        } else {
            $command[] = 'ALL';
        }
        $uids = [];
        foreach ($this->run($command) as $line) {
            if (preg_match('/^\* SEARCH\b(.*)$/is', $line, $match)) {
                $uids = array_merge($uids, array_map('intval', preg_split('/\s+/', trim($match[1]), -1, PREG_SPLIT_NO_EMPTY) ?: []));
            }
        }
        rsort($uids);

        return array_values(array_unique($uids));
    }

    /**
     * The headers the list shows, without marking anything as read.
     *
     * @param list<int> $uids
     * @return array<int, array{uid: int, flags: list<string>, size: int, date: string, header: string}> UID => summary.
     */
    public function summaries(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $items = [];
        $lines = $this->run(['UID', 'FETCH', implode(',', array_map('intval', $uids)), '(UID FLAGS RFC822.SIZE INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM TO CC REPLY-TO SUBJECT DATE CONTENT-TYPE MESSAGE-ID)])']);
        foreach ($lines as $line) {
            $data = self::fetchData($line);
            if ($data === null || ! isset($data['UID'])) {
                continue;
            }
            $header = '';
            foreach ($data as $key => $value) {
                if (str_starts_with($key, 'BODY[') && is_string($value)) {
                    $header = $value;
                }
            }
            $items[(int) $data['UID']] = [
                'uid' => (int) $data['UID'],
                'flags' => is_array($data['FLAGS'] ?? null) ? array_values(array_filter($data['FLAGS'], 'is_string')) : [],
                'size' => (int) ($data['RFC822.SIZE'] ?? 0),
                'date' => is_string($data['INTERNALDATE'] ?? null) ? $data['INTERNALDATE'] : '',
                'header' => $header,
            ];
        }

        return $items;
    }

    /**
     * One whole message as sent (RFC 822). Reading it marks it as read unless $peek.
     *
     * @return array{raw: string, flags: list<string>}|null
     */
    public function message(int $uid, bool $peek = false): ?array
    {
        foreach ($this->run(['UID', 'FETCH', (string) $uid, '(UID FLAGS ' . ($peek ? 'BODY.PEEK[]' : 'BODY[]') . ')']) as $line) {
            $data = self::fetchData($line);
            if ($data === null || (int) ($data['UID'] ?? 0) !== $uid) {
                continue;
            }
            foreach ($data as $key => $value) {
                if (str_starts_with($key, 'BODY[') && is_string($value)) {
                    return ['raw' => $value, 'flags' => is_array($data['FLAGS'] ?? null) ? array_values(array_filter($data['FLAGS'], 'is_string')) : []];
                }
            }
        }

        return null;
    }

    /** Adds (or with $add false removes) flags such as \Seen or \Answered. */
    public function flag(int $uid, string $flags, bool $add = true): void
    {
        $this->run(['UID', 'STORE', (string) $uid, ($add ? '+' : '-') . 'FLAGS.SILENT', '(' . $flags . ')']);
    }

    /** Saves a message into a folder, e.g. the sent copy into Odeslané. */
    public function append(string $folder, string $message, string $flags = '\\Seen'): void
    {
        $this->run(['APPEND', self::string($folder), '(' . $flags . ')', new ImapLiteral(str_replace(["\r\n", "\n"], ["\n", "\r\n"], $message))]);
    }

    /**
     * Sends one command and reads until its tagged answer.
     *
     * @param list<string|ImapLiteral> $parts
     * @return list<string> Untagged responses, literals included in place.
     */
    private function run(array $parts): array
    {
        $tag = 'T' . (++$this->tag);
        $line = $tag;
        foreach ($parts as $part) {
            if ($part instanceof ImapLiteral) {
                $this->write($line . ' {' . strlen($part->data) . "}\r\n");
                $continue = $this->readLine();
                if (! str_starts_with($continue, '+')) {
                    throw new ImapException('Server pošty odmítl příkaz: ' . self::reason($continue));
                }
                $this->write($part->data);
                $line = '';
                continue;
            }
            $line .= ' ' . $part;
        }
        $this->write($line . "\r\n");

        $responses = [];
        while (true) {
            $response = $this->readResponse();
            if (str_starts_with($response, $tag . ' ')) {
                if (! preg_match('/^' . $tag . ' OK\b/i', $response)) {
                    throw new ImapException('Server pošty odmítl příkaz: ' . self::reason($response));
                }

                return $responses;
            }
            if (str_starts_with($response, '* ')) {
                $responses[] = $response;
            }
        }
    }

    /** One response line with any literals it announces ({n}) read in full. */
    private function readResponse(): string
    {
        $response = '';
        while (true) {
            $line = $this->readLine();
            $response .= $line;
            if (! preg_match('/\{(\d+)\+?\}\r\n$/', $line, $match)) {
                return $response;
            }
            $response .= $this->readBytes((int) $match[1]);
        }
    }

    private function readLine(): string
    {
        $line = '';
        while (! str_ends_with($line, "\n")) {
            $chunk = fgets($this->stream, 65536);
            if ($chunk === false) {
                throw new ImapException(stream_get_meta_data($this->stream)['timed_out'] ? 'Server pošty neodpovídá.' : 'Spojení se serverem pošty se přerušilo.');
            }
            $line .= $chunk;
        }

        return $line;
    }

    private function readBytes(int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($this->stream, min(65536, $length - strlen($data)));
            if ($chunk === false || ($chunk === '' && feof($this->stream))) {
                throw new ImapException('Spojení se serverem pošty se přerušilo.');
            }
            if ($chunk === '' && stream_get_meta_data($this->stream)['timed_out']) {
                throw new ImapException('Server pošty neodpovídá.');
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function write(string $data): void
    {
        while ($data !== '') {
            $written = fwrite($this->stream, $data);
            if ($written === false || $written === 0) {
                throw new ImapException('Spojení se serverem pošty se přerušilo.');
            }
            $data = substr($data, $written);
        }
    }

    /** Text as an IMAP string: quoted when it is plain ASCII, else a literal. */
    private static function string(string $text): string|ImapLiteral
    {
        return preg_match('/^[\x20-\x7e]*$/', $text) ? '"' . addcslashes($text, '"\\') . '"' : new ImapLiteral($text);
    }

    private static function reason(string $response): string
    {
        return trim((string) preg_replace('/^\S+\s+(NO|BAD)\s*/i', '', trim(preg_replace('/\{\d+\}\r\n.*/s', '', $response) ?? '')));
    }

    /** The FETCH data of an untagged response as KEY => value, or null for other responses. */
    public static function fetchData(string $response): ?array
    {
        if (! preg_match('/^\* \d+ FETCH /i', $response, $match)) {
            return null;
        }
        $tokens = self::parse(substr($response, strlen($match[0])));
        $list = is_array($tokens[0] ?? null) ? $tokens[0] : [];
        $data = [];
        for ($i = 0; $i + 1 < count($list); $i += 2) {
            if (is_string($list[$i])) {
                $data[strtoupper($list[$i])] = $list[$i + 1];
            }
        }

        return $data;
    }

    /**
     * IMAP data as PHP: lists become arrays, NIL null, atoms, quoted strings and literals strings.
     * An atom keeps its [section] whole, e.g. BODY[HEADER.FIELDS (FROM)].
     */
    public static function parse(string $text): array
    {
        $offset = 0;

        return self::parseList($text, $offset, false);
    }

    private static function parseList(string $text, int &$offset, bool $nested): array
    {
        $items = [];
        $length = strlen($text);
        while ($offset < $length) {
            $char = $text[$offset];
            if ($char === ' ' || $char === "\r" || $char === "\n") {
                ++$offset;
            } elseif ($char === ')') {
                ++$offset;
                if ($nested) {
                    return $items;
                }
            } elseif ($char === '(') {
                ++$offset;
                $items[] = self::parseList($text, $offset, true);
            } elseif ($char === '"') {
                $value = '';
                ++$offset;
                while ($offset < $length && $text[$offset] !== '"') {
                    if ($text[$offset] === '\\' && $offset + 1 < $length) {
                        ++$offset;
                    }
                    $value .= $text[$offset++];
                }
                ++$offset;
                $items[] = $value;
            } elseif ($char === '{' && preg_match('/\G\{(\d+)\+?\}\r\n/', $text, $match, 0, $offset)) {
                $offset += strlen($match[0]);
                $items[] = substr($text, $offset, (int) $match[1]);
                $offset += (int) $match[1];
            } else {
                $start = $offset;
                $depth = 0;
                while ($offset < $length) {
                    $c = $text[$offset];
                    if ($c === '[') {
                        ++$depth;
                    } elseif ($c === ']') {
                        --$depth;
                    } elseif ($depth === 0 && ($c === ' ' || $c === '(' || $c === ')' || $c === "\r" || $c === "\n")) {
                        break;
                    }
                    ++$offset;
                }
                $atom = substr($text, $start, $offset - $start);
                $items[] = strtoupper($atom) === 'NIL' ? null : $atom;
            }
        }

        return $items;
    }

    /** Folder names travel in modified UTF-7 (RFC 3501): "Odeslan&AOk-" is Odeslané. */
    public static function decodeFolder(string $name): string
    {
        if (strtoupper($name) === 'INBOX') {
            return 'Doručené';
        }

        return (string) preg_replace_callback('/&([^-]*)-/', static function (array $match): string {
            if ($match[1] === '') {
                return '&';
            }
            $utf16 = base64_decode(strtr($match[1], ',', '/'), false);
            $text = $utf16 === false ? false : @iconv('UTF-16BE', 'UTF-8', $utf16);

            return $text === false ? $match[0] : $text;
        }, $name);
    }
}
