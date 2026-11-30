<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme;

use DateTimeImmutable;

/**
 * How long the registration database keeps a season (storage limitation, GDPR art. 5(1)(e)),
 * the same periods as the privacy policy says:
 * - half a year after the camp the sensitive details go: personal ID, address,
 *   health notes, tent mates and phone (health data are special-category data);
 * - three years after the camp the whole season goes; names stay only as numbers
 *   (counts of children by year) in nobody's table.
 * Nothing runs by itself: Seznam dětí offers the step once it is due, the administrator confirms it.
 */
final class Retention
{
    public const SENSITIVE = 'citlive';
    public const ALL = 'vse';
    /** Columns emptied in the first step. */
    public const SENSITIVE_COLUMNS = ['rc', 'adresa', 'poznamka', 'spolubydlici', 'kontakt_tel'];
    private const SENSITIVE_AFTER = '+6 months';
    private const ALL_AFTER = '+3 years';

    /** The last day of the camp, else its first one; null without dates. */
    public static function ended(array $season): ?DateTimeImmutable
    {
        $last = $season['end'] ?? $season['start'] ?? null;

        return $last instanceof DateTimeImmutable ? $last : null;
    }

    /** When a step is due for the season, or null without dates. */
    public static function dueDate(array $season, string $step): ?DateTimeImmutable
    {
        return self::ended($season)?->modify($step === self::ALL ? self::ALL_AFTER : self::SENSITIVE_AFTER);
    }

    public static function due(array $season, string $step, ?DateTimeImmutable $today = null): bool
    {
        $date = self::dueDate($season, $step);

        return $date !== null && $date <= ($today ?? new DateTimeImmutable('today'));
    }

    /** How many registrations of the camp still hold a sensitive detail. */
    public static function sensitiveLeft(\mysqli $connection, int $campId): int
    {
        $any = implode(' OR ', array_map(static fn (string $column): string => "COALESCE($column, '') <> ''", self::SENSITIVE_COLUMNS));
        $statement = $connection->prepare("SELECT COUNT(*) AS n FROM prihlasky WHERE id_tabora = ? AND ($any)");
        $statement->bind_param('i', $campId);
        $statement->execute();

        return (int) ($statement->get_result()->fetch_assoc()['n'] ?? 0);
    }

    /** Empties the sensitive columns of the camp's registrations; returns how many rows changed. */
    public static function eraseSensitive(\mysqli $connection, int $campId): int
    {
        $set = implode(', ', array_map(static fn (string $column): string => "$column = ''", self::SENSITIVE_COLUMNS));
        $statement = $connection->prepare("UPDATE prihlasky SET $set WHERE id_tabora = ?");
        $statement->bind_param('i', $campId);
        $statement->execute();

        return $statement->affected_rows;
    }

    /** Deletes the camp's registrations; the payments in `platby` stay for the accounts, without the link. */
    public static function eraseAll(\mysqli $connection, int $campId): int
    {
        try {
            $unlink = $connection->prepare('UPDATE platby SET id_prihlasky = NULL WHERE id_prihlasky IN (SELECT id FROM prihlasky WHERE id_tabora = ?)');
            if ($unlink) {
                $unlink->bind_param('i', $campId);
                $unlink->execute();
            }
        } catch (\Throwable) {
            // No table platby yet.
        }
        $statement = $connection->prepare('DELETE FROM prihlasky WHERE id_tabora = ?');
        $statement->bind_param('i', $campId);
        $statement->execute();

        return $statement->affected_rows;
    }
}
