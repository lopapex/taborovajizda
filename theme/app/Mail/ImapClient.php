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
    /** @var list<string>|null */
    private ?array $capabilities = null;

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
     * @return list<array{name: string, label: string, path: list<string>, special: string, unseen: ?int}> Folders that can
     *   hold messages; `special` is inbox, sent, drafts, junk, trash or ''; `path` the decoded name split into its levels
     *   (Seznam separates subfolders with |); `unseen` the unread count when the server sends it with the list (LIST-STATUS).
     */
    public function folders(): array
    {
        $withStatus = in_array('LIST-STATUS', $this->capabilities(), true);
        $lines = $this->run($withStatus ? ['LIST', '""', '"*"', 'RETURN', '(STATUS (UNSEEN))'] : ['LIST', '""', '"*"']);
        $unseen = [];
        foreach ($lines as $line) {
            if (preg_match('/^\* STATUS /i', $line)) {
                $tokens = self::parse(substr($line, 9));
                $items = is_array($tokens[1] ?? null) ? $tokens[1] : [];
                for ($i = 0; $i + 1 < count($items); $i += 2) {
                    if (is_string($tokens[0] ?? null) && strtoupper((string) $items[$i]) === 'UNSEEN') {
                        $unseen[$tokens[0]] = (int) $items[$i + 1];
                    }
                }
            }
        }
        $folders = [];
        foreach ($lines as $line) {
            if (! preg_match('/^\* LIST /i', $line)) {
                continue;
            }
            $tokens = self::parse(substr($line, 7));
            [$flags, $delimiter, $name] = $tokens + [[], null, ''];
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
            $label = self::decodeFolder($name);
            $path = is_string($delimiter) && $delimiter !== '' ? explode($delimiter, $label) : [$label];
            $folders[] = ['name' => $name, 'label' => implode(' › ', $path), 'path' => $path, 'special' => $special, 'unseen' => $unseen[$name] ?? null, 'delimiter' => is_string($delimiter) ? $delimiter : ''];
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
    /** @param string $flag '' for all, or FLAGGED / UNSEEN */
    public function search(string $text = '', string $flag = ''): array
    {
        $command = ['UID', 'SEARCH'];
        if ($text !== '' && preg_match('/[^\x20-\x7e]/', $text)) {
            array_push($command, 'CHARSET', 'UTF-8');
        }
        if (in_array($flag, ['FLAGGED', 'UNSEEN'], true)) {
            $command[] = $flag;
        }
        if ($text !== '') {
            array_push($command, 'TEXT', self::string($text));
        }
        if (count($command) === 2) {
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

    /**
     * Adds (or with $add false removes) flags such as \Seen, \Answered or \Flagged.
     *
     * @param int|list<int> $uids
     */
    public function flag(int|array $uids, string $flags, bool $add = true): void
    {
        $set = self::set((array) $uids);
        if ($set !== '') {
            $this->run(['UID', 'STORE', $set, ($add ? '+' : '-') . 'FLAGS.SILENT', '(' . $flags . ')']);
        }
    }

    /** @return list<string> What the server can do, e.g. MOVE, UIDPLUS (asked once, after login). */
    public function capabilities(): array
    {
        if ($this->capabilities === null) {
            $this->capabilities = [];
            foreach ($this->run(['CAPABILITY']) as $line) {
                if (preg_match('/^\* CAPABILITY (.*)$/is', trim($line), $match)) {
                    $this->capabilities = array_map('strtoupper', preg_split('/\s+/', trim($match[1])) ?: []);
                }
            }
        }

        return $this->capabilities;
    }

    /** Unread messages in a folder, without opening it. */
    public function unseen(string $folder): int
    {
        foreach ($this->run(['STATUS', self::string($folder), '(UNSEEN)']) as $line) {
            if (preg_match('/\(.*UNSEEN (\d+).*\)/i', $line, $match)) {
                return (int) $match[1];
            }
        }

        return 0;
    }

    /**
     * Unread counts of many folders in one round trip: all STATUS commands go out at once (pipelining),
     * then the answers are read, instead of waiting for each folder.
     *
     * @param list<string> $folders
     * @return array<string, int> Folder name => unread; a folder the server refused is left out.
     */
    public function unseenMany(array $folders): array
    {
        $tags = [];
        $batch = '';
        foreach ($folders as $folder) {
            $name = self::string($folder);
            if ($name instanceof ImapLiteral) {
                continue;
            }
            $tag = 'T' . (++$this->tag);
            $tags[$tag] = $folder;
            $batch .= "$tag STATUS $name (UNSEEN)\r\n";
        }
        if ($batch === '') {
            return [];
        }
        $this->write($batch);
        $counts = [];
        $pending = $tags;
        while ($pending !== []) {
            $response = $this->readResponse();
            if (preg_match('/^\* STATUS /i', $response)) {
                $tokens = self::parse(substr($response, 9));
                $items = is_array($tokens[1] ?? null) ? $tokens[1] : [];
                for ($i = 0; $i + 1 < count($items); $i += 2) {
                    if (is_string($tokens[0] ?? null) && strtoupper((string) $items[$i]) === 'UNSEEN') {
                        $counts[$tokens[0]] = (int) $items[$i + 1];
                    }
                }
            } elseif (preg_match('/^(T\d+) /', $response, $match)) {
                unset($pending[$match[1]]);
            }
        }

        return $counts;
    }

    /** Moves messages of the selected folder into another one (MOVE, else copy and delete). @param list<int> $uids */
    public function move(array $uids, string $target): void
    {
        $set = self::set($uids);
        if ($set === '') {
            return;
        }
        if (in_array('MOVE', $this->capabilities(), true)) {
            $this->run(['UID', 'MOVE', $set, self::string($target)]);
            return;
        }
        $this->run(['UID', 'COPY', $set, self::string($target)]);
        $this->delete($uids);
    }

    /** Deletes messages of the selected folder for good. @param list<int> $uids */
    public function delete(array $uids): void
    {
        $set = self::set($uids);
        if ($set === '') {
            return;
        }
        $this->run(['UID', 'STORE', $set, '+FLAGS.SILENT', '(\\Deleted)']);
        // UID EXPUNGE removes only these; plain EXPUNGE would also remove what another client marked deleted.
        $this->run(in_array('UIDPLUS', $this->capabilities(), true) ? ['UID', 'EXPUNGE', $set] : ['EXPUNGE']);
    }

    /** Deletes every message of the selected folder for good (Vysypat koš). */
    public function deleteAll(): void
    {
        $this->delete($this->search());
    }

    /** @param list<int> $uids */
    private static function set(array $uids): string
    {
        return implode(',', array_unique(array_filter(array_map('intval', $uids), static fn (int $uid): bool => $uid > 0)));
    }

    /** Creates a folder (its raw IMAP name, see encodeFolder()). */
    public function createFolder(string $name): void
    {
        $this->run(['CREATE', self::string($name)]);
        // Subscribed, so webmail and phone apps show it too; a server without subscriptions may refuse.
        try {
            $this->run(['SUBSCRIBE', self::string($name)]);
        } catch (ImapException) {
        }
    }

    public function renameFolder(string $from, string $to): void
    {
        $this->run(['RENAME', self::string($from), self::string($to)]);
        try {
            $this->run(['UNSUBSCRIBE', self::string($from)]);
            $this->run(['SUBSCRIBE', self::string($to)]);
        } catch (ImapException) {
        }
    }

    public function deleteFolder(string $name): void
    {
        try {
            $this->run(['UNSUBSCRIBE', self::string($name)]);
        } catch (ImapException) {
        }
        $this->run(['DELETE', self::string($name)]);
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

    /** A UTF-8 folder name in modified UTF-7, the way the server stores it: "Staré ročníky" is "Star&AOk- ro&ARA-n&AO0-ky". */
    public static function encodeFolder(string $name): string
    {
        $out = '';
        $pending = '';
        $flush = static function () use (&$out, &$pending): void {
            if ($pending !== '') {
                $utf16 = (string) iconv('UTF-8', 'UTF-16BE', $pending);
                $out .= '&' . strtr(rtrim(base64_encode($utf16), '='), '/', ',') . '-';
                $pending = '';
            }
        };
        foreach (preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (strlen($char) === 1 && ord($char) >= 0x20 && ord($char) <= 0x7e) {
                $flush();
                $out .= $char === '&' ? '&-' : $char;
            } else {
                $pending .= $char;
            }
        }
        $flush();

        return $out;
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
