<?php

namespace common\components;

/**
 * Decides which Civil ID object to keep when a replacement is copied and then saved.
 * The previous object is removed only after the database change succeeds.
 */
class CivilIdPhotoCommit
{
    /**
     * @param string|null $oldStored Key currently stored for this side
     * @param string|null $tempKey New temporary object name
     * @return array{old: string, new: string}
     */
    public static function plan($oldStored, $tempKey): array
    {
        $target = CivilIdDocumentRead::storageKey($tempKey);

        if ($target === '') {
            throw new \InvalidArgumentException('file not available to save.');
        }

        return [
            'old' => CivilIdDocumentRead::storageKey($oldStored),
            'new' => $target,
        ];
    }

    /**
     * An unrelated candidate save has no Civil ID photo plan and must not ask
     * the photo storage service to do anything.
     *
     * @param array<int, array{old: string, new: string}> $plans
     */
    public static function needsStorage(array $plans): bool
    {
        return $plans !== [];
    }

    /**
     * Removing one side must leave a file that the other side still stores.
     */
    public static function mayDeleteStoredFile($removed, $stillStored): bool
    {
        $removedKey = CivilIdDocumentRead::storageKey($removed);
        if ($removedKey === '') {
            return false;
        }

        return $removedKey !== CivilIdDocumentRead::storageKey($stillStored);
    }

    /**
     * A student date-only save changes the update time. Keep that later expiry
     * and the photos it was entered with. A nightly correction changes the expiry
     * without changing the update time, so the student renewal still replaces it.
     *
     * @param mixed $loadedUpdatedAt
     * @param mixed $storedUpdatedAt
     * @param mixed $storedExpiry
     * @param mixed $submittedExpiry
     */
    public static function keepNewerStudentExpiry($loadedUpdatedAt, $storedUpdatedAt, $storedExpiry, $submittedExpiry): bool
    {
        if ((string) $storedUpdatedAt === (string) $loadedUpdatedAt) {
            return false;
        }

        $storedDay = substr((string) $storedExpiry, 0, 10);
        $submittedDay = substr((string) $submittedExpiry, 0, 10);

        return $storedDay !== '' && $submittedDay !== '' && $storedDay > $submittedDay;
    }

    /**
     * The renewal already stored is an identical retry. It includes the number.
     *
     * @param array{id?: mixed, expiry?: mixed, pending?: mixed, front?: mixed, back?: mixed} $stored
     * @param array{id?: mixed, expiry?: mixed, pending?: mixed, front?: mixed, back?: mixed} $submitted
     */
    public static function renewalAlreadyStored(array $stored, array $submitted): bool
    {
        return self::sameText($stored['id'] ?? null, $submitted['id'] ?? null)
            && substr((string) ($stored['expiry'] ?? ''), 0, 10) === substr((string) ($submitted['expiry'] ?? ''), 0, 10)
            && (int) ($stored['pending'] ?? 0) === (int) ($submitted['pending'] ?? 0)
            && self::sameText($stored['front'] ?? null, $submitted['front'] ?? null)
            && self::sameText($stored['back'] ?? null, $submitted['back'] ?? null);
    }

    /**
     * A staff number-only edit, including one in the same second, conflicts.
     * A renewal whose stored number is still the number this request loaded does not.
     *
     * @param array{id?: mixed, front?: mixed, back?: mixed, updated_at?: mixed} $loaded
     * @param array{id?: mixed, front?: mixed, back?: mixed, updated_at?: mixed, expiry?: mixed} $stored
     * @param mixed $submittedExpiry
     */
    public static function renewalConflicts(array $loaded, array $stored, $submittedExpiry): bool
    {
        $photosMatch = self::sameText($stored['front'] ?? null, $loaded['front'] ?? null)
            && self::sameText($stored['back'] ?? null, $loaded['back'] ?? null);
        $numberMatch = self::sameText($stored['id'] ?? null, $loaded['id'] ?? null);
        if (!$photosMatch || !$numberMatch) {
            return true;
        }

        // The date now stored is not the date this request loaded. A longer
        // date is not evidence that it is newer, and the same whole second
        // cannot separate a student edit from a nightly correction.
        if (array_key_exists('expiry', $loaded)) {
            $loadedDay = substr((string) $loaded['expiry'], 0, 10);
            $storedDay = substr((string) ($stored['expiry'] ?? ''), 0, 10);
            if ($loadedDay !== $storedDay) {
                return true;
            }
        }

        return self::keepNewerStudentExpiry(
            $loaded['updated_at'] ?? null,
            $stored['updated_at'] ?? null,
            $stored['expiry'] ?? null,
            $submittedExpiry
        );
    }

    /**
     * The conditional write must still see the number this request loaded.
     *
     * @param array{id?: mixed, front?: mixed, back?: mixed} $loaded
     * @param mixed $storedUpdatedAt
     * @return array<string, mixed>
     */
    public static function renewalWriteGuard(array $loaded, $storedUpdatedAt): array
    {
        $guard = [
            'candidate_civil_photo_front' => $loaded['front'] ?? null,
            'candidate_civil_photo_back' => $loaded['back'] ?? null,
            'candidate_civil_id' => $loaded['id'] ?? null,
            'candidate_updated_at' => $storedUpdatedAt,
        ];
        if (array_key_exists('expiry', $loaded)) {
            $guard['candidate_civil_expiry_date'] = $loaded['expiry'];
        }

        return $guard;
    }

    /**
     * @param mixed $left
     * @param mixed $right
     */
    private static function sameText($left, $right): bool
    {
        return trim((string) $left) === trim((string) $right);
    }

    /**
     * Files to delete after the database outcome is known.
     * A committed row keeps every key it still stores, including one key shared
     * by both sides. An uncommitted row keeps its previous files and drops the
     * copies that were never stored.
     *
     * @param array<int, array{old: string, new: string}> $plans
     * @param array<int, string|null> $stillReferenced
     * @return string[]
     */
    public static function keysToRemove(array $plans, bool $committed, array $stillReferenced): array
    {
        $keep = [];
        foreach ($stillReferenced as $key) {
            $normalized = CivilIdDocumentRead::storageKey($key);
            if ($normalized !== '') {
                $keep[$normalized] = true;
            }
        }

        $remove = [];
        foreach ($plans as $plan) {
            $candidate = $committed ? ($plan['old'] ?? '') : ($plan['new'] ?? '');
            $counterpart = $committed ? ($plan['new'] ?? '') : ($plan['old'] ?? '');
            if ($candidate !== '' && $candidate !== $counterpart && !isset($keep[$candidate])) {
                $remove[$candidate] = true;
            }
        }

        return array_keys($remove);
    }

    /**
     * @param object $storage delete(string $key): void
     * @param array<int, array{old: string, new: string}> $plans
     * @param array<int, string|null> $stillReferenced
     */
    public static function applyFailure($storage, array $plans, array $stillReferenced = []): void
    {
        foreach (self::keysToRemove($plans, false, $stillReferenced) as $key) {
            try {
                $storage->delete($key);
            } catch (\Throwable $e) {
                // The database still has the previous key. A failed cleanup must not hide that.
            }
        }
    }

    /**
     * @param object $storage delete(string $key): void
     * @param array<int, array{old: string, new: string}> $plans
     * @param array<int, string|null> $stillReferenced
     */
    public static function applySuccess($storage, array $plans, array $stillReferenced = []): void
    {
        foreach (self::keysToRemove($plans, true, $stillReferenced) as $key) {
            try {
                $storage->delete($key);
            } catch (\Throwable $e) {
                // The new row is already stored. A failed cleanup of the previous file must not undo it.
            }
        }
    }
}
