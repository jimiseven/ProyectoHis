<?php
/**
 * Pruebas automatizadas end-to-end del backend PHP (SQLite temporal).
 */

declare(strict_types=1);

$baseDir = dirname(__DIR__);
require_once $baseDir . '/config/database.php';
require_once $baseDir . '/lib/Helpers.php';
require_once $baseDir . '/lib/ClinicalParser.php';
require_once $baseDir . '/lib/Importer.php';

// Usar una BD SQLite temporal para no ensuciar la BD de producción/pruebas
$tmpDb = sys_get_temp_dir() . '/uci_test_' . bin2hex(random_bytes(4)) . '.sqlite';
$pdo = new PDO('sqlite:' . $tmpDb, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
init_sqlite_schema($pdo);

// Monkey-patch db_driver behavior via temp config? No: PatientMatcher calls db_driver() which checks config.
// Aseguramos que sin config.php db_driver() retorne 'sqlite'.
assert(db_driver() === 'sqlite', 'Expected sqlite driver in test env');

// 1. Verificar usuario admin / uci2026
$u = $pdo->query("SELECT * FROM users WHERE username = 'admin'")->fetch();
assert($u && password_verify('uci2026', $u['password_hash']), 'Admin password hash check failed');

// 2. Importar lote_2024.json real
$jsonPath = dirname($baseDir) . '/lote_2024.json';
assert(file_exists($jsonPath), "Missing $jsonPath");
$payload = json_decode(file_get_contents($jsonPath), true);
$res = Importer::importEpisodes($pdo, $payload['episodes'], 'lote_2024.json', 'JSON_LOTE', 'admin');
echo "Import 2024 result: imported={$res['imported']}, updated={$res['updated']}, patients={$res['patients_touched']}\n";
assert($res['imported'] === 138, "Expected 138 episodes, got {$res['imported']}");

$epCount = (int)$pdo->query('SELECT COUNT(*) FROM episodes')->fetchColumn();
$patCount = (int)$pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
$readmCount = (int)$pdo->query('SELECT COUNT(*) FROM episodes WHERE is_readmission = 1')->fetchColumn();
$cardCount = (int)$pdo->query('SELECT COUNT(*) FROM episodes WHERE is_cardiac_surgery = 1')->fetchColumn();
$deathCount = (int)$pdo->query("SELECT COUNT(*) FROM episodes WHERE stay_status = 'DEFUNCION'")->fetchColumn();
echo "DB totals -> episodes=$epCount, patients=$patCount, readmissions=$readmCount, cardiac=$cardCount, deaths=$deathCount\n";
assert($epCount === 138);
assert($readmCount >= 4);
assert($cardCount >= 25);
assert($deathCount === 10);

// 3. Verificar lectura PHP nativa de .docx real
$sampleDocx = dirname($baseDir, 2) . '/2024/EVOLUCIONES/2. FEBRERO/ALTAS/TERESA VARGAS HIDALGO/NOTA DE ADMISIÓN A UCI 26.02.24.docx';
if (file_exists($sampleDocx)) {
    $parsed = ClinicalParser::parseDocument(basename($sampleDocx), file_get_contents($sampleDocx), 2024, 2);
    echo "PHP DocxReader -> name={$parsed['patient_name']}, age={$parsed['age_years']}, role={$parsed['role']}, dx=" . count($parsed['diagnoses']) . "\n";
    assert($parsed['role'] === 'ADMISION');
    assert(!empty($parsed['diagnoses']));
}

// 4. Verificar lectura PHP nativa de PDF de texto real
$samplePdf = dirname($baseDir, 2) . '/NOTA DE ADMISION A UCI 19.08.23.docx.pdf';
if (file_exists($samplePdf)) {
    $parsedPdf = ClinicalParser::parseDocument(basename($samplePdf), file_get_contents($samplePdf), 2023, 8);
    echo "PHP PdfReader -> name={$parsedPdf['patient_name']}, age={$parsedPdf['age_years']}, sex={$parsedPdf['sex']}, role={$parsedPdf['role']}, dx=" . count($parsedPdf['diagnoses']) . "\n";
    assert(str_contains((string)$parsedPdf['patient_name'], 'ERICA'));
    assert($parsedPdf['age_years'] === 56);
    assert($parsedPdf['sex'] === 'F');
    assert(count($parsedPdf['diagnoses']) >= 4);
}

// 5. Probar reclasificación por palabras clave
$reclass = Importer::reclassifyAllEpisodes($pdo);
assert($reclass === 138);
echo "Reclassified episodes: $reclass\n";

@unlink($tmpDb);
echo "ALL PHP E2E TESTS PASSED!\n";
