<?php

/**
 * Runnable without the Yii application:
 * php common/tests/civil_id_commit_test.php
 */

require dirname(__DIR__) . '/components/CivilIdDocumentRead.php';
require dirname(__DIR__) . '/components/CivilIdPhotoCommit.php';

use common\components\CivilIdDocumentRead;
use common\components\CivilIdPhotoCommit;

$failed = 0;

function check($label, $condition)
{
    global $failed;
    if ($condition) {
        echo "PASS {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL {$label}\n";
}

/** The success body extractExpiryDate returns for these LINE texts. Ids are empty. */
function extractorLinePayload(array $lines): array
{
    $matches = [];
    foreach ($lines as $line) {
        if (preg_match_all('/([0-2][0-9]|3[01])\/(0[1-9]|1[0-2])\/(19|20)\d\d/', (string) $line, $found) > 0) {
            foreach ($found[0] as $date) {
                $matches[] = $date;
            }
        }
    }

    return [
        'operation' => 'success',
        'matches' => $matches,
        'lines' => $lines,
        'ids' => [],
    ];
}

final class MemoryStorage
{
    public $files = [];
    public $failCopy = false;

    public function copy($from, $to, $bucket = '')
    {
        if ($this->failCopy || !isset($this->files[$from])) {
            throw new RuntimeException('copy failed');
        }
        $this->files[$to] = $this->files[$from];
    }

    public function delete($key)
    {
        unset($this->files[$key]);
    }
}

function commitSide(MemoryStorage $storage, array $record, $side, $tempKey, callable $persist)
{
    $attr = $side === 'back' ? 'back' : 'front';
    $previous = $record;

    try {
        $plan = CivilIdPhotoCommit::plan($record[$attr] ?? '', $tempKey);
        $storage->copy($tempKey, $plan['new'], 'temp');
    } catch (Throwable $e) {
        return ['ok' => false, 'record' => $previous];
    }

    $next = $record;
    $next[$attr] = $tempKey;
    $next['id'] = null;
    $next['expiry'] = null;
    $saved = false;

    try {
        $saved = (bool) $persist($next);
    } catch (Throwable $e) {
        $saved = false;
    }

    if (!$saved) {
        CivilIdPhotoCommit::applyFailure($storage, [$plan]);
        return ['ok' => false, 'record' => $previous];
    }

    CivilIdPhotoCommit::applySuccess($storage, [$plan]);
    return ['ok' => true, 'record' => $next];
}

$prefixed = CivilIdDocumentRead::storageKey('photos/card-front.png');
$bare = CivilIdDocumentRead::storageKey('card-front.png');
$legacy = CivilIdDocumentRead::storageKey('candidate-civil-id/card-front.png');
check('prefixed key is not doubled', $prefixed === 'photos/card-front.png');
check('bare key gets one photos prefix', $bare === 'photos/card-front.png');
check('legacy folder uses the filename once', $legacy === 'photos/card-front.png');

$seen = [];
$future = CivilIdDocumentRead::interpret(
    'photos/card-front.png',
    'card-back.png',
    function ($key) use (&$seen) {
        $seen[] = $key;
        return [
            'operation' => 'success',
            'matches' => ['14/10/2028'],
            'ids' => ['290101400004'],
        ];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('a future front still checks the back photo', $seen === ['photos/card-front.png', 'photos/card-back.png']);
check('recognized date is kept', $future['expiry'] === '2028-10-14');
check('recognized id is kept', $future['civilId'] === '290101400004');
check('recognized date has no error', $future['error'] === null);

$seen = [];
$none = CivilIdDocumentRead::interpret(
    'card-front.png',
    'photos/card-back.png',
    function ($key) use (&$seen) {
        $seen[] = $key;
        return ['operation' => 'success', 'matches' => [], 'ids' => []];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('no date reads both normalized keys', $seen === ['photos/card-front.png', 'photos/card-back.png']);
check('no date leaves the expiry empty', $none['expiry'] === null);
check('no date leaves the id empty', $none['civilId'] === null);
check('no date is not an error', $none['error'] === null);

$seen = [];
$broken = CivilIdDocumentRead::interpret(
    'photos/card-front.png',
    'photos/card-back.png',
    function ($key) use (&$seen) {
        $seen[] = $key;
        return ['operation' => 'error', 'matches' => [], 'ids' => []];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('reader failure still requests both keys', $seen === ['photos/card-front.png', 'photos/card-back.png']);
check('reader failure does not invent a date', $broken['expiry'] === null && $broken['error'] === null);

$seen = [];
$expired = CivilIdDocumentRead::interpret(
    'card-front.png',
    'card-back.png',
    function ($key) use (&$seen) {
        $seen[] = $key;
        return ['operation' => 'success', 'matches' => ['14/10/2020'], 'ids' => []];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('expired date is rejected', $expired['error'] === 'expired' && $expired['expiry'] === null);
check('expired front key is the normalized key', $seen[0] === 'photos/card-front.png');

$kuwaitEveningBeforeUtc = strtotime('2026-12-01 22:00:00 UTC');
$todayInKuwait = CivilIdDocumentRead::interpret(
    'card-front.png',
    null,
    function () {
        return ['operation' => 'success', 'matches' => ['02/12/2026'], 'ids' => ['290101400099']];
    },
    $kuwaitEveningBeforeUtc
);
check('Kuwait today is expired even while UTC is still yesterday', $todayInKuwait['error'] === 'expired' && $todayInKuwait['expiry'] === null);

$tomorrowInKuwait = CivilIdDocumentRead::interpret(
    'card-front.png',
    null,
    function () {
        return ['operation' => 'success', 'matches' => ['03/12/2026'], 'ids' => []];
    },
    $kuwaitEveningBeforeUtc
);
check('the next Kuwait day is accepted', $tomorrowInKuwait['error'] === null && $tomorrowInKuwait['expiry'] === '2026-12-03');

$impossible = CivilIdDocumentRead::interpret(
    'card-front.png',
    'card-back.png',
    function () {
        return ['operation' => 'success', 'matches' => ['31/02/2028'], 'ids' => ['290101400009']];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('an impossible day is not a recognized expiry', $impossible['expiry'] === null && $impossible['error'] === null);

$idOnly = ['operation' => 'success', 'matches' => [], 'ids' => ['290101400111']];
$noDate = ['operation' => 'success', 'matches' => ['not-a-date'], 'ids' => []];
$failedRead = ['operation' => 'error', 'matches' => [], 'ids' => []];
$realDay = ['operation' => 'success', 'matches' => ['14/10/2028'], 'ids' => ['290101400009']];
check('an ID number alone is not a usable expiry', CivilIdDocumentRead::usableExpiry($idOnly) === null);
check('an unreadable date is not a usable expiry', CivilIdDocumentRead::usableExpiry($noDate) === null);
check('a failed read is not a usable expiry', CivilIdDocumentRead::usableExpiry($failedRead) === null);
check('a real calendar day is a usable expiry', CivilIdDocumentRead::usableExpiry($realDay) === '2028-10-14');
check('a pending renewal keeps the submitted expiry', CivilIdDocumentRead::replacementExpiry('2029-03-20', '2028-10-14', true) === null);
check('a confirmed record can take a different recognized day', CivilIdDocumentRead::replacementExpiry('2029-03-20', '2028-10-14', false) === '2028-10-14');

$matched = [
    'expiry' => '2028-10-14',
    'civilId' => '290101400009',
    'error' => null,
];
$expiredBack = CivilIdDocumentRead::interpret(
    'valid-front.png',
    'expired-back.png',
    function ($key) {
        if (strpos((string) $key, 'expired-back') !== false) {
            return ['operation' => 'success', 'matches' => ['14/10/2020'], 'ids' => []];
        }

        return ['operation' => 'success', 'matches' => ['14/10/2028'], 'ids' => ['290101400145']];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('an expired back is rejected when the front has a future date', $expiredBack['error'] === 'expired');
check('an expired back was read', in_array('photos/expired-back.png', $expiredBack['keys'], true));

$unreadableBack = CivilIdDocumentRead::interpret(
    'valid-front.png',
    'unreadable-back.png',
    function ($key) {
        if (strpos((string) $key, 'unreadable-back') !== false) {
            return ['operation' => 'success', 'matches' => [], 'ids' => []];
        }

        return ['operation' => 'success', 'matches' => ['14/10/2028'], 'ids' => ['290101400145']];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('an unreadable back stays saveable with the front date', $unreadableBack['error'] === null && $unreadableBack['expiry'] === '2028-10-14');
check('an unreadable replacement does not confirm', CivilIdDocumentRead::confirmsSubmission($unreadableBack, '2028-10-14', '290101400145', '2026-12-02') === false);

$oneSided = CivilIdDocumentRead::interpret(
    'valid-one-front.png',
    'expired-card-back.png',
    function ($key) {
        if (strpos((string) $key, 'expired-card-back') !== false) {
            return ['operation' => 'success', 'matches' => ['14/10/2020'], 'ids' => []];
        }

        return ['operation' => 'success', 'matches' => ['14/10/2028'], 'ids' => ['290101400148']];
    },
    strtotime('2026-12-01 12:00:00 UTC'),
    ['replaced' => ['front']]
);
check('an unchanged expired back does not reject the new front', $oneSided['error'] === null && $oneSided['expiry'] === '2028-10-14' && $oneSided['incomplete'] === true);
check('a one-sided renewal of an expired card stays pending', CivilIdDocumentRead::confirmsSubmission($oneSided, '2028-10-14', '290101400148', '2026-12-02') === false);

$expiredAlone = CivilIdDocumentRead::interpret(
    'missing-expired-front.png',
    null,
    function () {
        return ['operation' => 'success', 'matches' => ['14/10/2020'], 'ids' => []];
    },
    strtotime('2026-12-01 12:00:00 UTC'),
    ['replaced' => ['front']]
);
check('an expired front is rejected when the back is missing', $expiredAlone['error'] === 'expired');

$expiredBackAlone = CivilIdDocumentRead::interpret(
    null,
    'missing-expired-back.png',
    function () {
        return ['operation' => 'success', 'matches' => ['14/10/2020'], 'ids' => []];
    },
    strtotime('2026-12-01 12:00:00 UTC'),
    ['replaced' => ['back']]
);
check('an expired back is rejected when the front is missing', $expiredBackAlone['error'] === 'expired');

$conflict = CivilIdDocumentRead::interpret(
    'conflict-new-front.png',
    'conflict-new-back.png',
    function ($key) {
        if (strpos((string) $key, 'conflict-new-back') !== false) {
            return ['operation' => 'success', 'matches' => ['14/10/2029'], 'ids' => []];
        }

        return ['operation' => 'success', 'matches' => ['14/10/2028'], 'ids' => ['290101400150']];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('different future dates stay saveable', $conflict['error'] === null && $conflict['dateConflict'] === true);
check('different future dates do not confirm', CivilIdDocumentRead::confirmsSubmission($conflict, '2028-10-14', '290101400150', '2026-12-02') === false);

$agreed = CivilIdDocumentRead::interpret(
    'emptyid-new-front.png',
    'emptyid-new-back.png',
    function () {
        return ['operation' => 'success', 'matches' => ['14/10/2028'], 'ids' => []];
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('matching future dates still confirm when the reader returns no ID', CivilIdDocumentRead::confirmsSubmission($agreed, '2028-10-14', '290101400151', '2026-12-02') === true);

$noNumber = [
    'expiry' => '2028-10-14',
    'civilId' => '',
    'error' => null,
];
check('a matching future expiry confirms when the reader returns no ID', CivilIdDocumentRead::confirmsSubmission($noNumber, '2028-10-14', '290101400009', '2026-12-02') === true);
check('a matching read confirms the submitted record', CivilIdDocumentRead::confirmsSubmission($matched, '2028-10-14', '290101400009', '2026-12-02') === true);
check('a different recognized expiry stays pending', CivilIdDocumentRead::confirmsSubmission($matched, '2028-12-01', '290101400009', '2026-12-02') === false);
check('a different recognized ID stays pending', CivilIdDocumentRead::confirmsSubmission($matched, '2028-10-14', '290101400093', '2026-12-02') === false);
check('an impossible read does not confirm the record', CivilIdDocumentRead::confirmsSubmission($impossible, '2028-12-01', '290101400093', '2026-12-02') === false);
check('an unreadable read does not confirm the record', CivilIdDocumentRead::confirmsSubmission($broken, '2028-12-01', '290101400093', '2026-12-02') === false);
check('a shared file is kept when the other side still uses it', CivilIdPhotoCommit::mayDeleteStoredFile('shared.png', 'photos/shared.png') === false);
check('a distinct file can be removed', CivilIdPhotoCommit::mayDeleteStoredFile('front.png', 'back.png') === true);
check('an empty removal deletes nothing', CivilIdPhotoCommit::mayDeleteStoredFile('', 'back.png') === false);

$original = 'photos/original-front.png';
$record = [
    'front' => 'original-front.png',
    'back' => 'original-back.png',
    'id' => '290101400004',
    'expiry' => '2027-06-01',
];

$failedCopy = new MemoryStorage();
$failedCopy->files = [
    $original => 'original-bytes',
    'photos/original-back.png' => 'back-bytes',
];
$failedCopy->failCopy = true;
$copyResult = commitSide($failedCopy, $record, 'front', 'missing-front.png', function () {
    return true;
});
check('failed copy keeps the record', $copyResult['ok'] === false && $copyResult['record'] === $record);
check('failed copy keeps the original file', ($failedCopy->files[$original] ?? null) === 'original-bytes');
check('failed copy does not create the replacement', !isset($failedCopy->files['photos/missing-front.png']));

$failedSave = new MemoryStorage();
$failedSave->files = [
    $original => 'original-bytes',
    'photos/original-back.png' => 'back-bytes',
    'new-front.png' => 'new-bytes',
];
$saveResult = commitSide($failedSave, $record, 'front', 'new-front.png', function () {
    return false;
});
check('failed save keeps the record', $saveResult['ok'] === false && $saveResult['record']['expiry'] === '2027-06-01');
check('failed save keeps the original file', ($failedSave->files[$original] ?? null) === 'original-bytes');
check('failed save removes the uncommitted copy', !isset($failedSave->files['photos/new-front.png']));

$saved = new MemoryStorage();
$saved->files = [
    $original => 'original-bytes',
    'new-front.png' => 'new-bytes',
];
$ok = commitSide($saved, $record, 'front', 'new-front.png', function ($next) {
    return $next['expiry'] === null && $next['front'] === 'new-front.png';
});
check('successful save commits the new key', $ok['ok'] === true && $ok['record']['front'] === 'new-front.png');
check('successful save removes the previous file', !isset($saved->files[$original]));
check('successful save keeps the new file', ($saved->files['photos/new-front.png'] ?? null) === 'new-bytes');

function commitBoth(MemoryStorage $storage, array $record, $frontTemp, $backTemp, callable $persist)
{
    $previous = $record;
    $plans = [];

    try {
        if ($frontTemp) {
            $plan = CivilIdPhotoCommit::plan($record['front'] ?? '', $frontTemp);
            $storage->copy($frontTemp, $plan['new'], 'temp');
            $plans[] = $plan + ['side' => 'front', 'temp' => $frontTemp];
        }
        if ($backTemp) {
            $plan = CivilIdPhotoCommit::plan($record['back'] ?? '', $backTemp);
            $storage->copy($backTemp, $plan['new'], 'temp');
            $plans[] = $plan + ['side' => 'back', 'temp' => $backTemp];
        }
    } catch (Throwable $e) {
        CivilIdPhotoCommit::applyFailure($storage, $plans);
        return ['ok' => false, 'record' => $previous];
    }

    $next = $record;
    foreach ($plans as $plan) {
        $next[$plan['side']] = $plan['temp'];
    }
    $next['id'] = '290101400099';
    $next['expiry'] = '2029-01-01';
    $saved = false;

    try {
        $saved = (bool) $persist($next);
    } catch (Throwable $e) {
        $saved = false;
    }

    if (!$saved) {
        CivilIdPhotoCommit::applyFailure($storage, $plans);
        return ['ok' => false, 'record' => $previous];
    }

    CivilIdPhotoCommit::applySuccess($storage, $plans);
    return ['ok' => true, 'record' => $next];
}

$bothRecord = [
    'front' => 'original-front.png',
    'back' => 'original-back.png',
    'id' => '290101400004',
    'expiry' => '2027-06-01',
];
$partial = new MemoryStorage();
$partial->files = [
    'photos/original-front.png' => 'front-bytes',
    'photos/original-back.png' => 'back-bytes',
    'new-front.png' => 'new-front-bytes',
];
$partialResult = commitBoth($partial, $bothRecord, 'new-front.png', 'missing-back.png', function () {
    return true;
});
check('front success and back failure keeps the record', $partialResult['ok'] === false && $partialResult['record'] === $bothRecord);
check('front success and back failure keeps both originals', ($partial->files['photos/original-front.png'] ?? null) === 'front-bytes' && ($partial->files['photos/original-back.png'] ?? null) === 'back-bytes');
check('front success and back failure removes the front copy', !isset($partial->files['photos/new-front.png']));

$writeFail = new MemoryStorage();
$writeFail->files = [
    'photos/original-front.png' => 'front-bytes',
    'photos/original-back.png' => 'back-bytes',
    'new-front.png' => 'new-front-bytes',
    'new-back.png' => 'new-back-bytes',
];
$writeResult = commitBoth($writeFail, $bothRecord, 'new-front.png', 'new-back.png', function () {
    throw new RuntimeException('database write failed');
});
check('database failure after both copies keeps the record', $writeResult['ok'] === false && $writeResult['record']['expiry'] === '2027-06-01');
check('database failure removes both new copies', !isset($writeFail->files['photos/new-front.png']) && !isset($writeFail->files['photos/new-back.png']));
check('database failure keeps both original files', ($writeFail->files['photos/original-front.png'] ?? null) === 'front-bytes' && ($writeFail->files['photos/original-back.png'] ?? null) === 'back-bytes');

$bothOk = new MemoryStorage();
$bothOk->files = [
    'photos/original-front.png' => 'front-bytes',
    'photos/original-back.png' => 'back-bytes',
    'new-front.png' => 'new-front-bytes',
    'new-back.png' => 'new-back-bytes',
];
$bothSaved = commitBoth($bothOk, $bothRecord, 'new-front.png', 'new-back.png', function ($next) {
    return $next['expiry'] === '2029-01-01' && $next['id'] === '290101400099';
});
check('two-photo save stores the entered expiry', $bothSaved['ok'] === true && $bothSaved['record']['expiry'] === '2029-01-01');
check('two-photo save replaces both files', ($bothOk->files['photos/new-front.png'] ?? null) === 'new-front-bytes' && ($bothOk->files['photos/new-back.png'] ?? null) === 'new-back-bytes');
check('two-photo save removes both originals', !isset($bothOk->files['photos/original-front.png']) && !isset($bothOk->files['photos/original-back.png']));

$dateOnly = $bothRecord;
check('date-only edit does not require photo keys', $dateOnly['front'] === 'original-front.png' && $dateOnly['back'] === 'original-back.png');

$kuwaitNow = new DateTimeImmutable('2026-12-01 12:00:00', new DateTimeZone('UTC'));
$kuwaitToday = CivilIdDocumentRead::kuwaitToday($kuwaitNow);
check('Kuwait today is 1 December for noon UTC', $kuwaitToday === '2026-12-01');
check('yesterday is not a future expiry', CivilIdDocumentRead::expiryIsFuture('2026-11-30', $kuwaitToday) === false);
check('today is not a future expiry', CivilIdDocumentRead::expiryIsFuture('2026-12-01', $kuwaitToday) === false);
check('tomorrow is a future expiry', CivilIdDocumentRead::expiryIsFuture('2026-12-02', $kuwaitToday) === true);

check('an unrelated save has no photo plan', CivilIdPhotoCommit::needsStorage([]) === false);

$latePlans = [
    ['old' => 'photos/original-front.png', 'new' => 'photos/late-front.png'],
    ['old' => 'photos/original-back.png', 'new' => 'photos/late-back.png'],
];
$late = new MemoryStorage();
$late->files = [
    'photos/original-front.png' => 'front-bytes',
    'photos/original-back.png' => 'back-bytes',
    'photos/late-front.png' => 'new-front-bytes',
    'photos/late-back.png' => 'new-back-bytes',
];
$lateRecord = [
    'front' => 'late-front.png',
    'back' => 'late-back.png',
];
try {
    throw new RuntimeException('after the row was written');
} catch (Throwable $e) {
    foreach (CivilIdPhotoCommit::keysToRemove($latePlans, true, [$lateRecord['front'], $lateRecord['back']]) as $key) {
        $late->delete($key);
    }
}
check('exception after the write keeps the stored front', ($late->files['photos/late-front.png'] ?? null) === 'new-front-bytes');
check('exception after the write keeps the stored back', ($late->files['photos/late-back.png'] ?? null) === 'new-back-bytes');
check('exception after the write removes the replaced front', !isset($late->files['photos/original-front.png']));
check('exception after the write removes the replaced back', !isset($late->files['photos/original-back.png']));

$sharedPlans = [
    ['old' => 'photos/shared.png', 'new' => 'photos/replaced-front.png'],
];
$shared = new MemoryStorage();
$shared->files = [
    'photos/shared.png' => 'shared-bytes',
    'photos/replaced-front.png' => 'front-bytes',
];
foreach (CivilIdPhotoCommit::keysToRemove($sharedPlans, true, ['replaced-front.png', 'shared.png']) as $key) {
    $shared->delete($key);
}
check('a shared key still used by the other side stays', ($shared->files['photos/shared.png'] ?? null) === 'shared-bytes');
check('the replacement referenced by the row stays', ($shared->files['photos/replaced-front.png'] ?? null) === 'front-bytes');

$losingPlans = [
    ['old' => 'photos/shared-old-front.png', 'new' => 'photos/shared-key-front.png'],
];
$losing = new MemoryStorage();
$losing->files = [
    'photos/shared-old-front.png' => 'old-bytes',
    'photos/shared-key-front.png' => 'shared-bytes',
];
foreach (CivilIdPhotoCommit::keysToRemove($losingPlans, false, ['shared-key-front.png', 'shared-old-back.png']) as $key) {
    $losing->delete($key);
}
check('a losing renewal keeps a file the winning row references', ($losing->files['photos/shared-key-front.png'] ?? null) === 'shared-bytes');
check('an identical retry does not remove the stored file', CivilIdPhotoCommit::keysToRemove([
    ['old' => 'photos/shared-key-front.png', 'new' => 'photos/shared-key-front.png'],
], false, []) === []);
check('a newer student expiry is kept when that save changed the update time', CivilIdPhotoCommit::keepNewerStudentExpiry(
    '2026-12-03 13:22:22',
    '2026-12-03 17:11:43',
    '2032-08-08',
    '2030-05-05'
) === true);
check('a nightly correction does not outrank the student renewal', CivilIdPhotoCommit::keepNewerStudentExpiry(
    '2026-12-03 13:22:22',
    '2026-12-03 13:22:22',
    '2032-08-08',
    '2030-05-05'
) === false);
check('an older student expiry does not block a newer photo renewal', CivilIdPhotoCommit::keepNewerStudentExpiry(
    '2026-12-03 13:22:22',
    '2026-12-03 17:11:43',
    '2028-01-01',
    '2031-09-09'
) === false);

$loadedNumber = [
    'id' => '290101400001',
    'front' => 'front-a.png',
    'back' => 'back-a.png',
    'updated_at' => '2026-12-15 10:00:00',
];
$staffNumber = [
    'id' => '290101400222',
    'front' => 'front-a.png',
    'back' => 'back-a.png',
    'updated_at' => '2026-12-15 10:00:00',
    'expiry' => '2031-01-01',
];
check('a same-second staff number conflicts', CivilIdPhotoCommit::renewalConflicts($loadedNumber, $staffNumber, '2031-01-01') === true);
$staffLater = $staffNumber;
$staffLater['updated_at'] = '2026-12-15 10:00:01';
check('a later staff number conflicts even when the expiry is unchanged', CivilIdPhotoCommit::renewalConflicts($loadedNumber, $staffLater, '2031-01-01') === true);
$legitimateNumber = $staffNumber;
$legitimateNumber['id'] = '290101400001';
check('a number edit of the loaded card does not conflict', CivilIdPhotoCommit::renewalConflicts($loadedNumber, $legitimateNumber, '2031-01-01') === false);
$guard = CivilIdPhotoCommit::renewalWriteGuard($loadedNumber, $staffNumber['updated_at']);
check('the conditional write still requires the loaded number', $guard['candidate_civil_id'] === '290101400001'
    && $guard['candidate_civil_photo_front'] === 'front-a.png'
    && $guard['candidate_civil_photo_back'] === 'back-a.png');
check('an identical retry matches the stored number', CivilIdPhotoCommit::renewalAlreadyStored([
    'id' => '290101400222',
    'expiry' => '2031-01-01',
    'pending' => 1,
    'front' => 'front-a.png',
    'back' => 'back-a.png',
], [
    'id' => '290101400222',
    'expiry' => '2031-01-01 00:00:00',
    'pending' => 1,
    'front' => 'front-a.png',
    'back' => 'back-a.png',
]) === true);
check('a different number is not an identical retry', CivilIdPhotoCommit::renewalAlreadyStored([
    'id' => '290101400222',
    'expiry' => '2031-01-01',
    'pending' => 1,
    'front' => 'front-a.png',
    'back' => 'back-a.png',
], [
    'id' => '290101400001',
    'expiry' => '2031-01-01',
    'pending' => 1,
    'front' => 'front-a.png',
    'back' => 'back-a.png',
]) === false);

$losingCopy = new MemoryStorage();
$losingCopy->files = [
    'photos/front-a.png' => 'front-bytes',
    'photos/back-a.png' => 'back-bytes',
    'photos/new-front.png' => 'new-bytes',
];
CivilIdPhotoCommit::applyFailure(
    $losingCopy,
    [CivilIdPhotoCommit::plan('front-a.png', 'new-front.png')],
    ['front-a.png', 'back-a.png']
);
check('the losing photo copy is removed', !isset($losingCopy->files['photos/new-front.png']));
check('the referenced front still opens', ($losingCopy->files['photos/front-a.png'] ?? null) === 'front-bytes');
check('the referenced back still opens', ($losingCopy->files['photos/back-a.png'] ?? null) === 'back-bytes');

$birthThenExpiry = ['Date of Birth', '15/12/2004', 'Date of Issue', '01/01/2020', 'Expiry Date', '14/10/2028'];
$expiryThenBirth = ['14/10/2028', 'Expiry Date', '01/01/2020', 'Date of Issue', '15/12/2004', 'Date of Birth'];
$labeled = function ($lines) {
    return [
        'operation' => 'success',
        'matches' => ['15/12/2004', '01/01/2020', '14/10/2028'],
        'lines' => $lines,
        'ids' => ['290101400145'],
    ];
};
$ordered = CivilIdDocumentRead::interpret(
    'labeled-front.png',
    'labeled-back.png',
    function ($key) use ($birthThenExpiry, $expiryThenBirth, $labeled) {
        if (strpos((string) $key, 'labeled-back') !== false) {
            return $labeled($expiryThenBirth);
        }

        return $labeled($birthThenExpiry);
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('labeled dates keep the expiry on both sides whatever the printed order', $ordered['error'] === null
    && $ordered['ambiguous'] === false
    && $ordered['expiry'] === '2028-10-14');
check('a labeled expiry still confirms when the reader returns no id', CivilIdDocumentRead::confirmsSubmission([
    'expiry' => $ordered['expiry'],
    'civilId' => '',
    'error' => null,
    'ambiguous' => false,
], '2028-10-14', '290101400145', '2026-12-02') === true);
check('a labeled expiry stays pending when the returned number differs', CivilIdDocumentRead::confirmsSubmission(
    $ordered,
    '2028-10-14',
    '290101400999',
    '2026-12-02'
) === false);

$expiredLabel = CivilIdDocumentRead::interpret(
    'expired-label-front.png',
    'expired-label-back.png',
    function () {
        return [
            'operation' => 'success',
            'matches' => ['15/12/2004', '14/10/2020'],
            'lines' => ['Date of Birth', '15/12/2004', 'Expiry Date', '14/10/2020'],
            'ids' => [],
        ];
    },
    strtotime('2026-12-01 12:00:00 UTC'),
    ['replaced' => ['front', 'back']]
);
check('a labeled expiry that is already over is still rejected', $expiredLabel['error'] === 'expired');

$mixed = [
    'operation' => 'success',
    'matches' => ['14/10/2028', '15/12/2004', '01/01/2020'],
    'ids' => ['290101400145'],
];
$mixedRead = CivilIdDocumentRead::interpret(
    'mixed-front.png',
    'mixed-back.png',
    function () use ($mixed) {
        return $mixed;
    },
    strtotime('2026-12-01 12:00:00 UTC')
);
check('unlabeled birth, issue, and expiry dates stay pending', $mixedRead['error'] === null
    && $mixedRead['ambiguous'] === true
    && $mixedRead['expiry'] === null);
check('an unlabeled mix does not confirm just because one date was typed', CivilIdDocumentRead::confirmsSubmission(
    $mixedRead,
    '2028-10-14',
    '290101400145',
    '2026-12-02'
) === false);
check('an unlabeled mix is not a usable expiry', CivilIdDocumentRead::usableExpiry($mixed) === null);
check('the scheduled recheck leaves the stored expiry unchanged when the dates are ambiguous', CivilIdDocumentRead::replacementExpiry(
    '2031-01-01',
    CivilIdDocumentRead::usableExpiry($mixed),
    false
) === null);
check('a pending renewal still keeps its submitted expiry', CivilIdDocumentRead::replacementExpiry(
    '2031-01-01',
    '2028-10-14',
    true
) === null);

$oneLine = function (array $lines) {
    return [
        'operation' => 'success',
        'matches' => ['15/12/2004', '14/10/2032'],
        'lines' => $lines,
        'ids' => ['290010113031'],
    ];
};
$readLine = function (array $lines) use ($oneLine) {
    $payload = $oneLine($lines);
    $result = CivilIdDocumentRead::interpret(
        'line-front.png',
        'line-back.png',
        function () use ($payload) {
            return $payload;
        },
        strtotime('2026-12-16 00:30:00 UTC')
    );

    return [$result, CivilIdDocumentRead::usableExpiry($payload), CivilIdDocumentRead::replacementExpiry(
        '2028-10-14',
        CivilIdDocumentRead::usableExpiry($payload),
        false
    )];
};
foreach ([
    'Date of Birth 15/12/2004 Expiry Date 14/10/2032',
    'Expiry Date 14/10/2032 Date of Birth 15/12/2004',
    'تاريخ الميلاد 15/12/2004 تاريخ الانتهاء 14/10/2032',
    'تاريخ الانتهاء 14/10/2032 تاريخ الميلاد 15/12/2004',
] as $pairedLine) {
    [$paired, $pairedUsable, $pairedNightly] = $readLine([$pairedLine]);
    check('a paired expiry is 14 October 2032 for ' . $pairedLine, $paired['error'] === null
        && $paired['ambiguous'] === false
        && $paired['expiry'] === '2032-10-14'
        && $pairedUsable === '2032-10-14'
        && $pairedNightly === '2032-10-14');
}
[$issueAndExpiry, $issueUsable] = $readLine(['Date of Issue 01/01/2020 Expiry Date 14/10/2032']);
check('issue and expiry on one line use only the expiry', $issueAndExpiry['error'] === null
    && $issueAndExpiry['expiry'] === '2032-10-14'
    && $issueUsable === '2032-10-14');
foreach ([
    '14/10/2029 14/10/2032',
    'Expiry Date 14/10/2029 Expiry Date 14/10/2032',
    'Expiry Date 15/12/2004 14/10/2032',
    'Date of Birth Expiry Date 14/10/2032',
] as $unclearLine) {
    $unclearPayload = [
        'operation' => 'success',
        'matches' => ['14/10/2029', '14/10/2032'],
        'lines' => [$unclearLine],
        'ids' => [],
    ];
    $unclear = CivilIdDocumentRead::interpret(
        'unclear-front.png',
        'unclear-back.png',
        function () use ($unclearPayload) {
            return $unclearPayload;
        },
        strtotime('2026-12-16 00:30:00 UTC')
    );
    check('unclear dates stay pending for ' . $unclearLine, $unclear['error'] === null
        && $unclear['ambiguous'] === true
        && $unclear['expiry'] === null
        && CivilIdDocumentRead::usableExpiry($unclearPayload) === null
        && CivilIdDocumentRead::replacementExpiry('2028-10-14', CivilIdDocumentRead::usableExpiry($unclearPayload), false) === null
        && CivilIdDocumentRead::confirmsSubmission($unclear, '2032-10-14', '290010113031', '2026-12-16') === false);
}
$birthOnlyPayload = [
    'operation' => 'success',
    'matches' => ['15/12/2004'],
    'lines' => ['Date of Birth 15/12/2004'],
    'ids' => [],
];
$birthOnly = CivilIdDocumentRead::interpret(
    'birth-front.png',
    'birth-back.png',
    function () use ($birthOnlyPayload) {
        return $birthOnlyPayload;
    },
    strtotime('2026-12-16 00:30:00 UTC')
);
check('a birth date alone is not an expiry and is not a rejection', $birthOnly['error'] === null
    && $birthOnly['expiry'] === null
    && CivilIdDocumentRead::usableExpiry($birthOnlyPayload) === null
    && CivilIdDocumentRead::replacementExpiry('2028-10-14', null, false) === null);
$kuwaitNow = strtotime('2026-12-16 00:30:00 UTC');
foreach (['15/12/2026', '16/12/2026'] as $closedDay) {
    $closedStorage = new MemoryStorage();
    $closedStorage->files = [
        'photos/old-front.png' => 'old-front',
        'photos/old-back.png' => 'old-back',
        'photos/new-front.png' => 'new-front',
    ];
    $closed = CivilIdDocumentRead::interpret(
        'new-front.png',
        'old-back.png',
        function () use ($closedDay) {
            return [
                'operation' => 'success',
                'matches' => [$closedDay],
                'lines' => ['Expiry Date ' . $closedDay],
                'ids' => ['290010113031'],
            ];
        },
        $kuwaitNow,
        ['replaced' => ['front']]
    );
    if ($closed['error'] === 'expired') {
        CivilIdPhotoCommit::applyFailure(
            $closedStorage,
            [CivilIdPhotoCommit::plan('old-front.png', 'new-front.png')],
            ['old-front.png', 'old-back.png']
        );
    }
    check('a labelled expiry of ' . $closedDay . ' rejects the renewal and keeps the stored photos', $closed['error'] === 'expired'
        && $closed['expiry'] === null
        && ($closedStorage->files['photos/old-front.png'] ?? null) === 'old-front'
        && ($closedStorage->files['photos/old-back.png'] ?? null) === 'old-back'
        && !isset($closedStorage->files['photos/new-front.png']));
}
$clearFuture = CivilIdDocumentRead::interpret(
    'future-front.png',
    'future-back.png',
    function () {
        return [
            'operation' => 'success',
            'matches' => ['14/10/2032'],
            'lines' => ['Expiry Date 14/10/2032'],
            'ids' => ['290010113031'],
        ];
    },
    $kuwaitNow
);
check('a clear future expiry can confirm when the number matches', CivilIdDocumentRead::confirmsSubmission(
    $clearFuture,
    '2032-10-14',
    '290010113031',
    '2026-12-16'
) === true);
check('a clear future expiry stays pending when the number differs', CivilIdDocumentRead::confirmsSubmission(
    $clearFuture,
    '2032-10-14',
    '290010113099',
    '2026-12-16'
) === false);

$ambiguousLines = [
    'a date before and after one expiry label' => ['15/12/2004', 'Expiry Date', '14/10/2032'],
    'a date before and after one Arabic expiry label' => ['15/12/2004', 'تاريخ الانتهاء', '14/10/2032'],
    'two future dates around one expiry label' => ['14/10/2029', 'Expiry Date', '14/10/2032'],
    'one date between expiry and birth labels' => ['Expiry Date 15/12/2004 Date of Birth'],
];
foreach ($ambiguousLines as $label => $lines) {
    $payload = [
        'operation' => 'success',
        'matches' => ['15/12/2004', '14/10/2032'],
        'lines' => $lines,
        'ids' => ['290010113031'],
    ];
    $read = CivilIdDocumentRead::interpret(
        'split-front.png',
        'split-back.png',
        function () use ($payload) {
            return $payload;
        },
        strtotime('2026-12-16 00:30:00 UTC')
    );
    check($label . ' is not guessed', $read['error'] === null
        && $read['ambiguous'] === true
        && $read['expiry'] === null
        && CivilIdDocumentRead::usableExpiry($payload) === null
        && CivilIdDocumentRead::replacementExpiry('2028-10-14', CivilIdDocumentRead::usableExpiry($payload), false) === null
        && CivilIdDocumentRead::confirmsSubmission($read, '2032-10-14', '290010113031', '2026-12-16') === false);
}

$storedBack = extractorLinePayload(['Expiry Date 14/10/2032']);
$lineBoundaryNow = strtotime('2026-12-16 00:30:00 UTC');
$readSplit = function (array $frontLines) use ($storedBack, $lineBoundaryNow) {
    $front = extractorLinePayload($frontLines);

    return CivilIdDocumentRead::interpret(
        'replaced-front.png',
        'stored-back.png',
        function ($key) use ($front, $storedBack) {
            if (strpos((string) $key, 'stored-back') !== false) {
                return $storedBack;
            }

            return $front;
        },
        $lineBoundaryNow,
        ['replaced' => ['front']]
    );
};
$birthBesideLabel = [
    'a birth pair must not become the expiry' => ['14/10/2032', 'Date of Birth 15/12/2004', 'Expiry Date'],
    'an Arabic birth pair must not become the expiry' => ['14/10/2032', 'تاريخ الميلاد 15/12/2004', 'تاريخ الانتهاء'],
];
foreach ($birthBesideLabel as $label => $lines) {
    $front = extractorLinePayload($lines);
    $read = $readSplit($lines);
    $usable = CivilIdDocumentRead::usableExpiry($front);
    check($label, $read['error'] === null
        && $read['ambiguous'] === true
        && CivilIdDocumentRead::confirmsSubmission($read, '2032-10-14', '290010113031', '2026-12-16') === false
        && $usable === null
        && CivilIdDocumentRead::replacementExpiry('2028-10-14', $usable, false) === null);
}
$expiredBesideStray = [
    'a labeled 2020 expiry rejects the replacement' => ['14/10/2032', 'Expiry Date 15/12/2020', 'Date of Issue'],
    'an Arabic labeled 2020 expiry rejects the replacement' => ['14/10/2032', 'تاريخ الانتهاء 15/12/2020', 'تاريخ الإصدار'],
];
foreach ($expiredBesideStray as $label => $lines) {
    $front = extractorLinePayload($lines);
    $read = $readSplit($lines);
    $usable = CivilIdDocumentRead::usableExpiry($front);
    check($label, $read['error'] === 'expired'
        && CivilIdDocumentRead::confirmsSubmission($read, '2032-10-14', '290010113031', '2026-12-16') === false
        && $usable === '2020-12-15'
        && CivilIdDocumentRead::replacementExpiry('2028-10-14', $usable, false) === '2020-12-15');
}
$keptSplit = [
    'a date then its expiry label still wins' => ['14/10/2032', 'Expiry Date', '15/12/2004 Date of Birth'],
    'an expiry label then its date still wins' => ['Date of Birth 15/12/2004', 'Expiry Date', '14/10/2032'],
];
foreach ($keptSplit as $label => $lines) {
    $front = extractorLinePayload($lines);
    check($label, CivilIdDocumentRead::usableExpiry($front) === '2032-10-14');
}

$loadedRenewal = [
    'id' => '290010113031',
    'front' => 'old-front.png',
    'back' => 'old-back.png',
    'updated_at' => '2028-01-01 10:00:00',
    'expiry' => '2028-01-01',
];
$sameSecondEdit = [
    'id' => '290010113031',
    'front' => 'old-front.png',
    'back' => 'old-back.png',
    'updated_at' => '2028-01-01 10:00:00',
    'expiry' => '2032-08-08',
];
check('a same-second date edit blocks the slow renewal', CivilIdPhotoCommit::renewalConflicts(
    $loadedRenewal,
    $sameSecondEdit,
    '2030-03-03'
) === true);
$shorterEdit = $sameSecondEdit;
$shorterEdit['updated_at'] = '2028-01-01 10:00:01';
$shorterEdit['expiry'] = '2029-01-01';
check('a later shorter date blocks the slow renewal', CivilIdPhotoCommit::renewalConflicts(
    $loadedRenewal,
    $shorterEdit,
    '2030-03-03'
) === true);
$nightlyLoaded = $loadedRenewal;
$nightlyLoaded['expiry'] = '2032-08-08';
check('a nightly correction already on the loaded row does not block', CivilIdPhotoCommit::renewalConflicts(
    $nightlyLoaded,
    $sameSecondEdit,
    '2030-03-03'
) === false);
$loadedGuard = CivilIdPhotoCommit::renewalWriteGuard($loadedRenewal, $loadedRenewal['updated_at']);
check('the conditional write still requires the loaded expiry', $loadedGuard['candidate_civil_expiry_date'] === '2028-01-01'
    && $loadedGuard['candidate_updated_at'] === '2028-01-01 10:00:00'
    && $loadedGuard['candidate_civil_photo_front'] === 'old-front.png'
    && $loadedGuard['candidate_civil_photo_back'] === 'old-back.png');

$hiddenExpiry = [
    'unlabeled dates before a clear expired line reject the replacement' => ['15/12/2004', '01/01/2020', 'Expiry Date 14/10/2020'],
    'unlabeled dates after a clear expired line reject the replacement' => ['Expiry Date 14/10/2020', '15/12/2004', '01/01/2020'],
    'an Arabic expiry stays expired beside unlabeled dates' => ['15/12/2004', '01/01/2020', 'تاريخ الانتهاء 14/10/2020'],
];
foreach ($hiddenExpiry as $label => $lines) {
    $front = extractorLinePayload($lines);
    $read = $readSplit($lines);
    $usable = CivilIdDocumentRead::usableExpiry($front);
    check($label, $read['error'] === 'expired'
        && $read['ambiguous'] === false
        && CivilIdDocumentRead::confirmsSubmission($read, '2032-10-14', '290010113031', '2026-12-16') === false
        && $usable === '2020-10-14'
        && CivilIdDocumentRead::replacementExpiry('2028-10-14', $usable, false) === '2020-10-14');
}
$todayBesideUnlabeled = extractorLinePayload(['15/12/2004', '01/01/2020', 'Expiry Date 16/12/2026']);
$todayRead = CivilIdDocumentRead::interpret(
    'replaced-front.png',
    'stored-back.png',
    function ($key) use ($todayBesideUnlabeled, $storedBack) {
        if (strpos((string) $key, 'stored-back') !== false) {
            return $storedBack;
        }

        return $todayBesideUnlabeled;
    },
    strtotime('2026-12-15 21:30:00 UTC'),
    ['replaced' => ['front']]
);
check('Kuwait today beside unlabeled dates rejects the replacement', $todayRead['error'] === 'expired'
    && CivilIdDocumentRead::usableExpiry($todayBesideUnlabeled) === '2026-12-16');
$conflictingExpiries = extractorLinePayload(['Expiry Date 14/10/2020', 'Expiry Date 14/10/2032']);
$conflictRead = $readSplit(['Expiry Date 14/10/2020', 'Expiry Date 14/10/2032']);
check('conflicting explicit expiries stay pending', $conflictRead['error'] === null
    && $conflictRead['ambiguous'] === true
    && $conflictRead['expiry'] === null
    && CivilIdDocumentRead::usableExpiry($conflictingExpiries) === null
    && CivilIdDocumentRead::replacementExpiry('2028-10-14', CivilIdDocumentRead::usableExpiry($conflictingExpiries), false) === null);

$conflictsWithNoise = [
    'mixed second line' => ['Expiry Date 14/10/2032', 'Expiry Date 14/10/2020 15/12/2004'],
    'mixed first line' => ['Expiry Date 14/10/2020 15/12/2004', 'Expiry Date 14/10/2032'],
    'reverse years' => ['Expiry Date 14/10/2020', 'Expiry Date 14/10/2032 15/12/2004'],
    'Arabic' => ['تاريخ الانتهاء 14/10/2032', 'تاريخ الانتهاء 14/10/2020 15/12/2004'],
    'two future dates' => ['Expiry Date 14/10/2032', 'Expiry Date 14/10/2030 15/12/2004'],
    'split competing label' => ['Expiry Date 14/10/2032', 'Expiry Date', '14/10/2020', '15/12/2004'],
];
foreach ($conflictsWithNoise as $name => $lines) {
    $r = $readSplit($lines);
    $day = CivilIdDocumentRead::usableExpiry(extractorLinePayload($lines));
    check('competing expiry stays pending - ' . $name,
        $r['error'] === null && $r['ambiguous'] === true && $r['expiry'] === null
        && !CivilIdDocumentRead::confirmsSubmission($r, '2032-10-14', '290010113031', '2026-12-16')
        && $day === null
        && CivilIdDocumentRead::replacementExpiry('2028-10-14', $day, false) === null);
}

if ($failed > 0) {
    echo "{$failed} failed\n";
    exit(1);
}

echo "all passed\n";
exit(0);
