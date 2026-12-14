<?php
// ============================================================
// POST|GET /api/kd_backup.php   (hlavička x-besix-api-key: <klíč>)
//
// Týdenní záloha kontrolních dnů všech aktivních projektů. Volá ji naplánovaná
// úloha, ne prohlížeč: server si udělá otisk toho, co má sám uložené, takže
// záloha vznikne, i když appku ten týden nikdo neotevře.
//
// Starší zálohy se po čase odmažou, drží se posledních BACKUP_KEEP na projekt.
// ============================================================
ini_set('display_errors', 0);
error_reporting(E_ALL);
set_exception_handler(function ($e) {
    error_log('[kd_backup] ' . $e->getMessage());
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Zálohu se nepodařilo vytvořit']);
    exit;
});

require_once __DIR__ . '/functions.php';

const BACKUP_KEEP = 26;   // zhruba půl roku týdenních záloh

$key = trim($_SERVER['HTTP_X_BESIX_API_KEY'] ?? '');
if (!defined('BESIX_API_KEY') || BESIX_API_KEY === '') {
    error_log('[kd_backup] BESIX_API_KEY není nastavený');
    jsonError('Zálohování není nastavené', 500);
}
if ($key === '' || !hash_equals((string)BESIX_API_KEY, $key)) {
    jsonError('Neplatný API klíč', 401);
}

$db = getDB();
$db->exec('CREATE TABLE IF NOT EXISTS plan_kd_backups (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT          NOT NULL,
    ts         BIGINT       NOT NULL,
    label      VARCHAR(100) DEFAULT NULL,
    kd_json    MEDIUMTEXT   NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_project_ts (project_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

// Jen projekty, které ještě existují – smazané zálohovat nemá smysl
$rows = $db->query(
    'SELECT d.project_id, d.kd_json
       FROM plan_kd_data d
       JOIN plan_projects p ON p.id = d.project_id AND p.is_active = 1'
)->fetchAll();

$ts    = (int) round(microtime(true) * 1000);
$label = trim((string)($_GET['label'] ?? '')) ?: 'Týdenní záloha';
if (mb_strlen($label) > 100) $label = mb_substr($label, 0, 100);

$ins = $db->prepare('INSERT INTO plan_kd_backups (project_id, ts, label, kd_json) VALUES (?,?,?,?)');
$cut = $db->prepare('SELECT ts FROM plan_kd_backups WHERE project_id = ? ORDER BY ts DESC LIMIT 1 OFFSET ?');
$del = $db->prepare('DELETE FROM plan_kd_backups WHERE project_id = ? AND ts <= ?');

$vytvoreno = 0;
$preskoceno = 0;
foreach ($rows as $r) {
    $pid  = (int)$r['project_id'];
    $json = (string)($r['kd_json'] ?? '');
    // Prázdný kontrolní den zálohovat nemá cenu a jen by vytlačil smysluplné zálohy
    $data = json_decode(_decompress($json), true);
    if (!is_array($data) || empty($data['records'])) { $preskoceno++; continue; }

    $ins->execute([$pid, $ts, $label, _compress($json)]);
    $vytvoreno++;

    // Ořez na posledních BACKUP_KEEP
    $cut->bindValue(1, $pid, PDO::PARAM_INT);
    $cut->bindValue(2, BACKUP_KEEP, PDO::PARAM_INT);
    $cut->execute();
    $hranice = $cut->fetch();
    if ($hranice) $del->execute([$pid, (int)$hranice['ts']]);
}

error_log("[kd_backup] hotovo: $vytvoreno záloh, $preskoceno prázdných projektů přeskočeno");
jsonOk(['created' => $vytvoreno, 'skipped' => $preskoceno, 'ts' => $ts]);
