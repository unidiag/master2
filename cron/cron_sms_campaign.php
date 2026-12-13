<?php

declare(strict_types=1);

// touch /tmp/master2_smarttv_sms_campaign.enabled --- включить рассылку
// php cron/cron_sms_campaign.php stats            --- выключить рассылку

/**
 * SmartTV SMS campaign for Master2.
 * Commands: prepare | stats | dry-run | tick
 * The tick command sends at most one SMS and is normally launched by cron1sec.php.
 * An explicit enable flag is required for actual sending.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';
require_once $root . '/app/MtsSmsService.php';
$config = require $root . '/config.php';

/** @var PDO $pdo */
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

const CAMPAIGN = 'smarttv_launch_2026';
const SMS_TEXT = 'Мы запустили телевидение для SmartTV. Подробности на сайте trianda.by';
const LOCK_FILE = '/tmp/master2_smarttv_sms_campaign.lock';
const RATE_FILE = '/tmp/master2_smarttv_sms_campaign.last';
const ENABLE_FILE = '/tmp/master2_smarttv_sms_campaign.enabled';

$command = $argv[1] ?? '';
if (!in_array($command, ['prepare', 'stats', 'dry-run', 'tick'], true)) {
    fwrite(STDERR, "Usage: php cron/cron_sms_campaign.php prepare|stats|dry-run|tick\n");
    exit(2);
}

function campaignNormalizePhone(string $raw): ?string
{
    $digits = preg_replace('/\D+/', '', trim($raw)) ?? '';
    if (preg_match('/^80(25|29|33|44)\d{7}$/', $digits)) {
        $digits = '375' . substr($digits, 2);
    }
    if (!preg_match('/^375(25|29|33|44)\d{7}$/', $digits)) {
        return null;
    }
    return '+' . $digits;
}

if ($command === 'prepare') {
    // NOTE: master_sms is delivery history, not evidence of marketing consent.
    $approved = [];
    $consentStmt = $pdo->query(
        'SELECT phone FROM master_sms_campaign_consent WHERE revoked_at IS NULL AND consent_at IS NOT NULL'
    );
    while (($raw = $consentStmt->fetchColumn()) !== false) {
        $phone = campaignNormalizePhone((string) $raw);
        if ($phone !== null) {
            $approved[$phone] = true;
        }
    }

    $source = $pdo->query(
        'SELECT phone, abonent, address FROM master_sms WHERE deleted_at IS NULL ORDER BY id DESC'
    );
    $insert = $pdo->prepare(
        "INSERT IGNORE INTO master_sms_campaign_queue
         (campaign_key, phone, abonent, address, status)
         VALUES (?, ?, ?, ?, 'pending')"
    );

    $seen = [];
    $added = 0;
    $excluded = 0;
    while ($row = $source->fetch(PDO::FETCH_ASSOC)) {
        $phone = campaignNormalizePhone((string) $row['phone']);
        if ($phone === null || isset($seen[$phone])) {
            continue;
        }
        $seen[$phone] = true;
        if (!isset($approved[$phone])) {
            ++$excluded;
            continue;
        }
        $insert->execute([
            CAMPAIGN, $phone, (string) $row['abonent'], (string) $row['address'],
        ]);
        $added += $insert->rowCount();
    }
    printf("Unique numbers: %d; newly queued: %d; without consent: %d\n", count($seen), $added, $excluded);
    exit(0);
}

if ($command === 'stats') {
    $stmt = $pdo->prepare(
        'SELECT status, COUNT(*) AS cnt FROM master_sms_campaign_queue
         WHERE campaign_key = ? GROUP BY status ORDER BY status'
    );
    $stmt->execute([CAMPAIGN]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        printf("%-10s %d\n", (string) $row['status'], (int) $row['cnt']);
    }
    exit(0);
}

// A single lock also protects the rate limit between separate one-second invocations.
$lock = fopen(LOCK_FILE, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    if ($command === 'tick' && !is_file(ENABLE_FILE)) {
        echo "SMS campaign is disabled. Enable flag: "
            . ENABLE_FILE . PHP_EOL;
        exit(0);
    }

    $select = $pdo->prepare(
        "SELECT id, phone, abonent, address FROM master_sms_campaign_queue
         WHERE campaign_key = ? AND status = 'pending' ORDER BY id LIMIT 1"
    );
    $select->execute([CAMPAIGN]);
    $row = $select->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        if ($command === 'dry-run') {
            echo "Queue is empty\n";
        }
        exit(0);
    }

    $consent = $pdo->prepare(
        'SELECT 1 FROM master_sms_campaign_consent
         WHERE phone = ? AND consent_at IS NOT NULL AND revoked_at IS NULL LIMIT 1'
    );
    $consent->execute([$row['phone']]);
    if (!$consent->fetchColumn()) {
        if ($command === 'dry-run') {
            printf("DRY-RUN: would skip %s (no consent)\n", $row['phone']);
            exit(0);
        }
        $skip = $pdo->prepare(
            "UPDATE master_sms_campaign_queue
             SET status='skipped', last_error='Consent missing or revoked', updated_at=NOW()
             WHERE id=? AND status='pending'"
        );
        $skip->execute([$row['id']]);
        exit(0);
    }

    if ($command === 'dry-run') {
        printf("DRY-RUN: would send one SMS to %s (id %d)\n", $row['phone'], $row['id']);
        exit(0);
    }

    // Rate limit: one START of an SMS request per 1.0 second across worker launches.
    $last = is_file(RATE_FILE) ? (float) file_get_contents(RATE_FILE) : 0.0;
    $now = microtime(true);
    if ($now - $last < 1.0) {
        exit(0);
    }

    if (empty($config['mts_sms']['enabled'])) {
        throw new RuntimeException('MTS SMS disabled in config.php');
    }
    $sms = new MtsSmsService($config['mts_sms']);

    $claim = $pdo->prepare(
        "UPDATE master_sms_campaign_queue SET status='sending', attempts=attempts+1,
         updated_at=NOW() WHERE id=? AND status='pending'"
    );
    $claim->execute([$row['id']]);
    if ($claim->rowCount() !== 1) {
        exit(0);
    }

    // Conservative: mark the slot before contacting the gateway. Never auto-retry a claimed row.
    if (file_put_contents(RATE_FILE, sprintf('%.6f', $now), LOCK_EX) === false) {
        $review = $pdo->prepare(
            "UPDATE master_sms_campaign_queue SET status='review',
             last_error='Could not persist rate limit timestamp', updated_at=NOW()
             WHERE id=? AND status='sending'"
        );
        $review->execute([$row['id']]);
        throw new RuntimeException('Cannot write rate limiter');
    }

    try {
        $messageId = $sms->send((string) $row['phone'], SMS_TEXT);
        $pdo->beginTransaction();
        $log = $pdo->prepare(
            'INSERT INTO master_sms (abonent,address,phone,message,message_id,sent_at)
             VALUES (?,?,?,?,?,NOW())'
        );
        $log->execute([
            $row['abonent'], $row['address'], $row['phone'], SMS_TEXT, $messageId,
        ]);
        $done = $pdo->prepare(
            "UPDATE master_sms_campaign_queue SET status='sent', message_id=?,
             sent_at=NOW(), last_error=NULL, updated_at=NOW()
             WHERE id=? AND status='sending'"
        );
        $done->execute([$messageId, $row['id']]);
        if ($done->rowCount() !== 1) {
            throw new RuntimeException('Queue status update failed');
        }
        $pdo->commit();
        printf("Accepted by gateway: %s (%s)\n", $row['phone'], $messageId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // If the gateway accepted a request before a timeout, retry may duplicate SMS.
        $review = $pdo->prepare(
            "UPDATE master_sms_campaign_queue SET status='review', last_error=?,
             updated_at=NOW() WHERE id=? AND status='sending'"
        );
        $review->execute([substr($e->getMessage(), 0, 1000), $row['id']]);
        error_log('[SMS CAMPAIGN] review id=' . $row['id'] . ' ' . $e->getMessage());
    }
} catch (Throwable $e) {
    error_log('[SMS CAMPAIGN] ' . $e->getMessage());
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
