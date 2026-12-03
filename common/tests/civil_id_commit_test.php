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

if ($failed > 0) {
    echo "{$failed} failed\n";
    exit(1);
}

echo "all passed\n";
exit(0);
