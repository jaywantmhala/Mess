<?php
/**
 * POST /api/admin/call-leads/import-archive
 *
 * Imports older leads CSV (via URL or uploaded text) into `call_leads`
 * under `lead_bucket = 'archive_import'`, keeping it 100% separate from live leads.
 * Admin only.
 */

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../helpers/response.php';
require_once __DIR__ . '/../../../helpers/validation.php';
require_once __DIR__ . '/../../../helpers/leads_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { sendError('Method not allowed. Use POST.', 405); }

@set_time_limit(120);

try {
    $pdo = getDBConnection();
    requireCallingPanelAuth($pdo, ['admin']);
    $body = getJsonBody();

    $csvUrl     = trim((string)($body['csv_url'] ?? ''));
    $csvContent = (string)($body['csv_content'] ?? '');

    if ($csvContent === '' && $csvUrl === '') {
        $csvUrl = 'https://confidentialcontent.s3.eu-west-1.wasabisys.com/exports/cdcf6a23-f4f5-4ffe-bc96-ed48d4c1e96d.csv';
    }

    if ($csvContent === '' && $csvUrl !== '') {
        if (!filter_var($csvUrl, FILTER_VALIDATE_URL)) {
            sendError('Invalid CSV URL provided.', 422);
        }
        $ch = curl_init($csvUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $fetched = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            @curl_close($ch);
        }
        if ($curlErr || $httpCode < 200 || $httpCode >= 300 || !is_string($fetched) || trim($fetched) === '') {
            sendError('Failed to download CSV from URL: ' . ($curlErr ?: 'HTTP ' . $httpCode), 502);
        }
        $csvContent = $fetched;
    }

    // Parse CSV cleanly using php://temp stream
    $fp = fopen('php://temp', 'r+');
    fwrite($fp, $csvContent);
    rewind($fp);

    $header = fgetcsv($fp);
    if (!$header || !is_array($header)) {
        fclose($fp);
        sendError('CSV file is empty or invalid.', 422);
    }

    $colMap = [];
    foreach ($header as $idx => $colName) {
        $cleanCol = strtolower(trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)$colName)));
        if ($cleanCol !== '') {
            $colMap[$cleanCol] = $idx;
        }
    }

    $idxCreated = $colMap['created at'] ?? ($colMap['created_at'] ?? 0);
    $idxFirst   = $colMap['first name'] ?? ($colMap['first_name'] ?? 1);
    $idxLast    = $colMap['last name'] ?? ($colMap['last_name'] ?? 2);
    $idxWaName  = $colMap['whatsapp profile name'] ?? ($colMap['name'] ?? 3);
    $idxPhone   = $colMap['whatsapp number'] ?? ($colMap['phone'] ?? ($colMap['mobile'] ?? 4));

    // Preload existing wa_phone in archive_import bucket to avoid duplicates
    $existingPhones = [];
    $exStmt = $pdo->query("SELECT wa_phone FROM call_leads WHERE lead_bucket = 'archive_import'");
    while ($wp = $exStmt->fetchColumn()) {
        if ($wp !== '') {
            $existingPhones[(string)$wp] = true;
        }
    }

    $rowsToInsert = [];
    $totalRead = 0;
    $skippedDup = 0;
    $skippedInvalid = 0;

    while (($row = fgetcsv($fp)) !== false) {
        if (!is_array($row) || count($row) < 2) {
            continue;
        }
        $totalRead++;

        $rawPhone = trim((string)($row[$idxPhone] ?? ''));
        $waPhone  = normalizeLeadPhone($rawPhone);
        if (strlen($waPhone) < 8) {
            $skippedInvalid++;
            continue;
        }
        if (isset($existingPhones[$waPhone])) {
            $skippedDup++;
            continue;
        }
        $existingPhones[$waPhone] = true;

        $first  = trim((string)($row[$idxFirst] ?? ''));
        $last   = trim((string)($row[$idxLast] ?? ''));
        $waName = trim((string)($row[$idxWaName] ?? ''));
        if ($first === '--na--') $first = '';
        if ($last === '--na--') $last = '';
        if ($waName === '--na--') $waName = '';

        $fullName = trim($first . ' ' . $last);
        if ($fullName === '' || $fullName === $rawPhone) {
            $fullName = $waName !== '' ? $waName : ('WhatsApp Lead ' . substr($waPhone, -4));
        }

        $rawCreated = trim((string)($row[$idxCreated] ?? ''));
        $createdAt  = date('Y-m-d H:i:s');
        if ($rawCreated !== '') {
            $dt = DateTime::createFromFormat('h:i A d-m-Y', $rawCreated)
                ?: DateTime::createFromFormat('Y-m-d H:i:s', $rawCreated)
                ?: DateTime::createFromFormat('d-m-Y H:i', $rawCreated);
            if ($dt instanceof DateTime) {
                $createdAt = $dt->format('Y-m-d H:i:s');
            } else {
                $ts = strtotime($rawCreated);
                if ($ts !== false) {
                    $createdAt = date('Y-m-d H:i:s', $ts);
                }
            }
        }

        $rowsToInsert[] = [
            $fullName,
            $rawPhone !== '' ? $rawPhone : $waPhone,
            $waPhone,
            $createdAt,
        ];
    }
    fclose($fp);

    $insertedCount = 0;
    if (!empty($rowsToInsert)) {
        $pdo->beginTransaction();
        try {
            $chunks = array_chunk($rowsToInsert, 400);
            foreach ($chunks as $chunk) {
                $placeholders = [];
                $params = [];
                foreach ($chunk as $item) {
                    $placeholders[] = "('archive_import', 'whatsapp', ?, ?, ?, 'Imported Old WhatsApp Lead', ?, 0, 'New', 'Normal', 'Unknown', ?)";
                    $params[] = mb_substr($item[0], 0, 145);
                    $params[] = mb_substr($item[1], 0, 28);
                    $params[] = mb_substr($item[2], 0, 28);
                    $params[] = $item[3];
                    $params[] = $item[3];
                }
                $sql = "
                    INSERT INTO call_leads (
                        lead_bucket, source, customer_name, phone, wa_phone,
                        last_message, last_message_at, unread_count, status, priority,
                        subscription_status, created_at
                    ) VALUES " . implode(', ', $placeholders);
                $ins = $pdo->prepare($sql);
                $ins->execute($params);
                $insertedCount += $ins->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }
    }

    sendSuccess("Imported {$insertedCount} old leads into Old Imported Leads!", [
        'total_rows_read'  => $totalRead,
        'inserted_count'   => $insertedCount,
        'skipped_duplicate'=> $skippedDup,
        'skipped_invalid'  => $skippedInvalid,
    ]);
} catch (Throwable $e) {
    sendError('Failed to import archive CSV: ' . $e->getMessage(), 500);
}
