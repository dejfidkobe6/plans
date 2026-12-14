<?php
ob_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);
register_shutdown_function(function() {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_USER_ERROR])) {
        ob_clean();
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode(['ok'=>false,'error'=>$err['message']]);
    }
});
set_exception_handler(function($e) {
    ob_clean();
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
    exit;
});

require_once __DIR__ . '/functions.php';

$user      = requireAuth();
$userId    = (int)$user['id'];
$projectId = (int)($_GET['project_id'] ?? 0);
$method    = $_SERVER['REQUEST_METHOD'];

if (!$projectId) jsonError('Chybí project_id');

$membership = getProjectMembership($projectId, $userId);
if (!$membership) jsonError('Nemáš přístup k tomuto projektu', 403);

// Vytvoř tabulku pokud neexistuje (idempotentní)
getDB()->exec('CREATE TABLE IF NOT EXISTS plan_kd_data (
    project_id INT          NOT NULL,
    kd_json    MEDIUMTEXT,
    updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

// Zálohy kontrolních dnů. Na serveru, ne v prohlížeči – jinak je má jen to
// zařízení, kde vznikly, a s vyčištěným prohlížečem zmizí.
getDB()->exec('CREATE TABLE IF NOT EXISTS plan_kd_backups (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT          NOT NULL,
    ts         BIGINT       NOT NULL,
    label      VARCHAR(100) DEFAULT NULL,
    kd_json    MEDIUMTEXT   NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_project_ts (project_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

// ============================================================
// GET – načti KD záznamy (nebo jen timestamp)
// ============================================================
if ($method === 'GET') {
    // ?backups=1 – seznam záloh bez dat, ať je odpověď malá
    if (!empty($_GET['backups'])) {
        $stmt = getDB()->prepare(
            'SELECT id, ts, label FROM plan_kd_backups WHERE project_id = ? ORDER BY ts DESC LIMIT 60'
        );
        $stmt->execute([$projectId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[] = ['id' => (int)$r['id'], 'ts' => (int)$r['ts'], 'label' => $r['label']];
        }
        jsonOk(['backups' => $out]);
    }

    // ?backup=<id> – jedna záloha i s daty
    if (!empty($_GET['backup'])) {
        $stmt = getDB()->prepare(
            'SELECT id, ts, label, kd_json FROM plan_kd_backups WHERE id = ? AND project_id = ? LIMIT 1'
        );
        $stmt->execute([(int)$_GET['backup'], $projectId]);
        $row = $stmt->fetch();
        if (!$row) jsonError('Záloha nenalezena', 404);
        $data = json_decode(_decompress((string)$row['kd_json']), true);
        jsonOk([
            'backup'  => ['id' => (int)$row['id'], 'ts' => (int)$row['ts'], 'label' => $row['label']],
            'records' => (is_array($data) && isset($data['records'])) ? $data['records'] : [],
        ]);
    }

    // ts_only=1: lehký dotaz jen na timestamp (pro polling)
    if (!empty($_GET['ts_only'])) {
        $stmt = getDB()->prepare('SELECT updated_at FROM plan_kd_data WHERE project_id = ? LIMIT 1');
        $stmt->execute([$projectId]);
        $row = $stmt->fetch();
        jsonOk(['updated_at' => $row ? $row['updated_at'] : null]);
    }

    $stmt = getDB()->prepare('SELECT kd_json, updated_at FROM plan_kd_data WHERE project_id = ? LIMIT 1');
    $stmt->execute([$projectId]);
    $row = $stmt->fetch();

    if (!$row || !$row['kd_json']) {
        jsonOk(['records' => [], 'updated_at' => null]);
    }

    $data = json_decode($row['kd_json'], true);
    jsonOk([
        'records'    => $data['records'] ?? [],
        'updated_at' => $row['updated_at'],
    ]);
}

// ============================================================
// POST – ulož KD záznamy s merge (concurrent-safe)
// ============================================================
if ($method === 'POST') {
    if (!in_array($membership['role'], ['owner','admin','member'])) {
        jsonError('Nemáš oprávnění upravovat záznamy', 403);
    }

    $rawJson = $_POST['data'] ?? '';
    if (!$rawJson) $rawJson = file_get_contents('php://input');
    if (!$rawJson) jsonError('Prázdné tělo požadavku', 400);

    $body = json_decode($rawJson, true);
    if ($body === null) jsonError('Neplatný JSON: ' . json_last_error_msg(), 400);

    $incoming = $body['records'] ?? [];
    if (!is_array($incoming)) jsonError('records musí být pole', 400);

    $db = getDB();
    $db->beginTransaction();

    try {
        // Zamkni řádek pro čtení (SELECT FOR UPDATE) – atomická operace
        $stmt = $db->prepare('SELECT kd_json FROM plan_kd_data WHERE project_id = ? FOR UPDATE');
        $stmt->execute([$projectId]);
        $existingRow = $stmt->fetch();

        if ($existingRow && $existingRow['kd_json']) {
            $existingData    = json_decode($existingRow['kd_json'], true) ?: [];
            $existingRecords = $existingData['records'] ?? [];
            // Merge: zachová přidání od jiných uživatelů
            $merged = mergeKDRecords($existingRecords, $incoming);
        } else {
            $merged = $incoming;
        }

        $kdJson = json_encode(['records' => $merged], JSON_UNESCAPED_UNICODE);
        if ($kdJson === false) {
            $db->rollBack();
            jsonError('Chyba serializace JSON: ' . json_last_error_msg(), 500);
        }

        if ($existingRow) {
            $db->prepare('UPDATE plan_kd_data SET kd_json = ?, updated_at = NOW() WHERE project_id = ?')
               ->execute([$kdJson, $projectId]);
        } else {
            $db->prepare('INSERT INTO plan_kd_data (project_id, kd_json) VALUES (?, ?)')
               ->execute([$projectId, $kdJson]);
        }

        $db->commit();

        // Vrať mergnutá data klientovi, aby mohl přidat úkoly od jiných uživatelů
        jsonOk(['saved' => true, 'records' => $merged]);

    } catch (Exception $e) {
        $db->rollBack();
        jsonError('Chyba při ukládání: ' . $e->getMessage(), 500);
    }
}

jsonError('Metoda není povolena', 405);

// ============================================================
// Server-side merge: items/records with same ID → merge recursively
// Items only on server (from concurrent user) → preserved
// Items only from client → added
// Ordering: client order first, server-only items appended
// ============================================================
function mergeKDById(array $server, array $client, ?string $mergeFn): array {
    $serverMap = [];
    foreach ($server as $item) {
        if (!empty($item['id'])) $serverMap[$item['id']] = $item;
    }

    $result  = [];
    $seenIds = [];

    foreach ($client as $clientItem) {
        $id = $clientItem['id'] ?? null;
        if ($id !== null) $seenIds[] = $id;

        if ($id !== null && isset($serverMap[$id])) {
            $result[] = $mergeFn ? $mergeFn($serverMap[$id], $clientItem) : $clientItem;
        } else {
            $result[] = $clientItem;
        }
    }

    // Záznamy na serveru, které klient neposílal (přidal jiný uživatel) → zachovat
    foreach ($server as $serverItem) {
        $id = $serverItem['id'] ?? null;
        if ($id !== null && !in_array($id, $seenIds)) {
            $result[] = $serverItem;
        }
    }

    return $result;
}

// Klientský Date.now() může být kvůli špatně nastaveným hodinám v budoucnosti
// oproti serveru — bez ořezání by takový klient vyhrával merge natrvalo bez
// ohledu na to, kdy k úpravě reálně došlo. Ořízni na aktuální serverový čas
// (+ tolerance na latenci požadavku).
function kdClampTs(int $ts): int {
    $maxAllowed = (int) round(microtime(true) * 1000) + 5000;
    return min($ts, $maxAllowed);
}

function mergeKDRecords(array $server, array $client): array {
    return mergeKDById($server, $client, 'mergeKDRecord');
}

function mergeKDRecord(array $server, array $client): array {
    $merged = $client; // date: klient vyhrává (mění se zřídka, nekoliduje)

    // note: merge podle timestampu (stejný princip jako u úkolů níže) — jinak
    // starší lokální kopie od jiného uživatele/tabu při dalším uložení potichu
    // přepíše čerstvě napsanou poznámku.
    $serverNoteTs = kdClampTs((int)($server['noteWrittenAt'] ?? 0));
    $clientNoteTs = kdClampTs((int)($client['noteWrittenAt'] ?? 0));
    if ($serverNoteTs > $clientNoteTs) {
        $merged['note']          = $server['note'] ?? null;
        $merged['noteWrittenAt'] = $serverNoteTs;
    } else {
        $merged['noteWrittenAt'] = $clientNoteTs;
    }

    $merged['chapters'] = mergeKDById(
        $server['chapters'] ?? [],
        $client['chapters'] ?? [],
        'mergeKDChapter'
    );
    return $merged;
}

function mergeKDChapter(array $server, array $client): array {
    $merged          = $client;
    $merged['cards'] = mergeKDById(
        $server['cards'] ?? [],
        $client['cards'] ?? [],
        'mergeKDCard'
    );
    return $merged;
}

function mergeKDCard(array $server, array $client): array {
    $merged          = $client;
    $merged['tasks'] = mergeKDById(
        $server['tasks'] ?? [],
        $client['tasks'] ?? [],
        'mergeKDTask' // timestamp-based: vyhrává novější writtenAt, ne kdo uložil poslední
    );
    return $merged;
}

// Úkol: zachovej stranu (server/klient), která byla naposledy skutečně
// upravena (task.writtenAt), místo bezpodmínečného "klient vždy vyhrává".
// Bez toho starší lokální snapshot (např. z jiné otevřené záložky, kde
// uživatel jen odškrtl jiný úkol) při uložení tiše přepíše čerstvě napsaný
// víceřádkový text úkolu. Chybí-li writtenAt na obou stranách (staré
// záznamy), spadne to zpět na původní chování — klient vyhrává.
function mergeKDTask(array $server, array $client): array {
    $serverTs = kdClampTs((int)($server['writtenAt'] ?? 0));
    $clientTs = kdClampTs((int)($client['writtenAt'] ?? 0));
    if ($clientTs >= $serverTs) {
        $client['writtenAt'] = $clientTs;
        return $client;
    }
    $server['writtenAt'] = $serverTs;
    return $server;
}
