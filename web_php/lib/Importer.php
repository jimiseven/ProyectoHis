<?php
/**
 * Importador unificado para lotes JSON, episodios PHP y reclasificación por palabras clave.
 */

require_once __DIR__ . '/Helpers.php';
require_once __DIR__ . '/PatientMatcher.php';

class Importer
{
    public static function loadKeywordRules(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT * FROM keyword_rules ORDER BY is_cardiac_surgery DESC, id ASC')->fetchAll();
        foreach ($rows as &$r) {
            $parts = array_filter(array_map(fn($x) => norm_lower(trim($x)), explode(',', $r['keywords_text'])));
            $r['keywords'] = array_values(array_unique($parts));
        }
        return $rows;
    }

    public static function classifyDiagnosis(string $dxText, array $rules): array
    {
        $norm = preg_replace('/\briesgo\s+de\s+acv\b/', ' ', norm_lower($dxText)) ?? norm_lower($dxText);
        $cats = [];
        $kws = [];
        $isCardiac = false;

        foreach ($rules as $rule) {
            $hits = [];
            foreach ($rule['keywords'] as $kw) {
                if ($kw === '') continue;
                if (strlen($kw) <= 4) {
                    if (preg_match('/\b' . preg_quote($kw, '/') . '\b/', $norm)) {
                        $hits[] = $kw;
                    }
                } elseif (str_contains($norm, $kw)) {
                    $hits[] = $kw;
                }
            }
            if ($hits) {
                $cats[] = $rule['category_name'];
                $kws = array_merge($kws, $hits);
                if (!empty($rule['is_cardiac_surgery'])) {
                    $isCardiac = true;
                }
            }
        }
        return [$cats, array_values(array_unique($kws)), $isCardiac];
    }

    public static function importEpisodes(PDO $pdo, array $episodes, string $sourceName, string $sourceType, string $username = 'admin'): array
    {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
        $rules = self::loadKeywordRules($pdo);
        $allowedSources = ['JSON_LOTE', 'ZIP_MES', 'PACIENTE_INDIVIDUAL', 'JSON_MANUAL'];
        $safeSourceType = in_array($sourceType, $allowedSources, true) ? $sourceType : 'JSON_LOTE';
        $batchStmt = $pdo->prepare('INSERT INTO import_batches (source_name, source_type, uploaded_by) VALUES (?, ?, ?)');
        $batchStmt->execute([
            clip_str($sourceName, 180) ?? 'lote_importado',
            $safeSourceType,
            clip_str($username, 60),
        ]);
        $batchId = (int)$pdo->lastInsertId();

        $imported = 0;
        $updated = 0;
        $touchedPatients = [];

        foreach ($episodes as $ep) {
            [$patientId, $possibleDup] = PatientMatcher::resolveOrCreatePatient($pdo, $ep);
            $touchedPatients[$patientId] = true;

            $reasons = $ep['review_reasons'] ?? [];
            if ($possibleDup) {
                $reasons[] = 'Posible paciente repetido con variación ortográfica (verificar fusión)';
            }
            $needsReview = !empty($ep['needs_review']) || count($reasons) > 0;

            // Clasificar diagnósticos con las reglas actuales en BD
            $admDx = $ep['admission_diagnoses'] ?? [];
            $disDx = $ep['discharge_diagnoses'] ?? [];
            $allCats = [];
            $allKws = [];
            $isCardiac = false;
            $dxRows = [];

            foreach ([['ADMISSION', $admDx], ['DISCHARGE', $disDx]] as [$phase, $list]) {
                foreach ($list as $rawDx) {
                    [$cats, $kws, $card] = self::classifyDiagnosis((string)$rawDx, $rules);
                    if ($card) $isCardiac = true;
                    foreach ($cats as $c) {
                        if (!in_array($c, $allCats, true)) $allCats[] = $c;
                    }
                    foreach ($kws as $k) {
                        if (!in_array($k, $allKws, true)) $allKws[] = $k;
                    }
                    $dxRows[] = [$phase, (string)$rawDx, implode(', ', $cats), implode(', ', $kws)];
                }
            }

            if (!$isCardiac && !empty($ep['clinical_excerpt'])) {
                [$catsExtra, $kwsExtra, $cardExtra] = self::classifyDiagnosis(
                    mb_substr((string)$ep['clinical_excerpt'], 0, 6000, 'UTF-8'),
                    array_values(array_filter($rules, fn($r) => !empty($r['is_cardiac_surgery'])))
                );
                if ($cardExtra) {
                    $isCardiac = true;
                    if (!in_array('Cirugía Cardíaca', $allCats, true)) {
                        array_unshift($allCats, 'Cirugía Cardíaca');
                    }
                    $allKws = array_values(array_unique(array_merge($allKws, $kwsExtra)));
                }
            }

            $postopRegex = '/\b(p\.?o\.?|po\.?|posoperatorio|postoperatorio|post\s+operatorio|posoperado|post\s+operado|post\s+opertorio|postquirurgico|posquirurgico|quirofano|post\s+angioplastia)\b/';
            $dxBlob = norm_lower((string)($ep['primary_diagnosis'] ?? '') . ' ' . implode(' ', $admDx) . ' ' . implode(' ', $disDx));
            $isPostop = !empty($ep['is_postoperative']) || $isCardiac || in_array('Postoperatorio General', $allCats, true) || (bool)preg_match($postopRegex, $dxBlob);
            $epKeyRaw = $ep['episode_key'] ?? ($patientId . '_' . ($ep['admission_date'] ?? date('Y-m-d')) . '_' . substr(md5(json_encode($ep)), 0, 8));
            $epKey = clip_str((string)$epKeyRaw, 255) ?? ($patientId . '_' . substr(md5(json_encode($ep)), 0, 12));

            $existing = $pdo->prepare('SELECT id FROM episodes WHERE episode_key = ? LIMIT 1');
            $existing->execute([$epKey]);
            $exRow = $existing->fetch();

            $folderPathsStr = is_array($ep['folder_paths'] ?? null) ? implode(' | ', $ep['folder_paths']) : (string)($ep['folder_paths'] ?? $epKey);
            $reasonsStr = implode('; ', array_unique($reasons));
            $admDate = normalize_db_date($ep['admission_date'] ?? null);
            $disDate = normalize_db_date($ep['discharge_date'] ?? null);
            $stayStatus = normalize_stay_status($ep['stay_status'] ?? 'SIN_NOTA_ALTA');
            $hasFormalAlta = !empty($ep['has_formal_alta']) || in_array($stayStatus, ['ALTA_UCI', 'ALTA_SOLICITADA', 'DEFUNCION', 'TRASLADO'], true);
            $originService = clip_str(isset($ep['origin_service']) ? (string)$ep['origin_service'] : null, 120);
            $primaryDx = clip_str(isset($ep['primary_diagnosis']) ? (string)$ep['primary_diagnosis'] : null, 500);
            $catsCache = clip_str(implode(', ', $allCats), 500) ?? '';
            $kwsCache = clip_str(implode(', ', $allKws), 500) ?? '';
            $admYearVal = isset($ep['admission_year']) && $ep['admission_year'] !== null && $ep['admission_year'] !== ''
                ? (int)$ep['admission_year'] : ($admDate ? (int)substr($admDate, 0, 4) : (isset($ep['year']) && $ep['year'] !== '' ? (int)$ep['year'] : null));
            $admMonthVal = isset($ep['admission_month']) && $ep['admission_month'] !== null && $ep['admission_month'] !== ''
                ? (int)$ep['admission_month'] : ($admDate ? (int)substr($admDate, 5, 2) : (isset($ep['month']) && $ep['month'] !== '' ? (int)$ep['month'] : null));
            $disYearVal = isset($ep['discharge_year']) && $ep['discharge_year'] !== null && $ep['discharge_year'] !== ''
                ? (int)$ep['discharge_year'] : ($disDate ? (int)substr($disDate, 0, 4) : null);
            $disMonthVal = isset($ep['discharge_month']) && $ep['discharge_month'] !== null && $ep['discharge_month'] !== ''
                ? (int)$ep['discharge_month'] : ($disDate ? (int)substr($disDate, 5, 2) : null);
            // V2 Alta-driven accounting axis: year/month follow Nota de Alta / discharge_date (fallback admission_date)
            $yearVal = $disYearVal ?? $admYearVal;
            $monthVal = $disMonthVal ?? $admMonthVal;
            $ageVal = isset($ep['age_years']) && $ep['age_years'] !== null && $ep['age_years'] !== '' ? (int)$ep['age_years'] : null;
            $losVal = compute_episode_los_days($admDate, $disDate, $ep['los_days'] ?? null);

            $hasVaso = !empty($ep['has_vasoactives']) ? 1 : 0;
            $vasoList = clip_str(isset($ep['vasoactives_list']) ? (string)$ep['vasoactives_list'] : null, 390);
            $hasAbx = !empty($ep['has_antibiotics']) ? 1 : 0;
            $abxList = clip_str(isset($ep['antibiotics_list']) ? (string)$ep['antibiotics_list'] : null, 490);
            $hasSedo = !empty($ep['has_sedoanalgesia']) ? 1 : 0;
            $sedoList = clip_str(isset($ep['sedoanalgesia_list']) ? (string)$ep['sedoanalgesia_list'] : null, 390);
            $hasVent = !empty($ep['has_mechanical_vent']) ? 1 : 0;
            $ventMode = clip_str(isset($ep['ventilation_mode']) ? (string)$ep['ventilation_mode'] : null, 120);
            $indCnt = (int)($ep['indications_count'] ?? 0);
            $thSummary = clip_str(isset($ep['therapies_summary']) ? (string)$ep['therapies_summary'] : null, 2000);

            if ($exRow) {
                $epId = (int)$exRow['id'];
                $upd = $pdo->prepare(
                    'UPDATE episodes SET patient_id=?, batch_id=?, year=?, month=?, admission_year=?, admission_month=?, discharge_year=?, discharge_month=?, folder_paths=?, age_at_admission=?, admission_date=?, discharge_date=?, los_days=?, stay_status=?, has_formal_alta=?, is_postoperative=?, is_cardiac_surgery=?, origin_service=?, primary_diagnosis=?, categories_cache=?, keywords_cache=?, has_vasoactives=?, vasoactives_list=?, has_antibiotics=?, antibiotics_list=?, has_sedoanalgesia=?, sedoanalgesia_list=?, has_mechanical_vent=?, ventilation_mode=?, indications_count=?, therapies_summary=?, needs_review=?, review_reasons=?, duplicate_files_skipped=?, clinical_excerpt=? WHERE id=?'
                );
                $upd->execute([
                    $patientId, $batchId, $yearVal, $monthVal, $admYearVal, $admMonthVal, $disYearVal, $disMonthVal, $folderPathsStr,
                    $ageVal, $admDate, $disDate,
                    $losVal, $stayStatus, $hasFormalAlta ? 1 : 0,
                    $isPostop ? 1 : 0, $isCardiac ? 1 : 0, $originService,
                    $primaryDx, $catsCache, $kwsCache,
                    $hasVaso, $vasoList, $hasAbx, $abxList, $hasSedo, $sedoList, $hasVent, $ventMode, $indCnt, $thSummary,
                    $needsReview ? 1 : 0, $reasonsStr, (int)($ep['duplicate_files_skipped'] ?? 0),
                    $ep['clinical_excerpt'] ?? null, $epId
                ]);
                $pdo->prepare('DELETE FROM diagnoses WHERE episode_id = ?')->execute([$epId]);
                $pdo->prepare('DELETE FROM episode_documents WHERE episode_id = ?')->execute([$epId]);
                $updated++;
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO episodes (patient_id, batch_id, episode_key, year, month, admission_year, admission_month, discharge_year, discharge_month, folder_paths, age_at_admission, admission_date, discharge_date, los_days, stay_status, has_formal_alta, is_postoperative, is_cardiac_surgery, origin_service, primary_diagnosis, categories_cache, keywords_cache, has_vasoactives, vasoactives_list, has_antibiotics, antibiotics_list, has_sedoanalgesia, sedoanalgesia_list, has_mechanical_vent, ventilation_mode, indications_count, therapies_summary, needs_review, review_reasons, duplicate_files_skipped, clinical_excerpt) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                );
                $ins->execute([
                    $patientId, $batchId, $epKey, $yearVal, $monthVal, $admYearVal, $admMonthVal, $disYearVal, $disMonthVal, $folderPathsStr,
                    $ageVal, $admDate, $disDate,
                    $losVal, $stayStatus, $hasFormalAlta ? 1 : 0,
                    $isPostop ? 1 : 0, $isCardiac ? 1 : 0, $originService,
                    $primaryDx, $catsCache, $kwsCache,
                    $hasVaso, $vasoList, $hasAbx, $abxList, $hasSedo, $sedoList, $hasVent, $ventMode, $indCnt, $thSummary,
                    $needsReview ? 1 : 0, $reasonsStr, (int)($ep['duplicate_files_skipped'] ?? 0),
                    $ep['clinical_excerpt'] ?? null
                ]);
                $epId = (int)$pdo->lastInsertId();
                $imported++;
            }

            $dxIns = $pdo->prepare('INSERT INTO diagnoses (episode_id, phase, raw_text, matched_categories, matched_keywords) VALUES (?, ?, ?, ?, ?)');
            foreach ($dxRows as $dr) {
                $dxIns->execute([
                    $epId,
                    $dr[0] === 'DISCHARGE' ? 'DISCHARGE' : 'ADMISSION',
                    clip_str($dr[1], 580) ?? '',
                    clip_str($dr[2], 300) ?? '',
                    clip_str($dr[3], 400) ?? '',
                ]);
            }

            $docIns = $pdo->prepare('INSERT INTO episode_documents (episode_id, filename, rel_path, doc_role, doc_date, file_md5) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (($ep['documents'] ?? []) as $doc) {
                $docIns->execute([
                    $epId,
                    clip_str((string)($doc['filename'] ?? ''), 250) ?? 'documento',
                    clip_str((string)($doc['rel_path'] ?? ''), 490),
                    clip_str((string)($doc['role'] ?? 'EVOLUCION'), 30) ?? 'EVOLUCION',
                    normalize_db_date($doc['doc_date'] ?? null),
                    clip_str(isset($doc['md5']) ? (string)$doc['md5'] : null, 32),
                ]);
            }
        }

        foreach (array_keys($touchedPatients) as $pid) {
            PatientMatcher::recalculateReadmissionsForPatient($pdo, (int)$pid);
        }

        $pdo->prepare('UPDATE import_batches SET episodes_imported = ?, episodes_updated = ? WHERE id = ?')
            ->execute([$imported, $updated, $batchId]);

        if ($ownTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
        return ['imported' => $imported, 'updated' => $updated, 'patients_touched' => count($touchedPatients)];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function reclassifyAllEpisodes(PDO $pdo): int
    {
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
        $rules = self::loadKeywordRules($pdo);
        $episodes = $pdo->query('SELECT id, primary_diagnosis, clinical_excerpt, is_postoperative FROM episodes')->fetchAll();
        $dxStmt = $pdo->prepare('SELECT id, raw_text FROM diagnoses WHERE episode_id = ?');
        $updDx = $pdo->prepare('UPDATE diagnoses SET matched_categories = ?, matched_keywords = ? WHERE id = ?');
        $updEp = $pdo->prepare('UPDATE episodes SET categories_cache = ?, keywords_cache = ?, is_cardiac_surgery = ?, is_postoperative = ? WHERE id = ?');

        $postopRegex = '/\b(p\.?o\.?|po\.?|posoperatorio|postoperatorio|post\s+operatorio|posoperado|post\s+operado|post\s+opertorio|postquirurgico|posquirurgico|quirofano|post\s+angioplastia)\b/';
        $count = 0;
        foreach ($episodes as $ep) {
            $dxStmt->execute([$ep['id']]);
            $allCats = [];
            $allKws = [];
            $isCardiac = false;
            $dxTexts = [];
            foreach ($dxStmt->fetchAll() as $dx) {
                $dxTexts[] = (string)$dx['raw_text'];
                [$cats, $kws, $card] = self::classifyDiagnosis($dx['raw_text'], $rules);
                if ($card) $isCardiac = true;
                foreach ($cats as $c) if (!in_array($c, $allCats, true)) $allCats[] = $c;
                foreach ($kws as $k) if (!in_array($k, $allKws, true)) $allKws[] = $k;
                $updDx->execute([
                    clip_str(implode(', ', $cats), 300) ?? '',
                    clip_str(implode(', ', $kws), 400) ?? '',
                    $dx['id'],
                ]);
            }
            if (!$isCardiac && !empty($ep['primary_diagnosis'])) {
                [$catsP, $kwsP, $cardP] = self::classifyDiagnosis((string)$ep['primary_diagnosis'], $rules);
                if ($cardP) $isCardiac = true;
                foreach ($catsP as $c) if (!in_array($c, $allCats, true)) $allCats[] = $c;
                foreach ($kwsP as $k) if (!in_array($k, $allKws, true)) $allKws[] = $k;
            }
            if (!$isCardiac && !empty($ep['clinical_excerpt'])) {
                [$cEx, $kEx, $cardEx] = self::classifyDiagnosis(
                    mb_substr((string)$ep['clinical_excerpt'], 0, 6000, 'UTF-8'),
                    array_values(array_filter($rules, fn($r) => !empty($r['is_cardiac_surgery'])))
                );
                if ($cardEx) {
                    $isCardiac = true;
                    if (!in_array('Cirugía Cardíaca', $allCats, true)) array_unshift($allCats, 'Cirugía Cardíaca');
                    $allKws = array_values(array_unique(array_merge($allKws, $kEx)));
                }
            }
            $dxBlob = norm_lower((string)($ep['primary_diagnosis'] ?? '') . ' ' . implode(' ', $dxTexts));
            $isPostop = !empty($ep['is_postoperative']) || $isCardiac || in_array('Postoperatorio General', $allCats, true) || (bool)preg_match($postopRegex, $dxBlob);
            $updEp->execute([
                clip_str(implode(', ', $allCats), 500) ?? '',
                clip_str(implode(', ', $allKws), 500) ?? '',
                $isCardiac ? 1 : 0,
                $isPostop ? 1 : 0,
                $ep['id'],
            ]);
            $count++;
        }
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
        return $count;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function mergePatients(PDO $pdo, int $keepId, int $mergeId): void
    {
        if ($keepId === $mergeId) return;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE episodes SET patient_id = ? WHERE patient_id = ?')->execute([$keepId, $mergeId]);
            $pdo->prepare('DELETE FROM patients WHERE id = ?')->execute([$mergeId]);
            PatientMatcher::recalculateReadmissionsForPatient($pdo, $keepId);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Fusiona un episodio duplicado/dividido ($dropEpId) dentro de otro episodio del mismo paciente ($keepEpId).
     * Conserva las fechas y estado formal del episodio destino, y mueve documentos/diagnósticos no duplicados.
     */
    public static function mergeEpisodes(PDO $pdo, int $keepEpId, int $dropEpId): array
    {
        if ($keepEpId <= 0 || $dropEpId <= 0 || $keepEpId === $dropEpId) {
            throw new InvalidArgumentException('IDs de episodio inválidos para fusionar.');
        }
        $st = $pdo->prepare('SELECT * FROM episodes WHERE id IN (?, ?)');
        $st->execute([$keepEpId, $dropEpId]);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[(int)$r['id']] = $r;
        }
        if (!isset($rows[$keepEpId], $rows[$dropEpId])) {
            throw new RuntimeException('Alguno de los episodios no existe.');
        }
        $keep = $rows[$keepEpId];
        $drop = $rows[$dropEpId];
        if ((int)$keep['patient_id'] !== (int)$drop['patient_id']) {
            throw new RuntimeException('Solo se pueden fusionar episodios que pertenecen al mismo paciente.');
        }
        $patientId = (int)$keep['patient_id'];

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Combinar carpetas origen sin duplicados
            $folderSet = [];
            foreach ([$keep['folder_paths'] ?? '', $drop['folder_paths'] ?? ''] as $fpRaw) {
                foreach (explode('|', (string)$fpRaw) as $part) {
                    $pTrim = trim($part);
                    if ($pTrim !== '' && !in_array($pTrim, $folderSet, true)) {
                        $folderSet[] = $pTrim;
                    }
                }
            }
            $mergedFolders = implode(' | ', $folderSet);

            // Mover documentos evitando duplicados por MD5 o ruta+nombre
            $existMd5 = [];
            $existPaths = [];
            $kdSt = $pdo->prepare('SELECT file_md5, rel_path, filename FROM episode_documents WHERE episode_id = ?');
            $kdSt->execute([$keepEpId]);
            foreach ($kdSt->fetchAll() as $kd) {
                if (!empty($kd['file_md5'])) $existMd5[(string)$kd['file_md5']] = true;
                $existPaths[norm_lower((string)($kd['rel_path'] ?: $kd['filename']))] = true;
            }
            $docsMoved = 0;
            $docsSkipped = 0;
            $ddSt = $pdo->prepare('SELECT id, file_md5, rel_path, filename FROM episode_documents WHERE episode_id = ?');
            $ddSt->execute([$dropEpId]);
            $moveDoc = $pdo->prepare('UPDATE episode_documents SET episode_id = ? WHERE id = ?');
            foreach ($ddSt->fetchAll() as $dd) {
                $md5 = (string)($dd['file_md5'] ?? '');
                $pKey = norm_lower((string)($dd['rel_path'] ?: $dd['filename']));
                if (($md5 !== '' && isset($existMd5[$md5])) || ($pKey !== '' && isset($existPaths[$pKey]))) {
                    $docsSkipped++;
                    continue;
                }
                $moveDoc->execute([$keepEpId, $dd['id']]);
                if ($md5 !== '') $existMd5[$md5] = true;
                if ($pKey !== '') $existPaths[$pKey] = true;
                $docsMoved++;
            }

            // Mover diagnósticos evitando duplicados exactos por fase + texto normalizado
            $existDx = [];
            $kxSt = $pdo->prepare('SELECT phase, raw_text FROM diagnoses WHERE episode_id = ?');
            $kxSt->execute([$keepEpId]);
            foreach ($kxSt->fetchAll() as $kx) {
                $existDx[$kx['phase'] . '|' . norm_lower((string)$kx['raw_text'])] = true;
            }
            $dxMoved = 0;
            $dxSt = $pdo->prepare('SELECT id, phase, raw_text FROM diagnoses WHERE episode_id = ?');
            $dxSt->execute([$dropEpId]);
            $moveDx = $pdo->prepare('UPDATE diagnoses SET episode_id = ? WHERE id = ?');
            foreach ($dxSt->fetchAll() as $dx) {
                $dxKey = $dx['phase'] . '|' . norm_lower((string)$dx['raw_text']);
                if (isset($existDx[$dxKey])) {
                    continue;
                }
                $moveDx->execute([$keepEpId, $dx['id']]);
                $existDx[$dxKey] = true;
                $dxMoved++;
            }

            // Actualizar episodio destino conservando sus fechas/estado formal
            $newSkipped = (int)($keep['duplicate_files_skipped'] ?? 0) + (int)($drop['duplicate_files_skipped'] ?? 0) + $docsSkipped;
            $pdo->prepare('UPDATE episodes SET folder_paths = ?, duplicate_files_skipped = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$mergedFolders, $newSkipped, $keepEpId]);

            // Eliminar episodio duplicado y sus registros sobrantes
            $pdo->prepare('DELETE FROM episode_documents WHERE episode_id = ?')->execute([$dropEpId]);
            $pdo->prepare('DELETE FROM diagnoses WHERE episode_id = ?')->execute([$dropEpId]);
            $pdo->prepare('DELETE FROM episodes WHERE id = ?')->execute([$dropEpId]);

            PatientMatcher::recalculateReadmissionsForPatient($pdo, $patientId);

            if ($ownTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return [
                'patient_id' => $patientId,
                'keep_id' => $keepEpId,
                'drop_id' => $dropEpId,
                'docs_moved' => $docsMoved,
                'docs_skipped' => $docsSkipped,
                'dx_moved' => $dxMoved,
            ];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Elimina un episodio duplicado o borrador erróneo y recalcula la secuencia de reingresos del paciente.
     */
    public static function deleteEpisode(PDO $pdo, int $epId): array
    {
        $st = $pdo->prepare('SELECT id, patient_id FROM episodes WHERE id = ?');
        $st->execute([$epId]);
        $row = $st->fetch();
        if (!$row) {
            throw new RuntimeException('Episodio no encontrado.');
        }
        $patientId = (int)$row['patient_id'];

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare('DELETE FROM episode_documents WHERE episode_id = ?')->execute([$epId]);
            $pdo->prepare('DELETE FROM diagnoses WHERE episode_id = ?')->execute([$epId]);
            $pdo->prepare('DELETE FROM episodes WHERE id = ?')->execute([$epId]);
            PatientMatcher::recalculateReadmissionsForPatient($pdo, $patientId);

            $remStmt = $pdo->prepare('SELECT COUNT(*) FROM episodes WHERE patient_id = ?');
            $remStmt->execute([$patientId]);
            $remaining = (int)$remStmt->fetchColumn();

            if ($ownTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return ['patient_id' => $patientId, 'remaining_episodes' => $remaining];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
