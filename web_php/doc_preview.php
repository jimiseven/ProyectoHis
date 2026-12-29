<?php
/**
 * Vista previa / descarga segura de documentos originales (.docx / .pdf) vinculados en BD.
 * Solo acepta doc_id entero y valida que realpath() esté estrictamente dentro de las carpetas permitidas.
 */

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/lib/Helpers.php';
require_once __DIR__ . '/lib/DocxReader.php';
require_once __DIR__ . '/lib/PdfReader.php';

require_login();
$pdo = get_db();

$docId = (int)($_GET['doc_id'] ?? 0);
$download = !empty($_GET['download']);

$st = $pdo->prepare('SELECT id, episode_id, filename, rel_path, doc_role, doc_date FROM episode_documents WHERE id = ? LIMIT 1');
$st->execute([$docId]);
$doc = $st->fetch();

if (!$doc) {
    if ($download) {
        http_response_code(404);
        die('Documento no encontrado.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Documento no encontrado en la base de datos.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$realPath = resolve_local_source_doc_path($doc['rel_path'] ?? null);
if ($realPath === null) {
    if ($download) {
        http_response_code(404);
        die('El archivo original no está disponible en este servidor.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code(404);
    echo json_encode([
        'ok' => false,
        'filename' => (string)$doc['filename'],
        'error' => 'El archivo original no está disponible en este servidor (solo lectura local cuando la carpeta todo/ existe).',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($download) {
    $safeName = preg_replace('/[^\w.\- ()áéíóúÁÉÍÓÚñÑ]/u', '_', basename((string)$doc['filename'])) ?: ('documento_' . $docId);
    $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword',
        default => 'application/octet-stream',
    };
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($realPath));
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($realPath);
    exit;
}

$ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
$text = '';
if ($ext === 'docx') {
    $text = DocxReader::readFromPath($realPath);
} elseif ($ext === 'pdf') {
    $text = PdfReader::readFromPath($realPath);
} else {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok' => false,
        'filename' => (string)$doc['filename'],
        'download_url' => 'doc_preview.php?doc_id=' . $docId . '&download=1',
        'error' => 'Vista previa no soportada para .' . $ext . ' antiguo; puedes descargarlo para abrirlo en Word.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$datesFound = [];
if (preg_match_all('/(?<!\d)(?:0?[1-9]|[12]\d|3[01])[\/.\-](?:0?[1-9]|1[0-2])[\/.\-](?:20)?[2-3]\d(?!\d)/', $text, $dm)) {
    foreach ($dm[0] as $rawD) {
        $datesFound[$rawD] = true;
    }
}

$clipped = mb_strlen($text, 'UTF-8') > 20000
    ? mb_substr($text, 0, 20000, 'UTF-8') . "\n\n[... texto recortado a 20.000 caracteres; descarga el archivo para verlo completo ...]"
    : $text;

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
echo json_encode([
    'ok' => true,
    'doc_id' => $docId,
    'episode_id' => (int)$doc['episode_id'],
    'filename' => (string)$doc['filename'],
    'doc_role' => (string)$doc['doc_role'],
    'doc_date' => $doc['doc_date'] ? format_date_es((string)$doc['doc_date']) : null,
    'filename_date' => ($fnD = extract_date_from_filename((string)$doc['filename'])) ? format_date_es($fnD) : null,
    'dates_found' => array_slice(array_keys($datesFound), 0, 20),
    'download_url' => 'doc_preview.php?doc_id=' . $docId . '&download=1',
    'text' => $clipped,
], JSON_UNESCAPED_UNICODE);
