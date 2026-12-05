<?php
declare(strict_types=1);

require __DIR__ . '/../api.php';

function expectSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', received ' . var_export($actual, true));
    }
}

function expectStatus(int $status, callable $action): void
{
    try {
        $action();
    } catch (ApiError $error) {
        expectSame($status, $error->getCode());
        return;
    }
    throw new RuntimeException("Expected API error $status");
}

function fixtureFiles(array $names): callable
{
    return static function (string $path, int $offset, int $limit) use ($names): array {
        expectSame(RECORD_DIR, $path);
        return array_map(static fn ($name) => ['name' => $name], array_slice($names, $offset, $limit));
    };
}

$report = 'Folder#3/1/2%Phone#0500000000%IdType#teudat_zehut%EnterId#012345678%Date#05/12/2026%Time#13:00:05'
    . '%EnteringData#P050%Log#Approval%ApprovalNo#1234';
$details = ['phone' => '0500000000', 'identity' => '012345678', 'date' => '05/12/2026', 'time' => '13:00:05'];
$attempt = str_replace('Log#Approval%ApprovalNo#1234', 'Log#1', $report);
$older = str_replace('05/12/2026', '04/12/2026', $report);
$later = str_replace(['3/1/2', '05/12/2026'], ['1/1/2', '01/01/2027'], $report);
$log = approvalLog("\xEF\xBB\xBF$report\r\n$older\r\n$attempt\r\n$later\n", 2);
expectSame([
    $details + ['reference' => 'log-' . hash('sha256', $report)],
    array_replace($details, ['date' => '01/01/2027', 'reference' => 'log-' . hash('sha256', $later)]),
], $log);
expectSame([], approvalLog(str_replace('05/12/2026', '31/12/2025', $report), 2));
expectSame([], approvalLog(str_replace('05/12/2026', '32/12/2026', $report), 2));
expectSame([], approvalLog(str_replace('05/12/2026', '', $report), 2));
expectSame([], approvalLog($report, 5));
expectSame([], approvalLog(str_replace('ApprovalNo#1234', 'ApprovalNo#', $report), 2));
expectSame(null, approvalLog(str_replace('teudat_zehut', 'phone', $report), 2)[0]['identity']);

$logs = answerLog("\xEF\xBB\xBFFolder#5%FolderMove#5%FileNumber#007%" . substr($older, strpos($older, 'Phone#'))
    . "\r\nFolder#8/3%FolderMove#5%FileNumber#007%Phone#0501111111");
expectSame(array_replace($details, ['date' => '04/12/2026']),
    answerDetails(['name' => '007.wav', 'mtime' => '04/12/2026 13:01'], $logs));
expectSame(['phone' => '0500000001', 'identity' => null, 'date' => '05/12/2026', 'time' => '10:00'],
    answerDetails(['name' => '008.wav', 'phone' => '0500000001', 'mtime' => '05/12/2026 10:00'], $logs));

expectSame(['items' => [], 'nextOffset' => 15, 'nextBefore' => 985], pagedRows([], 1000, 0, 15));
expectSame(['items' => [['number' => 1]], 'nextOffset' => null, 'nextBefore' => null], pagedRows([['number' => 1]], 1000, 999, 1));
$_GET = ['offset' => '15', 'before' => '985'];
expectSame(17, pagePosition(1002));
$_GET = ['offset' => '-1'];
expectStatus(400, static fn () => pagePosition(1000));

$client = new Yemot('synthetic-test-value');
$answer = $client->rowReference('007.wav', ANSWERS_TAB);
expectSame('007.wav', $client->rowName($answer, ANSWERS_TAB));
expectStatus(400, static fn () => $client->rowName($answer, 2));
$approval = $client->rowReference($log[1]['reference'], 2);
expectSame($log[1]['reference'], $client->rowName($approval, 2));
expectStatus(400, static fn () => $client->rowName($approval, 1));
expectStatus(400, static fn () => $client->rowName($approval, ANSWERS_TAB));

$phoneOnly = 'OK-Phone-0500000000-Date-2026-12-04.wav';
$identityMatch = 'OK-Phone-0500000099-Date-2026-12-03-EnterIDType-teudat_zehut-EnterID-012345678.wav';
$differentIdentity = 'OK-Phone-0500000000-Date-2026-12-03-EnterIDType-teudat_zehut-EnterID-012345679.wav';
expectSame($phoneOnly, findRecording(fixtureFiles([$phoneOnly]), null, '+972500000000'));
expectSame($phoneOnly, findRecording(fixtureFiles([$phoneOnly]), '012345678', '0500000000'));
expectSame($identityMatch, findRecording(fixtureFiles(array_merge([$differentIdentity],
    array_fill(0, RECORD_PAGE_SIZE - 1, 'Temp-unused.wav'), [$identityMatch])), '012345678', '0500000000'));
expectStatus(409, static fn () => findRecording(fixtureFiles([$phoneOnly, $differentIdentity]), null, '0500000000'));
expectStatus(409, static fn () => findRecording(fixtureFiles([$differentIdentity]), '012345678', '0500000000'));
expectStatus(404, static fn () => findRecording(fixtureFiles(['Temp-Phone-0500000000-Date-2026-12-04.wav']), null, '0500000000'));

echo "PHP API tests passed.\n";
