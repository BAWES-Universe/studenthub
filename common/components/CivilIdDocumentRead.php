<?php

namespace common\components;

/**
 * Turns a stored Civil ID key into the permanent object key the document
 * reader must open, and applies the reader's date and ID result.
 *
 * The reader is given the key only. This class does not call AWS.
 */
class CivilIdDocumentRead
{
    /**
     * @param string|null $stored Filename, photos/..., or candidate-civil-id/...
     */
    public static function storageKey($stored): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }

        $value = ltrim(trim((string) $stored), '/');

        if ($value === '') {
            return '';
        }

        if (strpos($value, 'photos/') === 0) {
            return $value;
        }

        if (strpos($value, 'candidate-civil-id/') === 0) {
            $basename = basename(substr($value, strlen('candidate-civil-id/')));

            return $basename === '' ? '' : ('photos/' . $basename);
        }

        return 'photos/' . $value;
    }

    /**
     * @param callable $read function (string $storageKey): array
     * @param array{replaced?: string[]} $options Sides this save is replacing.
     *        An omitted list treats both sides as the submission being checked.
     * @return array{keys: string[], expiry: ?string, civilId: ?string, error: ?string, dateConflict: bool, unreadableReplacement: bool, incomplete: bool}
     */
    public static function interpret($frontStored, $backStored, callable $read, $now = null, array $options = []): array
    {
        $now = $now === null ? time() : (int) $now;
        $kuwaitToday = self::kuwaitToday(new \DateTimeImmutable('@' . $now));
        $replaced = isset($options['replaced']) && is_array($options['replaced'])
            ? $options['replaced']
            : ['front', 'back'];
        $keys = [];
        $expiry = null;
        $civilId = null;
        $error = null;
        $foundDate = false;
        $dateConflict = false;
        $unreadableReplacement = false;
        $incomplete = false;

        $readSide = function ($stored, $takeId, $side) use (
            $read,
            $kuwaitToday,
            $replaced,
            &$keys,
            &$expiry,
            &$civilId,
            &$error,
            &$foundDate,
            &$dateConflict,
            &$unreadableReplacement,
            &$incomplete
        ) {
            $isReplacement = in_array($side, $replaced, true);

            // A missing side can be renewed later. It cannot confirm the card,
            // and it cannot hide an expired photo on the side being replaced.
            if ($stored === null || $stored === '') {
                $incomplete = true;
                return;
            }

            $key = self::storageKey($stored);
            $keys[] = $key;
            $response = $read($key);

            if (!is_array($response) || ($response['operation'] ?? '') !== 'success') {
                if ($isReplacement) {
                    $unreadableReplacement = true;
                }
                return;
            }

            $matches = isset($response['matches']) && is_array($response['matches'])
                ? $response['matches']
                : [];
            $day = '';
            if (count($matches) > 0) {
                $day = self::readerCalendarDay((string) array_pop($matches));
            }

            if ($day === '') {
                if ($isReplacement) {
                    $unreadableReplacement = true;
                }
            } elseif (!self::expiryIsFuture($day, $kuwaitToday)) {
                // An expired replacement is rejected. An expired photo that this
                // save did not change stays on file and leaves the renewal pending.
                if ($isReplacement) {
                    $error = 'expired';
                } else {
                    $incomplete = true;
                }
            } elseif (!$foundDate) {
                $foundDate = true;
                $expiry = $day;
            } elseif ($expiry !== $day) {
                $dateConflict = true;
            }

            if ($takeId && $civilId === null && !empty($response['ids']) && is_array($response['ids'])) {
                $civilId = (string) $response['ids'][0];
            }
        };

        $readSide($frontStored, true, 'front');
        $readSide($backStored, false, 'back');

        return [
            'keys' => $keys,
            'expiry' => $expiry,
            'civilId' => $civilId,
            'error' => $error,
            'dateConflict' => $dateConflict,
            'unreadableReplacement' => $unreadableReplacement,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * The reader returns a day/month/year string. Compare that calendar day, not a timestamp.
     */
    private static function readerCalendarDay(string $date): string
    {
        $date = trim($date);
        if (preg_match('/\A(\d{1,2})\/(\d{1,2})\/(\d{4})\z/', $date, $match) === 1) {
            $year = (int) $match[3];
            $month = (int) $match[2];
            $day = (int) $match[1];
            if (!checkdate($month, $day, $year)) {
                return '';
            }

            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        }
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $match) === 1
            && checkdate((int) $match[2], (int) $match[3], (int) $match[1])
        ) {
            return $date;
        }

        return '';
    }

    /**
     * A nightly read may replace the stored expiry only with a real calendar day.
     * An ID number by itself, an impossible day, or a failed read returns null.
     *
     * @param array<string, mixed> $response
     */
    public static function usableExpiry($response): ?string
    {
        if (!is_array($response) || ($response['operation'] ?? '') !== 'success') {
            return null;
        }

        $matches = isset($response['matches']) && is_array($response['matches'])
            ? $response['matches']
            : [];
        if ($matches === []) {
            return null;
        }

        $day = self::readerCalendarDay((string) array_pop($matches));

        return $day === '' ? null : $day;
    }

    /**
     * A renewal waiting for review keeps the date the student submitted.
     * A confirmed record can still take a different real day from the reader.
     */
    public static function replacementExpiry($stored, $recognized, $pendingReview): ?string
    {
        if ($pendingReview) {
            return null;
        }

        $storedDay = substr(trim((string) $stored), 0, 10);
        if ($recognized === null || $recognized === '' || $recognized === $storedDay) {
            return null;
        }

        return (string) $recognized;
    }

    /**
     * The manual record is confirmed only when the reader agrees with it.
     * A different expiry or ID number leaves the record pending.
     *
     * @param array{expiry: ?string, civilId: ?string, error: ?string} $result
     */
    public static function confirmsSubmission(array $result, $submittedExpiry, $submittedId, ?string $kuwaitToday = null): bool
    {
        if (($result['error'] ?? null) !== null) {
            return false;
        }

        // Two future dates, an unreadable replacement, or a side that is still
        // missing or expired cannot confirm. An empty recognized ID still can.
        if (!empty($result['dateConflict']) || !empty($result['unreadableReplacement']) || !empty($result['incomplete'])) {
            return false;
        }

        $recognized = isset($result['expiry']) ? (string) $result['expiry'] : '';
        $submitted = substr(trim((string) $submittedExpiry), 0, 10);
        if ($recognized === '' || $recognized !== $submitted) {
            return false;
        }

        $today = $kuwaitToday ?? self::kuwaitToday();
        if (!self::expiryIsFuture($recognized, $today)) {
            return false;
        }

        $recognizedId = trim((string) ($result['civilId'] ?? ''));
        $submittedNumber = trim((string) $submittedId);
        if ($submittedNumber === '' || ($recognizedId !== '' && $recognizedId !== $submittedNumber)) {
            return false;
        }

        return true;
    }

    /**
     * Calendar day in Kuwait. The expiry rule follows this day, not the server zone.
     */
    public static function kuwaitToday(?\DateTimeInterface $now = null): string
    {
        $moment = $now
            ? \DateTimeImmutable::createFromInterface($now)
            : new \DateTimeImmutable('now');

        return $moment->setTimezone(new \DateTimeZone('Asia/Kuwait'))->format('Y-m-d');
    }

    /**
     * A stored expiry is usable only when its calendar day is after the Kuwait today.
     */
    public static function expiryIsFuture($stored, string $kuwaitToday): bool
    {
        $day = substr(trim((string) $stored), 0, 10);

        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $day) === 1 && $day > $kuwaitToday;
    }
}
