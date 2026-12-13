<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

if (empty($config['mts_sms']['enabled'])) {
    return;
}

// Защита от одновременного запуска нескольких процессов.
$lock = fopen('/tmp/master2_sms_status.lock', 'c');

if ($lock === false) {
    error_log('[SMS STATUS] Cannot open lock file');
    return;
}

if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fclose($lock);
    return;
}

try {
    $smsService = new MtsSmsService(
        $config['mts_sms'] ?? []
    );

    $smsRepository = new SmsRepository($pdo);

    // Выбираем не более 5 SMS, отправленных
    // не менее 5 минут назад.
    $stmt = $pdo->query(
        "
        SELECT
            id,
            message_id
        FROM master_sms
        WHERE deleted_at IS NULL
          AND message_id IS NOT NULL
          AND message_id <> ''
          AND sent_at <= NOW() - INTERVAL 5 MINUTE
          AND (
              status IS NULL
              OR status IN (0, 1)
          )
          AND (
              checked_at IS NULL
              OR checked_at <= NOW() - INTERVAL 5 MINUTE
          )
        ORDER BY
            COALESCE(checked_at, sent_at) ASC,
            id ASC
        LIMIT 15
        "
    );

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $id = (int) $row['id'];
        $messageId = trim((string) $row['message_id']);

        try {
            // Получаем статус доставки через API МТС.
            $delivery = $smsService->status($messageId);

            if (
                !isset($delivery['status'])
                || !is_numeric($delivery['status'])
            ) {
                throw new RuntimeException(
                    'MTS returned invalid delivery status'
                );
            }

            $deliveryStatus = (int) $delivery['status'];

            $deliverySubstatus =
                isset($delivery['substatus'])
                && is_numeric($delivery['substatus'])
                ? (int) $delivery['substatus']
                : null;

            $deliveryMsgStatus =
                isset($delivery['msg_status'])
                && is_numeric($delivery['msg_status'])
                ? (int) $delivery['msg_status']
                : null;

            $deliveryStatusText = trim(
                (string) ($delivery['status_text'] ?? '')
            );

            if ($deliveryStatusText === '') {
                $deliveryStatusText = null;
            }

            // Используем существующий метод репозитория.
            $smsRepository->saveStatus(
                $id,
                $deliveryStatus,
                $deliverySubstatus,
                $deliveryMsgStatus,
                $deliveryStatusText
            );

            echo sprintf(
                "[SMS STATUS] id=%d status=%d text=%s\n",
                $id,
                $deliveryStatus,
                $deliveryStatusText ?? ''
            );

        } catch (Throwable $e) {
            error_log(
                sprintf(
                    '[SMS STATUS] id=%d error=%s',
                    $id,
                    $e->getMessage()
                )
            );

            // Переносим следующую попытку на 5 минут,
            // чтобы проблемная SMS не блокировала очередь.
            $update = $pdo->prepare(
                "
                UPDATE master_sms
                SET checked_at = NOW()
                WHERE id = :id
                  AND deleted_at IS NULL
                  AND (
                      status IS NULL
                      OR status IN (0, 1)
                  )
                "
            );

            $update->execute([
                ':id' => $id,
            ]);
        }
    }

} catch (Throwable $e) {
    error_log('[SMS STATUS] ' . $e->getMessage());

} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
