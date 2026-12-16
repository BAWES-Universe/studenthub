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
        $ambiguous = false;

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
            &$incomplete,
            &$ambiguous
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

            $evidence = self::expiryEvidence(is_array($response) ? $response : []);
            if ($evidence['kind'] === 'ambiguous') {
                // Several dates without one labeled expiry are not a date order
                // to guess from, and they are not proof that the card is expired.
                $ambiguous = true;
                return;
            }
            $day = $evidence['kind'] === 'day' ? (string) $evidence['day'] : '';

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

        if ($ambiguous) {
            $expiry = null;
        }

        return [
            'keys' => $keys,
            'expiry' => $expiry,
            'civilId' => $civilId,
            'error' => $error,
            'dateConflict' => $dateConflict,
            'unreadableReplacement' => $unreadableReplacement,
            'incomplete' => $incomplete,
            'ambiguous' => $ambiguous,
        ];
    }

    /**
     * One labeled expiry, or one date when the card shows no competing date, is usable.
     * Several unlabeled dates are ambiguous. The latest date and the typed date are not evidence.
     *
     * @param array<string, mixed> $response
     * @return array{kind: string, day: ?string}
     */
    public static function expiryEvidence(array $response): array
    {
        $none = ['kind' => 'none', 'day' => null];
        if (isset($response['lines']) && is_array($response['lines']) && $response['lines'] !== []) {
            return self::expiryFromLines($response['lines']);
        }

        $matches = isset($response['matches']) && is_array($response['matches'])
            ? $response['matches']
            : [];
        $days = [];
        foreach ($matches as $match) {
            $day = self::readerCalendarDay((string) $match);
            if ($day !== '') {
                $days[$day] = $day;
            }
        }
        $days = array_values($days);
        if (count($days) === 1) {
            return ['kind' => 'day', 'day' => $days[0]];
        }
        if (count($days) > 1) {
            return ['kind' => 'ambiguous', 'day' => null];
        }

        return $none;
    }

    /**
     * A date belongs to the label on its own line, or to a label on a
     * neighboring line only when no complete pair sits between them.
     * A birth pair cannot be split so its date becomes the expiry.
     *
     * @param array<int, mixed> $lines
     * @return array{kind: string, day: ?string}
     */
    private static function expiryFromLines(array $lines): array
    {
        $none = ['kind' => 'none', 'day' => null];
        $ambiguous = ['kind' => 'ambiguous', 'day' => null];
        $items = [];
        $run = [];
        $unresolved = false;
        $competingExpiry = false;
        $markUnresolved = function (array $tokens) use (&$unresolved, &$competingExpiry) {
            $unresolved = true;
            foreach ($tokens as $token) {
                if (($token['kind'] ?? '') === 'label' && ($token['label'] ?? '') === 'expiry') {
                    $competingExpiry = true;
                    break;
                }
            }
        };
        $takeRun = function () use (&$items, &$run, $markUnresolved) {
            if ($run === []) {
                return;
            }
            $tokens = $run;
            $run = [];
            $resolved = self::pairsFromTokenRun($tokens);
            if ($resolved === null) {
                $markUnresolved($tokens);
                return;
            }
            foreach ($resolved as $item) {
                $items[] = $item;
            }
        };

        foreach ($lines as $line) {
            $text = trim((string) $line);
            if ($text === '') {
                continue;
            }
            $tokens = self::lineTokens($text);
            if ($tokens === []) {
                continue;
            }
            if (count($tokens) >= 2) {
                $locked = self::pairsFromTokenRun($tokens);
                $takeRun();
                if ($locked === null) {
                    $markUnresolved($tokens);
                    continue;
                }
                foreach ($locked as $item) {
                    $items[] = $item;
                }
                continue;
            }
            $run[] = $tokens[0];
        }
        $takeRun();
        if ($items === []) {
            return $unresolved ? $ambiguous : $none;
        }

        $expiryDays = [];
        $unlabeled = [];
        $sawOtherLabel = false;
        foreach ($items as $item) {
            if ($item['day'] === null) {
                if ($item['label'] !== null && $item['label'] !== 'expiry') {
                    $sawOtherLabel = true;
                }
                continue;
            }
            if ($item['label'] === 'expiry') {
                $expiryDays[$item['day']] = $item['day'];
            } elseif ($item['label'] === null) {
                $unlabeled[$item['day']] = $item['day'];
            } else {
                $sawOtherLabel = true;
            }
        }

        $expiryDays = array_values($expiryDays);
        // A second expiry label whose dates could not be paired is competing
        // evidence. One clear expiry does not confirm, reject, or replace it.
        // Unlabeled dates are not that kind of evidence.
        if ($competingExpiry) {
            return $ambiguous;
        }
        if (count($expiryDays) === 1) {
            return ['kind' => 'day', 'day' => $expiryDays[0]];
        }
        if (count($expiryDays) > 1 || $unresolved) {
            return $ambiguous;
        }

        $unlabeled = array_values($unlabeled);
        if ($sawOtherLabel || count($unlabeled) > 1) {
            return $ambiguous;
        }
        if (count($unlabeled) === 1) {
            return ['kind' => 'day', 'day' => $unlabeled[0]];
        }

        return $none;
    }

    /**
     * A complete label-then-date or date-then-label run. A single date stays unlabeled.
     * Two dates, or a date between two labels, is not a pair.
     *
     * @param array<int, array{kind: string, label: ?string, day: ?string}> $tokens
     * @return array<int, array{label: ?string, day: ?string}>|null
     */
    private static function pairsFromTokenRun(array $tokens): ?array
    {
        $count = count($tokens);
        if ($count === 1 && $tokens[0]['kind'] === 'date') {
            return [['label' => null, 'day' => $tokens[0]['day']]];
        }
        if ($count === 1 && $tokens[0]['kind'] === 'label') {
            return [['label' => $tokens[0]['label'], 'day' => null]];
        }
        for ($index = 1; $index < $count; $index++) {
            if ($tokens[$index]['kind'] === $tokens[$index - 1]['kind']) {
                return null;
            }
        }
        if ($count % 2 !== 0) {
            return null;
        }

        $items = [];
        if ($tokens[0]['kind'] === 'label') {
            for ($index = 0; $index < $count; $index += 2) {
                $items[] = ['label' => $tokens[$index]['label'], 'day' => $tokens[$index + 1]['day']];
            }
        } else {
            for ($index = 0; $index < $count; $index += 2) {
                $items[] = ['label' => $tokens[$index + 1]['label'], 'day' => $tokens[$index]['day']];
            }
        }

        return $items;
    }

    /**
     * @return array<int, array{at: int, length: int, kind: string, label: ?string, day: ?string}>
     */
    private static function lineTokens(string $text): array
    {
        $value = function_exists('mb_strtolower')
            ? mb_strtolower($text, 'UTF-8')
            : strtolower($text);
        $spans = [];
        foreach (self::labelNeedles() as $label => $needles) {
            foreach ($needles as $needle) {
                $pattern = preg_match('/[^\x20-\x7E]/', $needle) === 1
                    ? '/' . preg_quote($needle, '/') . '/u'
                    : '/\b' . preg_quote($needle, '/') . '\b/u';
                if (preg_match_all($pattern, $value, $found, PREG_OFFSET_CAPTURE) < 1) {
                    continue;
                }
                foreach ($found[0] as $hit) {
                    $spans[] = [
                        'at' => (int) $hit[1],
                        'length' => strlen((string) $hit[0]),
                        'kind' => 'label',
                        'label' => $label,
                        'day' => null,
                    ];
                }
            }
        }
        if (preg_match_all('/\b\d{1,2}\/\d{1,2}\/\d{4}\b/', $value, $found, PREG_OFFSET_CAPTURE) >= 1) {
            foreach ($found[0] as $hit) {
                $day = self::readerCalendarDay((string) $hit[0]);
                if ($day === '') {
                    continue;
                }
                $spans[] = [
                    'at' => (int) $hit[1],
                    'length' => strlen((string) $hit[0]),
                    'kind' => 'date',
                    'label' => null,
                    'day' => $day,
                ];
            }
        }
        usort($spans, static function (array $left, array $right): int {
            if ($left['length'] !== $right['length']) {
                return $right['length'] <=> $left['length'];
            }

            return $left['at'] <=> $right['at'];
        });
        $kept = [];
        foreach ($spans as $span) {
            $overlaps = false;
            foreach ($kept as $chosen) {
                if ($span['at'] < $chosen['at'] + $chosen['length'] && $chosen['at'] < $span['at'] + $span['length']) {
                    $overlaps = true;
                    break;
                }
            }
            if (!$overlaps) {
                $kept[] = $span;
            }
        }
        usort($kept, static function (array $left, array $right): int {
            return $left['at'] <=> $right['at'];
        });

        return $kept;
    }

    /**
     * Longer labels are listed first so a short word cannot claim part of them.
     *
     * @return array<string, array<int, string>>
     */
    private static function labelNeedles(): array
    {
        return [
            'expiry' => ['date of expiry', 'expiry date', 'expiry', 'تاريخ الانتهاء', 'تاريخ الإنتهاء', 'الانتهاء', 'الإنتهاء'],
            'birth' => ['date of birth', 'birth', 'dob', 'تاريخ الميلاد', 'الميلاد'],
            'issue' => ['date of issue', 'issue date', 'issue', 'تاريخ الإصدار', 'تاريخ الاصدار', 'الإصدار', 'الاصدار'],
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

        $evidence = self::expiryEvidence($response);

        return $evidence['kind'] === 'day' ? $evidence['day'] : null;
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
        if (!empty($result['ambiguous']) || !empty($result['dateConflict']) || !empty($result['unreadableReplacement']) || !empty($result['incomplete'])) {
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
