<?php
declare(strict_types=1);

const LINE = '0772660208';
const APPROVAL_PAGE_SIZE = 15;
const RECORD_PAGE_SIZE = 1000;
const RECORD_DIR = 'ivr2:/1/Record';
const ANSWERS_TAB = 7;
const ANSWERS_DIR = 'ivr2:/5';

final class ApiError extends RuntimeException
{
}

function jsonResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function linePassword(): string
{
    $configured = getenv('SHABBAT_YEMOT_PASSWORD_B64');
    if ($configured !== false) {
        $password = base64_decode($configured, true);
        if (!is_string($password) || $password === '') {
            throw new ApiError('פרטי החיבור לקו אינם מוגדרים.', 503);
        }
        return $password;
    }

    $contents = @file_get_contents('/etc/app-secrets/projects.json');
    if ($contents === false) {
        throw new ApiError('הגדרות החיבור אינן זמינות.', 503);
    }
    $pending = [json_decode($contents, true, 512, JSON_THROW_ON_ERROR)];
    $matches = [];
    while ($pending) {
        $item = array_pop($pending);
        if (!is_array($item)) {
            continue;
        }
        if (($item['user'] ?? null) === LINE && is_string($item['pass'] ?? null) && $item['pass'] !== '') {
            $matches[] = $item['pass'];
        }
        foreach ($item as $value) {
            if (is_array($value)) {
                $pending[] = $value;
            }
        }
    }
    if (count($matches) !== 1) {
        throw new ApiError('פרטי החיבור לקו אינם מוגדרים.', 503);
    }
    return $matches[0];
}

final class Yemot
{
    public function __construct(private readonly string $password)
    {
    }

    private function request(string $method, array $parameters): CurlHandle
    {
        $handle = curl_init('https://www.call2all.co.il/ym/api/' . $method);
        curl_setopt_array($handle, [
            CURLOPT_POSTFIELDS => json_encode(['token' => LINE . ':' . $this->password] + $parameters, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
        ]);
        return $handle;
    }

    private function response(CurlHandle $handle, string|false $content): string
    {
        if (!is_string($content) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new ApiError('התקשורת עם ימות המשיח נכשלה.', 502);
        }
        return $content;
    }

    private function result(string $response): array
    {
        $result = json_decode($response, true);
        if (($result['responseStatus'] ?? null) !== 'OK') {
            throw new ApiError('ימות המשיח לא החזירה את המידע המבוקש.', 502);
        }
        return $result;
    }

    public function files(string $path, int $offset, int $limit): array
    {
        $handle = $this->request('GetIVR2Dir', [
            'path' => $path, 'filesFrom' => $offset, 'filesLimit' => $limit,
            'orderBy' => 'mtime', 'orderDir' => 'desc',
        ]);
        $result = $this->result($this->response($handle, curl_exec($handle)));
        return $result['files'] ?? [];
    }

    public function fileCount(string $path): int
    {
        $handle = $this->request('GetIVR2DirStats', ['path' => $path]);
        $result = $this->result($this->response($handle, curl_exec($handle)));
        if (!is_int($result['filesCount'] ?? null)) {
            throw new ApiError('ספירת האישורים נכשלה.', 502);
        }
        return $result['filesCount'];
    }

    public function reports(string $directory, array $names): array
    {
        $batch = curl_multi_init();
        curl_multi_setopt($batch, CURLMOPT_MAX_HOST_CONNECTIONS, 5);
        $handles = [];
        try {
            foreach ($names as $name) {
                $handle = $this->request('GetTextFile', ['path' => $directory . '/' . $name]);
                curl_multi_add_handle($batch, $handle);
                $handles[$name] = $handle;
            }
            do {
                $status = curl_multi_exec($batch, $running);
                if ($status !== CURLM_OK) {
                    throw new ApiError('טעינת קובצי האישורים נכשלה.', 502);
                }
                if ($running) {
                    curl_multi_select($batch, 1.0);
                }
            } while ($running);

            $reports = [];
            foreach ($handles as $name => $handle) {
                $response = $this->response($handle, curl_multi_getcontent($handle) ?? false);
                $reports[$name] = $this->result($response)['contents'] ?? '';
            }
            return $reports;
        } finally {
            foreach ($handles as $handle) {
                curl_multi_remove_handle($batch, $handle);
            }
            curl_multi_close($batch);
        }
    }

    public function audio(string $directory, string $name): string
    {
        $handle = $this->request('DownloadFile', ['path' => $directory . '/' . $name]);
        $content = $this->response($handle, curl_exec($handle));
        if (!str_starts_with($content, 'RIFF') || substr($content, 8, 4) !== 'WAVE') {
            throw new ApiError('קובץ השמע לא הוחזר בפורמט תקין.', 502);
        }
        return $content;
    }

    public function rowReference(string $name, int $tab): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = hash_hmac('sha256', 'shabbat-approval-reference', $this->password, true);
        return sodium_bin2base64($nonce . sodium_crypto_secretbox("$tab/$name", $nonce, $key), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function rowName(string $reference, int $tab): string
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{55,200}\z/D', $reference)) {
            throw new ApiError('האישור שנבחר אינו תקין.', 400);
        }
        try {
            $sealed = sodium_base642bin($reference, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            throw new ApiError('האישור שנבחר אינו תקין.', 400);
        }
        $key = hash_hmac('sha256', 'shabbat-approval-reference', $this->password, true);
        $nonce = substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $opened = sodium_crypto_secretbox_open(substr($sealed, strlen($nonce)), $nonce, $key);
        if ($opened === false || !str_starts_with($opened, "$tab/")) {
            throw new ApiError('האישור שנבחר אינו תקין.', 400);
        }
        $name = substr($opened, strlen("$tab/"));
        if (!($tab === ANSWERS_TAB ? isAnswerName($name) : isApprovalName($name))) {
            throw new ApiError('האישור שנבחר אינו תקין.', 400);
        }
        return $name;
    }
}

function isApprovalName(string $name): bool
{
    return (bool) preg_match('/\AApprovalOk\.A-\d+-\d+\.ymgr\z/i', $name);
}

function isAnswerName(string $name): bool
{
    return (bool) preg_match('/\A\d+[.]wav\z/i', $name);
}

function reportFields(string $text): array
{
    $fields = [];
    foreach (explode('%', trim(preg_replace('/\A\xEF\xBB\xBF/', '', $text))) as $pair) {
        $parts = explode('#', $pair, 2);
        if (count($parts) === 2) {
            $fields[$parts[0]] = trim($parts[1]);
        }
    }
    return $fields;
}

function reportDetails(array $fields): array
{
    return [
        'phone' => preg_match('/\A\+?\d{5,16}\z/', $fields['Phone'] ?? '') ? $fields['Phone'] : null,
        'identity' => ($fields['IdType'] ?? '') === 'teudat_zehut' && preg_match('/\A\d{9}\z/', $fields['EnterId'] ?? '') ? $fields['EnterId'] : null,
        'date' => preg_match('~\A\d{2}/\d{2}/\d{4}\z~', $fields['Date'] ?? '') ? $fields['Date'] : null,
        'time' => preg_match('/\A\d{2}:\d{2}(?::\d{2})?\z/', $fields['Time'] ?? '') ? $fields['Time'] : null,
    ];
}

function parseApproval(string $text, int $tab): ?array
{
    $fields = reportFields($text);
    $recordedFolder = trim($fields['Folder'] ?? '', '/');
    if (($fields['Status'] ?? '') !== 'OK' || !in_array($recordedFolder, ["3/1/$tab", "1/1/$tab"], true)) {
        return null;
    }
    return reportDetails($fields);
}

function pagePosition(int $count): int
{
    $offset = filter_var($_GET['offset'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $before = filter_var($_GET['before'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($offset === false || $before === false) {
        throw new ApiError('מיקום העמוד אינו תקין.', 400);
    }
    return $before > 0 ? max(0, $count - $before) : min($count, $offset);
}

function pagedRows(array $items, int $total, int $offset, int $pageCount): array
{
    $next = $offset + $pageCount;
    $more = $pageCount > 0 && $next < $total;
    return ['items' => $items, 'nextOffset' => $more ? $next : null, 'nextBefore' => $more ? $total - $next : null];
}

function approvalRows(Yemot $client, string $directory, int $tab): array
{
    $total = $client->fileCount($directory);
    $offset = pagePosition($total);
    $page = $offset < $total ? $client->files($directory, $offset, min(APPROVAL_PAGE_SIZE, $total - $offset)) : [];
    $numbers = [];
    foreach ($page as $index => $file) {
        if (isApprovalName($file['name'])) {
            $numbers[$file['name']] = $total - $offset - $index;
        }
    }
    $items = [];
    foreach ($client->reports($directory, array_keys($numbers)) as $name => $raw) {
        $item = parseApproval($raw, $tab);
        if ($item !== null) {
            $items[] = $item + ['number' => $numbers[$name], 'id' => $client->rowReference($name, $tab)];
        }
    }
    return pagedRows($items, $total, $offset, count($page));
}

function answerLog(string $text): array
{
    $identities = [];
    foreach (preg_split('/\R/', $text) as $line) {
        $fields = reportFields($line);
        $number = $fields['FileNumber'] ?? '';
        if (trim($fields['Folder'] ?? '', '/') === '5' && trim($fields['FolderMove'] ?? '5', '/') === '5'
            && ctype_digit($number)) {
            $identities[ltrim($number, '0')] = reportDetails($fields);
        }
    }
    return $identities;
}

function answerDirectory(Yemot $client): array
{
    $recordings = [];
    $logName = null;
    for ($offset = 0; ; $offset += count($page)) {
        $page = $client->files(ANSWERS_DIR, $offset, RECORD_PAGE_SIZE);
        foreach ($page as $file) {
            $name = $file['name'];
            if (($file['fileType'] ?? '') === 'AUDIO' && isAnswerName($name)) {
                $recordings[$name] = $file;
            } elseif (strcasecmp($name, 'record_log.ymgr') === 0) {
                $logName = $name;
            }
        }
        if (count($page) < RECORD_PAGE_SIZE) {
            break;
        }
    }
    return [$recordings, $logName];
}

function answerDetails(array $file, array $identities): array
{
    $number = ltrim(pathinfo($file['name'], PATHINFO_FILENAME), '0');
    $parts = preg_split('/\s+/', trim(($file['date'] ?? '') ?: ($file['mtime'] ?? '')), 2);
    $metadata = reportDetails(['Phone' => $file['phone'] ?? '', 'Date' => $parts[0], 'Time' => $parts[1] ?? '']);
    return array_filter($identities[$number] ?? [], static fn ($value) => $value !== null) + $metadata;
}

function answerRows(Yemot $client): array
{
    [$recordings, $logName] = answerDirectory($client);
    $total = count($recordings);
    $offset = pagePosition($total);
    $page = array_slice(array_values($recordings), $offset, APPROVAL_PAGE_SIZE);
    $identities = $page && $logName !== null ? answerLog($client->reports(ANSWERS_DIR, [$logName])[$logName]) : [];
    $items = [];
    foreach ($page as $index => $file) {
        $items[] = answerDetails($file, $identities) + [
            'number' => $total - $offset - $index, 'id' => $client->rowReference($file['name'], ANSWERS_TAB),
        ];
    }
    return pagedRows($items, $total, $offset, count($page));
}

function normalizedPhone(?string $phone): string
{
    return preg_replace('/\A(?:\+972|00972|972)(?=[1-9]\d{7,8}\z)/', '0', $phone ?? '');
}

function findRecording(callable $listFiles, ?string $identity, ?string $phone): string
{
    $phone = normalizedPhone($phone);
    $phoneMatches = [];
    if ($identity === null && $phone === '') {
        throw new ApiError('אין באישור פרטי זיהוי לחיפוש הקלטה.', 404);
    }
    for ($offset = 0; ; $offset += count($page)) {
        $page = $listFiles(RECORD_DIR, $offset, RECORD_PAGE_SIZE);
        foreach ($page as $entry) {
            $name = $entry['name'] ?? '';
            if (!preg_match('/\AOK-[^\x00-\x1f\/\\\\]+\.wav\z/i', $name)) {
                continue;
            }
            preg_match('/-EnterIDType-teudat_zehut-EnterID-(\d{9})(?=-|\.wav$)/i', $name, $idMatch);
            $recordIdentity = $idMatch[1] ?? null;
            if ($identity !== null && $recordIdentity === $identity) {
                return $name;
            }
            preg_match('/-Phone-(\+?\d+)-Date-/i', $name, $phoneMatch);
            if ($phone !== '' && normalizedPhone($phoneMatch[1] ?? null) === $phone) {
                $phoneMatches[$name] = $recordIdentity;
            }
        }
        if (count($page) < RECORD_PAGE_SIZE) {
            break;
        }
    }

    if (!$phoneMatches) {
        throw new ApiError('לא נמצאה הקלטה תואמת.', 404);
    }
    $recordIds = array_unique(array_values($phoneMatches));
    if (count($recordIds) > 1 || ($recordIds[0] === null && count($phoneMatches) > 1)
        || ($identity !== null && $recordIds[0] !== null && $identity !== $recordIds[0])) {
        throw new ApiError('מספר הטלפון אינו מזהה הקלטה חד־משמעית.', 409);
    }
    return array_key_first($phoneMatches);
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

try {
    $localPreview = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$localPreview) {
        $hash = getenv('SHABBAT_ACCESS_SHA256');
        $accessKey = $_SERVER['HTTP_X_SHABBAT_ACCESS'] ?? '';
        if ($hash === false || !preg_match('/\A[A-Za-z0-9_-]{43}\z/', $accessKey)
            || !hash_equals($hash, hash('sha256', $accessKey))) {
            throw new ApiError('כדי לטעון את האישורים, יש לפתוח את קישור הגישה הפרטי.', 401);
        }
    }
    $action = $_GET['action'] ?? '';
    $tab = filter_var($_GET['tab'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => ANSWERS_TAB]]);
    if ($tab === false || !in_array($action, ['approvals', 'recordings', 'audio'], true)
        || ($action !== 'audio' && ($action === 'recordings') !== ($tab === ANSWERS_TAB))) {
        throw new ApiError('הבקשה אינה תקינה.', 400);
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method !== ($action === 'audio' ? 'POST' : 'GET')) {
        throw new ApiError('סוג הבקשה אינו נתמך.', 405);
    }

    $client = new Yemot(linePassword());
    if ($action === 'recordings') {
        jsonResponse(answerRows($client));
        exit;
    }

    $directory = "ivr2:/3/1/$tab/ApprovalOk";
    if ($action === 'approvals') {
        jsonResponse(approvalRows($client, $directory, $tab));
        exit;
    }

    $input = json_decode(file_get_contents('php://input', false, null, 0, 1024), true);
    $name = $client->rowName(is_string($input['id'] ?? null) ? $input['id'] : '', $tab);
    $kind = $input['kind'] ?? ($tab === ANSWERS_TAB ? 'recording' : 'personal');
    if ($kind !== 'personal' && ($kind !== 'recording' || $tab !== ANSWERS_TAB)) {
        throw new ApiError('סוג ההקלטה אינו תקין.', 400);
    }
    if ($tab === ANSWERS_TAB) {
        if ($kind === 'recording') {
            $audio = $client->audio(ANSWERS_DIR, $name);
        } else {
            [$recordings, $logName] = answerDirectory($client);
            if (!isset($recordings[$name])) {
                throw new ApiError('הקלטת התשובה אינה זמינה.', 404);
            }
            $identities = $logName !== null ? answerLog($client->reports(ANSWERS_DIR, [$logName])[$logName]) : [];
            $item = answerDetails($recordings[$name], $identities);
            $audio = $client->audio(RECORD_DIR, findRecording($client->files(...), $item['identity'], $item['phone']));
        }
    } else {
        $item = parseApproval($client->reports($directory, [$name])[$name], $tab);
        if ($item === null) {
            throw new ApiError('האישור המבוקש אינו זמין.', 404);
        }
        $audio = $client->audio(RECORD_DIR, findRecording($client->files(...), $item['identity'], $item['phone']));
    }
    header('Content-Type: audio/wav');
    header('Content-Length: ' . strlen($audio));
    echo $audio;
} catch (ApiError $error) {
    jsonResponse(['error' => $error->getMessage()], $error->getCode());
} catch (Throwable) {
    jsonResponse(['error' => 'אירעה שגיאה בטעינת נתוני הקו.'], 500);
}
