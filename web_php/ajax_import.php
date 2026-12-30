<?php
/**
 * Endpoint JSON por lotes para procesar ZIPs de varios pacientes sin exceder timeouts de cPanel.
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/ClinicalParser.php';
require_once __DIR__ . '/lib/Importer.php';

header('Content-Type: application/json; charset=UTF-8');

if (!current_user()) {
    echo json_encode(['ok' => false, 'error' => 'Sesión expirada. Inicia sesión nuevamente.']);
    exit;
}
if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $pms = ini_get('post_max_size') ?: '8M';
    echo json_encode(['ok' => false, 'error' => "La petición excede post_max_size ($pms) del servidor."]);
    exit;
}
verify_csrf();

$action = $_POST['action'] ?? '';

if ($action === 'import_json_chunk') {
    @set_time_limit(180);
    $rawChunk = (string)($_POST['episodes_json'] ?? '');
    $srcName = trim((string)($_POST['source_name'] ?? 'lote_json.json')) ?: 'lote_json.json';
    $chunk = json_decode($rawChunk, true);
    if (!is_array($chunk)) {
        echo json_encode(['ok' => false, 'error' => 'Lote JSON inválido en este fragmento.']);
        exit;
    }
    $pdo = get_db();
    $user = current_user();
    $res = $chunk
        ? Importer::importEpisodes($pdo, $chunk, $srcName, 'JSON_LOTE', $user['username'])
        : ['imported' => 0, 'updated' => 0, 'patients_touched' => 0];
    echo json_encode([
        'ok' => true,
        'imported' => (int)($res['imported'] ?? 0),
        'updated' => (int)($res['updated'] ?? 0),
        'patients_touched' => (int)($res['patients_touched'] ?? 0),
    ]);
    exit;
}
$jobDirBase = __DIR__ . '/data/tmp_jobs';
if (!is_dir($jobDirBase) && !@mkdir($jobDirBase, 0775, true) && !is_dir($jobDirBase)) {
    echo json_encode(['ok' => false, 'error' => 'No se pudo crear data/tmp_jobs (verifica permisos de escritura en data/)']);
    exit;
}
if (!is_writable($jobDirBase)) {
    echo json_encode(['ok' => false, 'error' => 'La carpeta data/tmp_jobs no tiene permisos de escritura']);
    exit;
}

$monthMap = [
    'ENERO'=>1,'FEBRERO'=>2,'MARZO'=>3,'ABRIL'=>4,'MAYO'=>5,'JUNIO'=>6,
    'JULIO'=>7,'AGOSTO'=>8,'SEPTIEMBRE'=>9,'SETIEMBRE'=>9,'OCTUBRE'=>10,'NOVIEMBRE'=>11,'DICIEMBRE'=>12
];

if ($action === 'init') {
    // Limpiar trabajos temporales abandonados (> 6 horas)
    foreach (glob($jobDirBase . '/*', GLOB_ONLYDIR) ?: [] as $oldDir) {
        if (filemtime($oldDir) < time() - 21600) {
            @unlink($oldDir . '/upload.zip');
            @unlink($oldDir . '/manifest.json');
            @rmdir($oldDir);
        }
    }
    if (empty($_FILES['zip_file']['tmp_name']) || !is_uploaded_file($_FILES['zip_file']['tmp_name'])) {
        echo json_encode(['ok' => false, 'error' => 'Archivo ZIP no recibido']);
        exit;
    }
    if (!class_exists('ZipArchive')) {
        echo json_encode(['ok' => false, 'error' => 'Extensión ZipArchive no disponible en PHP']);
        exit;
    }
    $jobId = bin2hex(random_bytes(8));
    $jobPath = $jobDirBase . '/' . $jobId;
    mkdir($jobPath, 0775, true);
    $zipDest = $jobPath . '/upload.zip';
    move_uploaded_file($_FILES['zip_file']['tmp_name'], $zipDest);

    $zip = new ZipArchive();
    if ($zip->open($zipDest) !== true) {
        echo json_encode(['ok' => false, 'error' => 'No se pudo abrir el archivo ZIP']);
        exit;
    }

    $defaultYear = !empty($_POST['default_year']) ? (int)$_POST['default_year'] : (int)date('Y');
    $groups = [];
    $skippedOldDoc = 0;

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);
        if (!$entry || str_ends_with($entry, '/')) continue;
        $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $entry))));
        $fname = end($parts);
        if (str_starts_with($fname, '~$') || str_starts_with($fname, '.')) continue;
        $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
        if ($ext === 'doc') {
            $skippedOldDoc++;
            continue;
        }
        if (!in_array($ext, ['docx', 'pdf'], true)) continue;

        $upperDirs = array_map('norm_upper', array_slice($parts, 0, -1));
        $ignore = false;
        $area = 'EVOLUCIONES';
        $year = $defaultYear;
        $month = null;
        $monthIdx = 0;
        foreach ($upperDirs as $idx => $up) {
            if (str_contains($up, 'DESCARGA') || str_contains($up, 'ESTADIST')) {
                $ignore = true;
                break;
            }
            if ($up === 'INDICACIONES') $area = 'INDICACIONES';
            if (preg_match('/^20\d{2}$/', $up)) $year = (int)$up;
            foreach ($monthMap as $mn => $mnum) {
                if (preg_match('/\b' . $mn . '\b/', $up)) {
                    $month = $mnum;
                    $monthIdx = $idx + 1;
                }
            }
        }
        if ($ignore || $area === 'INDICACIONES') continue;

        $candidates = array_slice($parts, $monthIdx, -1);
        $filtered = [];
        foreach ($candidates as $seg) {
            if (preg_match('/^(\d+[\.\s\-_]*)?(ALTA|ALTAS|DEFUNCION|DEFUNCIONES)$/i', norm_upper($seg))) {
                continue;
            }
            $filtered[] = $seg;
        }
        $patientRaw = $filtered[0] ?? ($parts[count($parts) - 2] ?? 'PACIENTE');
        $cleanName = clean_folder_patient_name($patientRaw) ?: norm_upper($patientRaw);
        $key = $year . '|' . ($month ?? 0) . '|' . $cleanName;
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'year' => $year,
                'month' => $month,
                'patient_raw' => $patientRaw,
                'patient_clean' => $cleanName,
                'entries' => [],
            ];
        }
        $groups[$key]['entries'][] = $entry;
    }
    $zip->close();

    $manifest = array_values($groups);
    file_put_contents($jobPath . '/manifest.json', json_encode([
        'source_name' => $_FILES['zip_file']['name'],
        'groups' => $manifest,
    ]));

    echo json_encode([
        'ok' => true,
        'job_id' => $jobId,
        'total_folders' => count($manifest),
        'skipped_old_doc' => $skippedOldDoc,
    ]);
    exit;
}

if ($action === 'process') {
    $jobId = preg_replace('/[^a-f0-9]/', '', (string)($_POST['job_id'] ?? ''));
    $offset = max(0, (int)($_POST['offset'] ?? 0));
    $limit = max(1, min(15, (int)($_POST['limit'] ?? 5)));
    $jobPath = $jobDirBase . '/' . $jobId;
    $manifestPath = $jobPath . '/manifest.json';

    if (!file_exists($manifestPath)) {
        echo json_encode(['ok' => false, 'error' => 'Lote no encontrado']);
        exit;
    }
    $manifest = json_decode(file_get_contents($manifestPath), true);
    $groups = $manifest['groups'] ?? [];
    $slice = array_slice($groups, $offset, $limit);

    @set_time_limit(180);
    $zip = new ZipArchive();
    if ($zip->open($jobPath . '/upload.zip') !== true) {
        echo json_encode(['ok' => false, 'error' => 'No se pudo reabrir el archivo ZIP temporal']);
        exit;
    }
    $episodes = [];

    foreach ($slice as $g) {
        $parsedDocs = [];
        $seenMd5 = [];
        $dups = 0;
        foreach ($g['entries'] as $entryName) {
            $bytes = $zip->getFromName($entryName);
            if ($bytes === false) continue;
            $md5 = md5($bytes);
            if (isset($seenMd5[$md5])) {
                $dups++;
                continue;
            }
            $seenMd5[$md5] = true;
            $fname = basename($entryName);
            $parsedDocs[] = ClinicalParser::parseDocument($fname, $bytes, $g['year'], $g['month']);
        }
        if ($parsedDocs) {
            $epKey = sprintf('%04d/%02d/%s', $g['year'], (int)$g['month'], $g['patient_clean']);
            $ep = ClinicalParser::buildEpisodePayload($epKey, $g['patient_raw'], $parsedDocs, $g['year'], $g['month']);
            $ep['duplicate_files_skipped'] = $dups;
            $episodes[] = $ep;
        }
    }
    $zip->close();

    $pdo = get_db();
    $user = current_user();
    $res = $episodes
        ? Importer::importEpisodes($pdo, $episodes, $manifest['source_name'], 'ZIP_MES', $user['username'])
        : ['imported' => 0, 'updated' => 0];

    $nextOffset = $offset + count($slice);
    $done = $nextOffset >= count($groups);
    if ($done) {
        @unlink($jobPath . '/upload.zip');
        @unlink($manifestPath);
        @rmdir($jobPath);
    }

    echo json_encode([
        'ok' => true,
        'imported' => $res['imported'],
        'updated' => $res['updated'],
        'next_offset' => $nextOffset,
        'done' => $done,
    ]);
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Acción no válida']);
