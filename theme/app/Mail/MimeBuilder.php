<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Mail;

/**
 * The copy of a sent e-mail for the Odeslané folder: the same headers, the
 * HTML with a plain-text alternative and the attached files.
 */
final class MimeBuilder
{
    /**
     * @param array{from: string, to: list<string>, cc: list<string>, subject: string, messageId: string, inReplyTo?: string, references?: string, date?: int} $mail
     * @param list<array{name: string, path: string}> $files
     */
    public static function build(array $mail, string $html, string $text, array $files = []): string
    {
        $boundary = 'tj-' . bin2hex(random_bytes(8));
        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s', $mail['date'] ?? time()) . ' +0000',
            'From: ' . $mail['from'],
            'To: ' . implode(', ', $mail['to']),
        ];
        if ($mail['cc'] !== []) {
            $headers[] = 'Cc: ' . implode(', ', $mail['cc']);
        }
        $headers[] = 'Subject: ' . self::encodeHeader($mail['subject']);
        $headers[] = 'Message-ID: ' . $mail['messageId'];
        if (($mail['inReplyTo'] ?? '') !== '') {
            $headers[] = 'In-Reply-To: ' . $mail['inReplyTo'];
        }
        if (($mail['references'] ?? '') !== '') {
            $headers[] = 'References: ' . $mail['references'];
        }
        $headers[] = 'MIME-Version: 1.0';

        $alternative = 'alt-' . $boundary;
        $body = "--$alternative\r\n" . self::textPart('text/plain', $text) . "--$alternative\r\n" . self::textPart('text/html', $html) . "--$alternative--\r\n";
        if ($files === []) {
            $headers[] = "Content-Type: multipart/alternative; boundary=\"$alternative\"";

            return implode("\r\n", $headers) . "\r\n\r\n" . $body;
        }

        $headers[] = "Content-Type: multipart/mixed; boundary=\"$boundary\"";
        $mixed = "--$boundary\r\nContent-Type: multipart/alternative; boundary=\"$alternative\"\r\n\r\n" . $body;
        foreach ($files as $file) {
            $data = (string) file_get_contents($file['path']);
            $name = self::encodeHeader($file['name']);
            $mixed .= "--$boundary\r\nContent-Type: application/octet-stream; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment; filename=\"$name\"\r\n\r\n" . chunk_split(base64_encode($data), 76, "\r\n");
        }

        return implode("\r\n", $headers) . "\r\n\r\n" . $mixed . "--$boundary--\r\n";
    }

    /** "Jana Nová <jana@example.com>" with the name encoded when it is not ASCII. */
    public static function address(string $email, string $name = ''): string
    {
        if ($name === '') {
            return $email;
        }

        return (preg_match('/^[\x20-\x7e]*$/', $name) ? '"' . addcslashes($name, '"\\') . '"' : self::encodeHeader($name)) . " <$email>";
    }

    public static function encodeHeader(string $text): string
    {
        return preg_match('/^[\x20-\x7e]*$/', $text) ? $text : '=?UTF-8?B?' . base64_encode($text) . '?=';
    }

    private static function textPart(string $type, string $content): string
    {
        return "Content-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($content), 76, "\r\n");
    }
}
