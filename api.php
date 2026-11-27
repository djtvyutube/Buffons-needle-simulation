<?php
declare(strict_types=1);

/**
 *
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

const REAL_PI_STR = '3.1415926535897932384626433832795028841971693993751058209749445923078164062862089986280348253421170679';
const REAL_PI_VAL = 3.14159265358979323846;
const THEORETICAL_P = 2.0 / REAL_PI_VAL;
const CIRCLE_ACCEPT_P = REAL_PI_VAL / 4.0;
const MAX_ITERS_PER_PASS = 512;
const TICKET_TTL_SEC = 900;
const PAGE_TOKEN_TTL_SEC = 43200;

$baseDir = __DIR__;
$configFile = $baseDir . '/config.json';
$appConfig = [
    'allow_external_gpu_contributions' => true,
    'gpu_min_submit_cooldown_sec' => 3.0,
    'gpu_min_window_throws' => 1000,
    'gpu_max_passes_per_window' => 256,
];
if (is_readable($configFile)) {
    $cfgParsed = json_decode((string) @file_get_contents($configFile), true);
    if (is_array($cfgParsed)) {
        $appConfig = array_merge($appConfig, $cfgParsed);
    }
}
define('ALLOW_EXTERNAL_GPU', (bool) $appConfig['allow_external_gpu_contributions']);
define('MIN_SUBMIT_COOLDOWN_SEC', max(1.0, (float) $appConfig['gpu_min_submit_cooldown_sec']));
define('MIN_WINDOW_THROWS', max(100, (int) $appConfig['gpu_min_window_throws']));
define('MAX_PASSES_PER_WINDOW', max(16, min(512, (int) $appConfig['gpu_max_passes_per_window'])));
$dataDir = $baseDir . '/data';
$stateFile = $dataDir . '/state.json';
$dbFile = $dataDir . '/kibrit.db';

$secureDir = '/tmp/kibritdeneyi_secure';
$queueDir = $secureDir . '/gpu_queue';
$appliedDir = $queueDir . '/applied';
$secretFile = $secureDir . '/.hmac_secret';
$rateFile = $queueDir . '/ratelimit.json';

function ensureSecureDirs(string $secureDir, string $queueDir, string $appliedDir): void
{
    foreach ([$secureDir, $queueDir, $appliedDir] as $d) {
        if (!is_dir($d)) {
            @mkdir($d, 0o770, true);
        }
        @chmod($d, 0o770);
    }
}

function jsonOut(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function getHmacSecret(string $secretFile): string
{
    if (is_readable($secretFile)) {
        $s = trim((string) @file_get_contents($secretFile));
        if (strlen($s) >= 32) {
            return $s;
        }
    }
    $newSecret = bin2hex(random_bytes(32));
    @file_put_contents($secretFile, $newSecret . "\n", LOCK_EX);
    @chmod($secretFile, 0o660);
    return $newSecret;
}

function clientIp(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function clientIpHash(string $secret): string
{
    return hash_hmac('sha256', clientIp(), $secret);
}

function enforceSameOriginAndToken(string $secret): void
{
    $ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($ct, 'application/json') === false) {
        jsonOut(['ok' => false, 'error' => 'Geçersiz içerik türü.'], 415);
    }

    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'KibritClient') {
        jsonOut(['ok' => false, 'error' => 'Yetkisiz istemci başlığı.'], 403);
    }

    $fetchSite = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($fetchSite !== '' && $fetchSite !== 'same-origin') {
        jsonOut(['ok' => false, 'error' => 'Dış kaynaklı istek reddedildi.'], 403);
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $hostOnly = preg_replace('/:\d+$/', '', $host);
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $oHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        if ($oHost === '' || ($hostOnly !== '' && $oHost !== $hostOnly)) {
            jsonOut(['ok' => false, 'error' => 'Origin doğrulaması başarısız.'], 403);
        }
    }
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($referer !== '') {
        $rHost = strtolower((string) parse_url($referer, PHP_URL_HOST));
        if ($rHost === '' || ($hostOnly !== '' && $rHost !== $hostOnly)) {
            jsonOut(['ok' => false, 'error' => 'Referer doğrulaması başarısız.'], 403);
        }
    }

    $token = trim((string) ($_SERVER['HTTP_X_KIBRIT_TOKEN'] ?? ''));
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        jsonOut(['ok' => false, 'error' => 'Eksik veya geçersiz oturum belirteci. Sayfayı yenileyin.'], 403);
    }
    [$tsStr, $nonce, $sig] = $parts;
    if (!ctype_digit($tsStr) || !preg_match('/^[a-f0-9]{24}$/', $nonce) || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
        jsonOut(['ok' => false, 'error' => 'Bozuk oturum belirteci.'], 403);
    }
    $ts = (int) $tsStr;
    $now = time();
    if ($ts > ($now + 60) || ($now - $ts) > PAGE_TOKEN_TTL_SEC) {
        jsonOut(['ok' => false, 'error' => 'Oturum belirtecinin süresi doldu. Sayfayı yenileyin.'], 403);
    }
    $expected = hash_hmac('sha256', "page|$tsStr|$nonce|" . clientIp(), $secret);
    if (!hash_equals($expected, $sig)) {
        jsonOut(['ok' => false, 'error' => 'Oturum imzası geçersiz.'], 403);
    }
}

function withRateTable(string $rateFile, callable $fn): mixed
{
    $fh = @fopen($rateFile, 'c+');
    if (!$fh) {
        return null;
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return null;
    }
    $raw = stream_get_contents($fh);
    $table = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    if (!is_array($table)) {
        $table = [];
    }
    $now = microtime(true);
    foreach ($table as $k => $val) {
        if (is_array($val) && isset($val['ts']) && is_array($val['ts'])) {
            $f = array_values(array_filter($val['ts'], static fn($t) => ($now - (float) $t) < 1200.0));
            if (empty($f)) {
                unset($table[$k]);
            } else {
                $table[$k]['ts'] = $f;
            }
        } elseif (is_array($val) && isset($val['last_at']) && ($now - (float) $val['last_at']) > 1200.0) {
            unset($table[$k]);
        }
    }

    $result = $fn($table, $now);

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($table));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($rateFile, 0o660);
    return $result;
}

function countInWindow(array $table, string $key, float $now, float $windowSec): int
{
    $list = $table[$key]['ts'] ?? [];
    $c = 0;
    foreach ($list as $t) {
        if (($now - (float) $t) < $windowSec) {
            $c++;
        }
    }
    return $c;
}

function pushEvent(array &$table, string $key, float $now): void
{
    if (!isset($table[$key]['ts']) || !is_array($table[$key]['ts'])) {
        $table[$key] = ['ts' => []];
    }
    $table[$key]['ts'][] = $now;
}

function recordStrike(string $rateFile, string $ipHash): void
{
    withRateTable($rateFile, static function (array &$table, float $now) use ($ipHash) {
        pushEvent($table, 'fail_' . $ipHash, $now);
    });
}

function enforceNotBanned(string $rateFile, string $ipHash): void
{
    $blocked = withRateTable($rateFile, static function (array &$table, float $now) use ($ipHash): bool {
        return countInWindow($table, 'fail_' . $ipHash, $now, 900.0) >= 4;
    });
    if ($blocked) {
        jsonOut(['ok' => false, 'error' => 'Too many invalid verification attempts; access restricted for 15 minutes.'], 429);
    }
}

function readJsonBody(int $maxBytes = 524288): array
{
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || $raw === '' || strlen($raw) > $maxBytes) {
        jsonOut(['ok' => false, 'error' => 'Invalid or oversized request body.'], 400);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        jsonOut(['ok' => false, 'error' => 'Invalid JSON payload.'], 400);
    }
    return $data;
}

function cleanupExpiredTickets(string $queueDir): void
{
    $now = time();
    foreach (glob($queueDir . '/ticket_*.json') ?: [] as $f) {
        if (($now - (int) @filemtime($f)) > (TICKET_TTL_SEC + 300)) {
            @unlink($f);
        }
    }
}

function countMatchingPiDigits(float $piEst): int
{
    if ($piEst <= 0.0 || !is_finite($piEst)) {
        return 0;
    }
    $estStr = number_format($piEst, 15, '.', '');
    $refStr = REAL_PI_STR;
    $len = min(strlen($estStr), strlen($refStr));
    $matched = 0;
    for ($i = 0; $i < $len; $i++) {
        if ($estStr[$i] === '.') {
            continue;
        }
        if ($estStr[$i] === $refStr[$i]) {
            $matched++;
        } else {
            break;
        }
    }
    return $matched;
}

$action = $_GET['action'] ?? 'live';

if (in_array($action, ['gpu_challenge', 'gpu_commit', 'gpu_verify_submit'], true)) {
    if (!ALLOW_EXTERNAL_GPU) {
        jsonOut([
            'ok' => false,
            'error' => 'External GPU contributions are disabled in server configuration (config.json).',
        ], 403);
    }
    ensureSecureDirs($secureDir, $queueDir, $appliedDir);
}

if ($action === 'gpu_challenge') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        jsonOut(['ok' => false, 'error' => 'Only POST is supported.'], 405);
    }
    cleanupExpiredTickets($queueDir);

    $secret = getHmacSecret($secretFile);
    enforceSameOriginAndToken($secret);
    $ipHash = clientIpHash($secret);
    enforceNotBanned($rateFile, $ipHash);

    $body = readJsonBody(4096);
    $wgCount = isset($body['wg_count']) ? (int) $body['wg_count'] : 1024;
    if ($wgCount < 64 || $wgCount > 4096) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Invalid workgroup count.'], 400);
    }

    // Cherry-picking (selective ticket abandonment) and rate protection
    $gate = withRateTable($rateFile, static function (array &$table, float $now) use ($ipHash, $queueDir): array {
        $issued10m = countInWindow($table, 'ch_' . $ipHash, $now, 600.0);
        $verified10m = countInWindow($table, 'ok_' . $ipHash, $now, 600.0);
        $abandoned = $issued10m - $verified10m;
        if ($abandoned >= 8) {
            return ['ok' => false, 'error' => 'Too many abandoned tickets (cherry-picking protection).'];
        }
        if ($issued10m >= 80) {
            return ['ok' => false, 'error' => 'Challenge rate limit exceeded. Please wait briefly.'];
        }
        // Invalidate any prior unused ticket for this IP (max 1 active ticket)
        $prevJob = $table['active_' . $ipHash]['job_id'] ?? null;
        if (is_string($prevJob) && preg_match('/^[a-f0-9]{32}$/', $prevJob)) {
            @unlink($queueDir . '/ticket_' . $prevJob . '.json');
        }
        pushEvent($table, 'ch_' . $ipHash, $now);
        return ['ok' => true];
    });
    if (is_array($gate) && empty($gate['ok'])) {
        jsonOut(['ok' => false, 'error' => (string) $gate['error']], 429);
    }

    $jobId = bin2hex(random_bytes(16));
    $seeds = array_values(unpack('V4', random_bytes(16)));
    $now = microtime(true);
    $expiresAt = $now + TICKET_TTL_SEC;

    $sigPayload = implode('|', [$jobId, $seeds[0], $seeds[1], $seeds[2], $seeds[3], $wgCount, $ipHash]);
    $sig = hash_hmac('sha256', $sigPayload, $secret);

    $ticket = [
        'job_id' => $jobId,
        'seeds' => $seeds,
        'wg_count' => $wgCount,
        'ip_hash' => $ipHash,
        'sig' => $sig,
        'issued_at' => $now,
        'expires_at' => $expiresAt,
        'stage' => 'issued',
        'used' => false,
    ];
    $tPath = $queueDir . '/ticket_' . $jobId . '.json';
    file_put_contents($tPath, json_encode($ticket), LOCK_EX);
    @chmod($tPath, 0o660);

    withRateTable($rateFile, static function (array &$table, float $now) use ($ipHash, $jobId) {
        $table['active_' . $ipHash] = ['job_id' => $jobId, 'last_at' => $now];
    });

    jsonOut([
        'ok' => true,
        'job_id' => $jobId,
        'seeds' => $seeds,
        'sig' => $sig,
        'expires_in' => TICKET_TTL_SEC,
        'min_cooldown_sec' => MIN_SUBMIT_COOLDOWN_SEC,
        'max_passes' => MAX_PASSES_PER_WINDOW,
    ]);
}

if ($action === 'gpu_commit') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        jsonOut(['ok' => false, 'error' => 'Only POST is supported.'], 405);
    }
    $secret = getHmacSecret($secretFile);
    enforceSameOriginAndToken($secret);
    $ipHash = clientIpHash($secret);
    enforceNotBanned($rateFile, $ipHash);

    $body = readJsonBody(393216);
    $jobId = (string) ($body['job_id'] ?? '');
    $sig = (string) ($body['sig'] ?? '');
    $passes = $body['passes'] ?? null;

    if (!preg_match('/^[a-f0-9]{32}$/', $jobId) || !is_array($passes) || count($passes) === 0 || count($passes) > MAX_PASSES_PER_WINDOW) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Invalid commitment payload.'], 400);
    }

    $tPath = $queueDir . '/ticket_' . $jobId . '.json';
    if (!is_readable($tPath)) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Job ticket not found or invalidated.'], 404);
    }
    $ticket = json_decode((string) file_get_contents($tPath), true);
    if (!is_array($ticket) || !empty($ticket['used']) || ($ticket['stage'] ?? '') !== 'issued') {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'This job ticket has already been used.'], 409);
    }
    if (microtime(true) > (float) $ticket['expires_at']) {
        @unlink($tPath);
        jsonOut(['ok' => false, 'error' => 'Job ticket expired.'], 410);
    }
    if (!hash_equals((string) $ticket['sig'], $sig) || !hash_equals((string) $ticket['ip_hash'], $ipHash)) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Signature or session verification failed.'], 403);
    }

    $wgCount = (int) $ticket['wg_count'];
    $totalThreads = $wgCount * 256;
    $totalThrows = 0;
    $totalHits = 0;
    $cleanPasses = [];
    $expectedPassIdx = 0;

    foreach ($passes as $p) {
        if (!is_array($p)) {
            recordStrike($rateFile, $ipHash);
            jsonOut(['ok' => false, 'error' => 'Malformed pass record.'], 400);
        }
        $pIdx = (int) ($p['pass'] ?? -1);
        $kind = (string) ($p['kind'] ?? '');
        $iters = (int) ($p['iters'] ?? -1);
        $rem = (int) ($p['remainder'] ?? 0);
        $hits = (int) ($p['hits'] ?? -1);
        $throws = (int) ($p['throws'] ?? -1);
        $wgHash = strtolower((string) ($p['wg_hash'] ?? ''));

        if (
            $pIdx !== $expectedPassIdx
            || !in_array($kind, ['fast', 'exact'], true)
            || $iters < 0 || $iters > MAX_ITERS_PER_PASS
            || $rem < 0 || $rem >= $totalThreads
            || $throws <= 0 || $hits < 0 || $hits > $throws
            || !preg_match('/^[a-f0-9]{64}$/', $wgHash)
        ) {
            recordStrike($rateFile, $ipHash);
            jsonOut(['ok' => false, 'error' => 'Pass parameters invalid or out of range.'], 400);
        }

        // Exact pass throw count consistency
        if ($kind === 'exact') {
            $expectedExactThrows = $totalThreads * $iters + $rem;
            if ($throws !== $expectedExactThrows) {
                recordStrike($rateFile, $ipHash);
                jsonOut(['ok' => false, 'error' => 'Exact pass throw count mismatch.'], 422);
            }
        } else {
            if ($iters <= 0 || $rem !== 0) {
                recordStrike($rateFile, $ipHash);
                jsonOut(['ok' => false, 'error' => 'Invalid fast-pass parameter.'], 400);
            }
            $candidates = (float) $totalThreads * (float) $iters * 4.0;
            $expThrows = $candidates * CIRCLE_ACCEPT_P;
            $stdAcc = sqrt($candidates * CIRCLE_ACCEPT_P * (1.0 - CIRCLE_ACCEPT_P));
            if (abs($throws - $expThrows) > 5.5 * $stdAcc) {
                recordStrike($rateFile, $ipHash);
                jsonOut(['ok' => false, 'error' => 'Unit-disk acceptance ratio rejected due to statistical anomaly.'], 422);
            }
        }

        if ($throws >= 20000) {
            $zPass = ($hits - $throws * THEORETICAL_P) / sqrt($throws * THEORETICAL_P * (1.0 - THEORETICAL_P));
            if (abs($zPass) > 5.0) {
                recordStrike($rateFile, $ipHash);
                jsonOut(['ok' => false, 'error' => 'Pass failed statistical consistency check.'], 422);
            }
        }

        $totalThrows += $throws;
        $totalHits += $hits;
        $cleanPasses[] = [
            'pass' => $pIdx,
            'kind' => $kind,
            'iters' => $iters,
            'remainder' => $rem,
            'hits' => $hits,
            'throws' => $throws,
            'wg_hash' => $wgHash,
        ];
        $expectedPassIdx++;
    }

    if ($totalThrows < MIN_WINDOW_THROWS) {
        jsonOut(['ok' => false, 'error' => 'At least 1,000 throws are required for server contribution.'], 400);
    }

    if ($totalThrows >= 20000) {
        $zTotal = ($totalHits - $totalThrows * THEORETICAL_P) / sqrt($totalThrows * THEORETICAL_P * (1.0 - THEORETICAL_P));
        if (abs($zTotal) > 4.5) {
            recordStrike($rateFile, $ipHash);
            jsonOut(['ok' => false, 'error' => 'Window total failed statistical consistency check.'], 422);
        }
    }

    $elapsed = max(0.05, microtime(true) - (float) $ticket['issued_at']);
    if (($totalThrows / $elapsed) > 250000000000.0) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Non-physical compute throughput detected.'], 422);
    }

    // Scaled random spot-audit selection
    $passCount = count($cleanPasses);
    $auditPassTarget = $passCount === 1 ? 1 : ($passCount <= 12 ? 2 : ($passCount <= 64 ? 3 : 4));
    $pool = range(0, $passCount - 1);
    $chosenPassIndices = [];
    for ($i = 0; $i < $auditPassTarget && !empty($pool); $i++) {
        $pickPos = random_int(0, count($pool) - 1);
        $chosenPassIndices[] = $pool[$pickPos];
        array_splice($pool, $pickPos, 1);
    }

    $audits = [];
    foreach ($chosenPassIndices as $pIdx) {
        $pIters = (int) $cleanPasses[$pIdx]['iters'];
        $wgsPerPass = $passCount === 1 ? 3 : ($pIters > 256 ? 1 : 2);
        $wgIds = [];
        while (count($wgIds) < $wgsPerPass) {
            $cand = random_int(0, $wgCount - 1);
            if (!in_array($cand, $wgIds, true)) {
                $wgIds[] = $cand;
            }
        }
        $audits[] = ['pass' => $pIdx, 'wg_ids' => $wgIds];
    }

    $ticket['stage'] = 'committed';
    $ticket['passes'] = $cleanPasses;
    $ticket['total_throws'] = $totalThrows;
    $ticket['total_hits'] = $totalHits;
    $ticket['audits'] = $audits;
    file_put_contents($tPath, json_encode($ticket), LOCK_EX);

    jsonOut(['ok' => true, 'job_id' => $jobId, 'audits' => $audits]);
}

if ($action === 'gpu_verify_submit') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        jsonOut(['ok' => false, 'error' => 'Only POST is supported.'], 405);
    }
    $secret = getHmacSecret($secretFile);
    enforceSameOriginAndToken($secret);
    $ipHash = clientIpHash($secret);
    enforceNotBanned($rateFile, $ipHash);

    // Server-side minimum submission cooldown
    $coolCheck = withRateTable($rateFile, static function (array &$table, float $now) use ($ipHash): array {
        $lastSub = (float) ($table['last_sub_' . $ipHash]['last_at'] ?? 0.0);
        $wait = MIN_SUBMIT_COOLDOWN_SEC - ($now - $lastSub);
        if ($lastSub > 0.0 && $wait > 0.0) {
            return ['ok' => false, 'wait' => round($wait, 2)];
        }
        if (countInWindow($table, 'ok_' . $ipHash, $now, 600.0) >= 65) {
            return ['ok' => false, 'limit' => true];
        }
        return ['ok' => true];
    });
    if (is_array($coolCheck) && empty($coolCheck['ok'])) {
        if (!empty($coolCheck['limit'])) {
            jsonOut(['ok' => false, 'error' => '10-minute verified submission quota reached.'], 429);
        }
        jsonOut([
            'ok' => false,
            'retry_after' => $coolCheck['wait'] ?? MIN_SUBMIT_COOLDOWN_SEC,
            'error' => sprintf('Please wait at least %.0f seconds between submissions.', MIN_SUBMIT_COOLDOWN_SEC),
        ], 429);
    }

    $body = readJsonBody(393216);
    $jobId = (string) ($body['job_id'] ?? '');
    $sig = (string) ($body['sig'] ?? '');
    $reveals = $body['reveals'] ?? null;

    if (!preg_match('/^[a-f0-9]{32}$/', $jobId) || !is_array($reveals)) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Missing verification data.'], 400);
    }

    $tPath = $queueDir . '/ticket_' . $jobId . '.json';
    if (!is_readable($tPath)) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Job ticket not found.'], 404);
    }

    $fh = fopen($tPath, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) {
        jsonOut(['ok' => false, 'error' => 'Bilet kilitlenemedi.'], 500);
    }
    $ticket = json_decode((string) stream_get_contents($fh), true);
    if (!is_array($ticket) || !empty($ticket['used']) || ($ticket['stage'] ?? '') !== 'committed') {
        flock($fh, LOCK_UN);
        fclose($fh);
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'This job ticket was already used or not committed.'], 409);
    }
    if (!hash_equals((string) $ticket['sig'], $sig) || !hash_equals((string) $ticket['ip_hash'], $ipHash)) {
        flock($fh, LOCK_UN);
        fclose($fh);
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => 'Signature verification failed.'], 403);
    }

    $ticket['used'] = true;
    $ticket['stage'] = 'verifying';
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($ticket));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    $wgCount = (int) $ticket['wg_count'];
    $passes = $ticket['passes'];
    $audits = $ticket['audits'];
    $verifyChecks = [];

    foreach ($audits as $aud) {
        $pIdx = (int) $aud['pass'];
        $pMeta = $passes[$pIdx] ?? null;
        $wgData = $reveals[(string) $pIdx] ?? null;

        if (!$pMeta || !is_array($wgData) || count($wgData) !== ($wgCount * 2)) {
            @unlink($tPath);
            recordStrike($rateFile, $ipHash);
            jsonOut(['ok' => false, 'error' => 'Audited pass workgroup array missing or invalid.'], 400);
        }

        $bin = '';
        $sumHits = 0;
        $sumThrows = 0;
        for ($i = 0; $i < $wgCount; $i++) {
            $h = (int) $wgData[$i * 2];
            $t = (int) $wgData[$i * 2 + 1];
            if ($h < 0 || $t < 0 || $h > $t) {
                @unlink($tPath);
                recordStrike($rateFile, $ipHash);
                jsonOut(['ok' => false, 'error' => 'Invalid workgroup counter value.'], 400);
            }
            $sumHits += $h;
            $sumThrows += $t;
            $bin .= pack('VV', $h, $t);
        }

        if (!hash_equals((string) $pMeta['wg_hash'], hash('sha256', $bin))) {
            @unlink($tPath);
            recordStrike($rateFile, $ipHash);
            jsonOut(['ok' => false, 'error' => 'SHA-256 workgroup commitment verification failed.'], 403);
        }
        if ($sumHits !== (int) $pMeta['hits'] || $sumThrows !== (int) $pMeta['throws']) {
            @unlink($tPath);
            recordStrike($rateFile, $ipHash);
            jsonOut(['ok' => false, 'error' => 'Workgroup sum does not match pass total.'], 403);
        }

        foreach ($aud['wg_ids'] as $wgId) {
            $wgId = (int) $wgId;
            $verifyChecks[] = [
                'pass' => $pIdx,
                'kind' => $pMeta['kind'],
                'iters' => (int) $pMeta['iters'],
                'remainder' => (int) $pMeta['remainder'],
                'wg_id' => $wgId,
                'wg_size' => 256,
                'claimed_hits' => (int) $wgData[$wgId * 2],
                'claimed_throws' => (int) $wgData[$wgId * 2 + 1],
            ];
        }
    }

    $totalThrows = (int) $ticket['total_throws'];
    $totalHits = (int) $ticket['total_hits'];
    $pendingSig = hash_hmac(
        'sha256',
        "pending|$jobId|$totalThrows|$totalHits|" . count($verifyChecks),
        $secret
    );
    $pendingPacket = [
        'job_id' => $jobId,
        'throws' => $totalThrows,
        'hits' => $totalHits,
        'master_seeds' => $ticket['seeds'],
        'checks' => $verifyChecks,
        'created_at' => microtime(true),
        'pending_sig' => $pendingSig,
    ];

    $tmpPending = $queueDir . '/.tmp_pending_' . $jobId . '.json';
    $finalPending = $queueDir . '/pending_' . $jobId . '.json';
    $resultPath = $queueDir . '/result_' . $jobId . '.json';

    file_put_contents($tmpPending, json_encode($pendingPacket), LOCK_EX);
    @chmod($tmpPending, 0o660);
    rename($tmpPending, $finalPending);
    @unlink($tPath);

    $deadline = microtime(true) + 4.5;
    $vRes = null;
    while (microtime(true) < $deadline) {
        if (is_readable($resultPath)) {
            $rawRes = @file_get_contents($resultPath);
            if (is_string($rawRes) && $rawRes !== '') {
                $parsedRes = json_decode($rawRes, true);
                if (is_array($parsedRes)) {
                    $vRes = $parsedRes;
                    @unlink($resultPath);
                    break;
                }
            }
        }
        usleep(40000);
    }

    if ($vRes === null) {
        @unlink($finalPending);
        jsonOut(['ok' => false, 'error' => 'Server verification timed out.'], 504);
    }
    if (empty($vRes['ok'])) {
        recordStrike($rateFile, $ipHash);
        jsonOut(['ok' => false, 'error' => (string) ($vRes['error'] ?? 'Cryptographic verification failed.')], 403);
    }

    // Record verified submission timestamp (cooldown & cherry-picking accounting)
    withRateTable($rateFile, static function (array &$table, float $now) use ($ipHash) {
        pushEvent($table, 'ok_' . $ipHash, $now);
        $table['last_sub_' . $ipHash] = ['last_at' => $now];
        unset($table['active_' . $ipHash]);
    });

    $auditedCount = (int) ($vRes['audited_workgroups'] ?? count($verifyChecks));
    jsonOut([
        'ok' => true,
        'accepted' => true,
        'throws_added' => $totalThrows,
        'hits_added' => $totalHits,
        'audited_workgroups' => $auditedCount,
        'message' => sprintf(
            'Verified (%d workgroups bit-verified): +%s throws added to the live experiment.',
            $auditedCount,
            number_format($totalThrows, 0, ',', '.')
        ),
    ]);
}

if ($action === 'history_db') {
    if (!is_readable($dbFile) || !class_exists('SQLite3')) {
        jsonOut(['ok' => false, 'error' => 'Database is not ready yet.']);
    }
    try {
        $db = new SQLite3($dbFile, SQLITE3_OPEN_READONLY);
        $db->busyTimeout(1500);
        $limit = isset($_GET['limit']) ? max(10, min(1000, (int) $_GET['limit'])) : 300;
        $res = $db->query('SELECT n, k, pi, ts FROM history ORDER BY id DESC LIMIT ' . $limit);
        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = [
                'n' => (int) $row['n'],
                'k' => (int) $row['k'],
                'pi' => (float) $row['pi'],
                't' => (float) $row['ts'],
            ];
        }
        $db->close();
        jsonOut(['ok' => true, 'history' => array_reverse($rows)]);
    } catch (Throwable $e) {
        jsonOut(['ok' => false, 'error' => 'Failed to read history.'], 500);
    }
}

if (!is_readable($stateFile)) {
    jsonOut([
        'ok' => false,
        'alive' => false,
        'message' => 'Simulation engine has not been started yet.',
        'server_time' => microtime(true),
        'real_pi' => REAL_PI_VAL,
        'real_pi_str' => REAL_PI_STR,
    ]);
}

$raw = @file_get_contents($stateFile);
if ($raw === false || $raw === '') {
    jsonOut(['ok' => false, 'alive' => false, 'message' => 'Failed to read state file.']);
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    jsonOut(['ok' => false, 'alive' => false, 'message' => 'State data is invalid.']);
}

$now = microtime(true);
$updatedAt = (float) ($data['engine']['updated_at'] ?? 0.0);
$ageSec = max(0.0, $now - $updatedAt);
$engineStatus = (string) ($data['engine']['status'] ?? 'stopped');
$isAlive = ($engineStatus === 'running') && ($ageSec < 5.0);

$piEst = (float) ($data['stats']['pi_estimate'] ?? 0.0);
$totalThrows = (int) ($data['stats']['total_throws'] ?? 0);
$crossingHits = (int) ($data['stats']['crossing_hits'] ?? 0);

$stdError = $totalThrows > 0
    ? REAL_PI_VAL * sqrt((REAL_PI_VAL - 2.0) / (2.0 * $totalThrows))
    : 0.0;

$sinceStickId = isset($_GET['since_stick']) ? (int) $_GET['since_stick'] : 0;
$recentSticks = $data['recent_sticks'] ?? [];
if ($sinceStickId > 0 && is_array($recentSticks)) {
    $filtered = [];
    foreach ($recentSticks as $st) {
        if (((int) ($st['id'] ?? 0)) > $sinceStickId) {
            $filtered[] = $st;
        }
    }
    $recentSticks = $filtered;
}

jsonOut([
    'ok' => true,
    'alive' => $isAlive,
    'allow_external_gpu' => ALLOW_EXTERNAL_GPU,
    'heartbeat_age_ms' => (int) round($ageSec * 1000),
    'server_time' => round($now, 3),
    'real_pi' => REAL_PI_VAL,
    'real_pi_str' => REAL_PI_STR,
    'theoretical_hit_ratio' => THEORETICAL_P,
    'seq' => (int) ($data['seq'] ?? 0),
    'engine' => $data['engine'] ?? [],
    'board' => $data['board'] ?? [
        'width' => 10.0,
        'height' => 6.0,
        'line_spacing' => 1.0,
        'stick_length' => 1.0,
        'lines' => [1, 2, 3, 4, 5],
    ],
    'stats' => array_merge($data['stats'] ?? [], [
        'matching_digits' => countMatchingPiDigits($piEst),
        'theoretical_std_error' => $stdError,
        'numerator_2n' => 2 * $totalThrows,
        'denominator_k' => $crossingHits,
    ]),
    'diagnostics' => $data['diagnostics'] ?? null,
    'recent_sticks' => $recentSticks,
    'history' => $data['history'] ?? [],
    'milestones' => $data['milestones'] ?? [],
]);
