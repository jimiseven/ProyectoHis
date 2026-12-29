<?php
/**
 * Filtros compartidos del dashboard y cálculo de diagnósticos frecuentes por paciente y mes.
 */

require_once __DIR__ . '/Helpers.php';

function build_dashboard_filters(array $query): array
{
    $year = $query['year'] ?? '';
    $month = $query['month'] ?? '';
    $monthTo = $query['month_to'] ?? '';
    $status = $query['status'] ?? '';
    $sex = $query['sex'] ?? '';
    $category = $query['category'] ?? '';
    $kw = trim((string)($query['kw'] ?? ''));
    $cardiacOnly = !empty($query['cardiac']);
    $clinicalGroup = trim((string)($query['clinical_group'] ?? ''));
    if ($cardiacOnly && $clinicalGroup === '') {
        $clinicalGroup = 'cardiac';
    }
    $ageMin = (isset($query['age_min']) && trim((string)$query['age_min']) !== '' && is_numeric($query['age_min']))
        ? (string)max(0, (int)$query['age_min']) : '';
    $ageMax = (isset($query['age_max']) && trim((string)$query['age_max']) !== '' && is_numeric($query['age_max']))
        ? (string)max(0, (int)$query['age_max']) : '';
    $losMin = (isset($query['los_min']) && trim((string)$query['los_min']) !== '' && is_numeric($query['los_min']))
        ? (string)max(0, (int)$query['los_min']) : '';
    $losMax = (isset($query['los_max']) && trim((string)$query['los_max']) !== '' && is_numeric($query['los_max']))
        ? (string)max(0, (int)$query['los_max']) : '';
    $originService = trim((string)($query['origin_service'] ?? ''));
    $therapy = trim((string)($query['therapy'] ?? ''));
    $hasAlta = trim((string)($query['has_alta'] ?? ''));

    $where = ['1=1'];
    $params = [];

    if ($year !== '' && ctype_digit((string)$year)) {
        $where[] = 'e.year = ?';
        $params[] = (int)$year;
    }

    $mFromValid = $month !== '' && ctype_digit((string)$month) && (int)$month >= 1 && (int)$month <= 12;
    $mToValid = $monthTo !== '' && ctype_digit((string)$monthTo) && (int)$monthTo >= 1 && (int)$monthTo <= 12;
    if ($mFromValid && $mToValid) {
        $mFrom = (int)$month;
        $mTo = (int)$monthTo;
        if ($mFrom <= $mTo) {
            $where[] = 'e.month BETWEEN ? AND ?';
        } else {
            $where[] = '(e.month >= ? OR e.month <= ?)';
        }
        $params[] = $mFrom;
        $params[] = $mTo;
    } elseif ($mFromValid) {
        $where[] = 'e.month = ?';
        $params[] = (int)$month;
    } elseif ($mToValid) {
        $where[] = 'e.month <= ?';
        $params[] = (int)$monthTo;
    }

    if ($status !== '') {
        $where[] = 'e.stay_status = ?';
        $params[] = $status;
    }
    if ($sex !== '') {
        $where[] = 'p.sex = ?';
        $params[] = $sex;
    }

    if ($clinicalGroup === 'cardiac' || $cardiacOnly) {
        $where[] = 'e.is_cardiac_surgery = 1';
    } elseif ($clinicalGroup === 'neuro_surg') {
        $where[] = 'e.categories_cache LIKE ? AND e.is_postoperative = 1';
        $params[] = '%Neurológico%';
    } elseif ($clinicalGroup === 'neuro_nonsurg') {
        $where[] = 'e.categories_cache LIKE ? AND e.is_postoperative = 0';
        $params[] = '%Neurológico%';
    } elseif ($clinicalGroup === 'neuro_all') {
        $where[] = 'e.categories_cache LIKE ?';
        $params[] = '%Neurológico%';
    } elseif ($clinicalGroup === 'surgical_all') {
        $where[] = 'e.is_postoperative = 1';
    }

    if ($category !== '') {
        $where[] = 'e.categories_cache LIKE ?';
        $params[] = '%' . $category . '%';
    }

    $kwInfo = expand_search_synonyms($kw);

    return [
        'filters' => [
            'year' => $year,
            'month' => $month,
            'month_to' => $monthTo,
            'status' => $status,
            'sex' => $sex,
            'category' => $category,
            'kw' => $kw,
            'cardiac' => $cardiacOnly || ($clinicalGroup === 'cardiac'),
            'clinical_group' => $clinicalGroup,
            'age_min' => $ageMin,
            'age_max' => $ageMax,
            'los_min' => $losMin,
            'los_max' => $losMax,
            'origin_service' => $originService,
            'therapy' => $therapy,
            'has_alta' => $hasAlta,
        ],
        'kw_info' => $kwInfo,
        'whereSql' => implode(' AND ', $where),
        'params' => $params,
    ];
}

function episode_matches_kw(array $ep, array $epDxTexts, array $kwInfo): bool
{
    $terms = $kwInfo['terms'] ?? [];
    if (!$terms) {
        return true;
    }
    if (!empty($kwInfo['include_postop']) && !empty($ep['is_postoperative'])) {
        return true;
    }
    if (identity_matches_kw((string)($ep['canonical_name'] ?? ''), (string)($ep['document_id'] ?? ''), $kwInfo)) {
        return true;
    }
    $clinicalBlob = ($ep['primary_diagnosis'] ?? '') . ' '
        . ($ep['keywords_cache'] ?? '') . ' '
        . ($ep['categories_cache'] ?? '') . ' '
        . ($ep['vasoactives_list'] ?? '') . ' '
        . ($ep['antibiotics_list'] ?? '') . ' '
        . ($ep['sedoanalgesia_list'] ?? '') . ' '
        . ($ep['ventilation_mode'] ?? '') . ' '
        . ($ep['therapies_summary'] ?? '') . ' '
        . implode(' ', $epDxTexts) . ' '
        . mb_substr((string)($ep['clinical_excerpt'] ?? ''), 0, 4000, 'UTF-8');
    return clinical_text_matches_kw($clinicalBlob, $kwInfo);
}

function fetch_filtered_episodes(PDO $pdo, string $whereSql, array $params, array $kwInfo = [], array $extraFilters = []): array
{
    $sql = "
        SELECT e.*, p.canonical_name, p.sex, p.document_id, p.birth_year_est
        FROM episodes e
        JOIN patients p ON p.id = e.patient_id
        WHERE $whereSql
        ORDER BY COALESCE(e.discharge_date, e.admission_date, '1900-01-01') DESC, e.id DESC
    ";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $episodes = $st->fetchAll();

    if ($extraFilters) {
        $episodes = array_values(array_filter(
            $episodes,
            static fn(array $ep): bool => episode_matches_extra_filters($ep, $extraFilters)
        ));
    }

    if (empty($kwInfo['terms']) || !$episodes) {
        return $episodes;
    }

    // Cargar diagnósticos para búsqueda insensible a tildes y con sinónimos (funciona igual en SQLite y MySQL)
    $dxByEp = [];
    $epIds = array_map(static fn(array $e): int => (int)$e['id'], $episodes);
    foreach (array_chunk($epIds, 200) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $dxSt = $pdo->prepare("SELECT episode_id, raw_text FROM diagnoses WHERE episode_id IN ($placeholders)");
        $dxSt->execute($chunk);
        while ($dr = $dxSt->fetch()) {
            $dxByEp[(int)$dr['episode_id']][] = (string)$dr['raw_text'];
        }
    }

    return array_values(array_filter(
        $episodes,
        static fn(array $ep): bool => episode_matches_kw($ep, $dxByEp[(int)$ep['id']] ?? [], $kwInfo)
    ));
}

function dx_matches_kw(string $dxNormOrRaw, array $kwInfo): bool
{
    return clinical_text_matches_kw($dxNormOrRaw, $kwInfo);
}

function dx_matches_clinical_filter(string $dxNorm, string $dxRaw, string $clinicalGroup, string $category, array $catKeywords = []): bool
{
    if ($clinicalGroup === 'neuro_surg' || $clinicalGroup === 'neuro_nonsurg' || $clinicalGroup === 'neuro_all') {
        if (preg_match('/^(INSUFICIENCIA RESPIRATORIA|SINDROME DE DISTRES|NEUMONIA|NEUMONITIS|EDEMA AGUDO DE PULMON|HIPERTENSION ARTERIAL|INSUFICIENCIA CARDIACA|FIBRILACION AURICULAR|REEMPLAZO DE |REVASCULARIZACION|SHOCK|CHOQUE|SEPSIS|ANEMIA|ACIDOSIS|ALCALOSIS|INJURIA RENAL|ENFERMEDAD RENAL|DIABETES|TRASTORNO HIDROELECTROLITICO|HIPOTIROIDISMO|DERRAME PLEURAL|OBESIDAD|CARDIOPATIA)/', $dxNorm)) {
            return false;
        }
        $blob = norm_lower($dxNorm . ' ' . $dxRaw);
        return (bool)preg_match('/(hematoma\s+(subdural|epidural|extradural|intraparenquimatoso|intracerebral|temporal|frontal|parietal)|hemorragia\s+(subaracnoidea|intraparenquimatosa|intraventricular|intracerebral|cerebral|tentorial)|acv|evento\s+cerebrovascular|accidente\s+cerebrovascular|enfermedad\s+cerebrovascular|infarto\s+cerebral|ictus|\btce\b|\btec\b|traumatismo\s+(craneoencefalico|encefalocraneano)|hipertension\s+intracraneal|craneotomia|craniectomia|duroplastia|tumor\s+(cerebral|hipofis|selar)|macroadenoma|transesfenoidal|meningioma|glioma|aneurisma\s+(cerebral|carotid)|clipaje|embolizacion.*aneurisma|derivacion\s+ventricular|ventriculostomia|descompresion\s+neurovascular|estatus\s+epileptico|convulsion|encefalopatia|meningitis|hidrocefalia|fosa\s+posterior|cerebelos|par\s+craneal|neurolog|neuroquirurg)/', $blob);
    }
    if ($clinicalGroup === 'cardiac') {
        $blob = norm_lower($dxNorm . ' ' . $dxRaw);
        return (bool)preg_match('/(reemplazo|recambio|cambio|plastia|revascularizacion|revacularizacion|bypass|by\s*pass|puente|mamaria|safena|cirugia\s+cardiaca|diseccion\s+aortica|aneurisma\s+de\s+aorta|pericardiectomia|comunicacion\s+inter|fallot|shone|intracardiac|valvul|cec|estenosis\s+aortica|insuficiencia\s+(mitral|tricuspide|aortica))/', $blob);
    }
    if ($category !== '' && $catKeywords) {
        $blob = norm_lower($dxNorm . ' ' . $dxRaw);
        foreach ($catKeywords as $k) {
            if ($k !== '' && str_contains($blob, $k)) {
                return true;
            }
        }
        return false;
    }
    return true;
}

function compute_diagnosis_stats(
    PDO $pdo,
    array $episodes,
    string $whereSql,
    array $params,
    array $kwInfo = [],
    bool $includeSecondary = false,
    string $clinicalGroup = '',
    string $category = ''
): array {
    $uniquePatients = [];
    $patientNameMap = [];
    $categoryPatients = [];
    foreach ($episodes as $ep) {
        $pidTmp = (int)$ep['patient_id'];
        $uniquePatients[$pidTmp] = true;
        $patientNameMap[$pidTmp] = (string)$ep['canonical_name'];
        if (!empty($ep['categories_cache'])) {
            foreach (explode(',', (string)$ep['categories_cache']) as $cItem) {
                $cItem = trim($cItem);
                if ($cItem !== '') {
                    $categoryPatients[$cItem][$pidTmp] = true;
                }
            }
        }
    }
    $totalUniquePatients = count($uniquePatients);

    $catKeywords = [];
    if ($category !== '' && $clinicalGroup === '') {
        $krSt = $pdo->prepare('SELECT keywords_text FROM keyword_rules WHERE category_name = ? LIMIT 1');
        $krSt->execute([$category]);
        $kTxt = (string)$krSt->fetchColumn();
        if ($kTxt !== '') {
            $catKeywords = array_values(array_filter(array_map(static fn($x) => norm_lower(trim($x)), explode(',', $kTxt))));
        }
    }

    $monthPrimaryPatients = [];
    $monthUndiagnosed = [];
    $rangeDxPatients = [];
    $rangeDxPatientMonths = [];
    $patientReport = [];
    $patientMonthDxSeen = [];
    $patientMonthPrimaryPicked = [];

    $valveStats = ['total' => 0, 'patient_ids' => [], 'by_type' => [], 'by_position' => []];
    $plastiaStats = ['total' => 0, 'patient_ids' => [], 'by_type' => []];
    $cabgStats = ['total' => 0, 'patient_ids' => [], 'by_bridges' => []];
    $angioStats = ['total' => 0, 'patient_ids' => [], 'by_stents' => []];
    $shockStats = [
        'total' => 0,
        'patient_ids' => [],
        'by_type' => [],
        'main_types' => [],
        'distributivo_subs' => [],
    ];
    $therapyStats = [
        'formal_alta' => [],
        'pending_alta' => [],
        'vaso_pids' => [],
        'vaso_drugs' => [],
        'abx_pids' => [],
        'abx_drugs' => [],
        'sedo_pids' => [],
        'sedo_drugs' => [],
        'vent_pids' => [],
        'vent_modes' => [],
    ];
    $nosocomialPatients = [];

    $perEpDx = [];
    if ($episodes) {
        $epIds = array_map(static fn(array $e): int => (int)$e['id'], $episodes);
        foreach (array_chunk($epIds, 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $dxSt = $pdo->prepare("
                SELECT episode_id, phase, raw_text
                FROM diagnoses
                WHERE episode_id IN ($placeholders)
                ORDER BY episode_id ASC, CASE WHEN phase = 'DISCHARGE' THEN 0 ELSE 1 END, id ASC
            ");
            $dxSt->execute($chunk);
            while ($dr = $dxSt->fetch()) {
                $lbl = normalize_dx_stat_label($dr['raw_text']);
                if ($lbl === null) {
                    continue;
                }
                $epId = (int)$dr['episode_id'];
                $phase = $dr['phase'] === 'ADMISSION' ? 'ADMISSION' : 'DISCHARGE';
                $perEpDx[$epId][$phase][] = ['label' => $lbl, 'raw' => (string)$dr['raw_text']];
            }
        }
    }

    $hasKw = !empty($kwInfo['terms']);

    foreach ($episodes as $ep) {
        $epId = (int)$ep['id'];
        $patId = (int)$ep['patient_id'];
        $ym = ($ep['year'] && $ep['month'])
            ? sprintf('%04d-%02d', (int)$ep['year'], (int)$ep['month'])
            : 'SIN-FECHA';

        $admItems = $perEpDx[$epId]['ADMISSION'] ?? [];
        $disItems = $perEpDx[$epId]['DISCHARGE'] ?? [];

        // Estadísticas V2: Control de Altas y Soporte/Indicaciones
        if (!empty($ep['has_formal_alta'])) {
            $therapyStats['formal_alta'][$patId] = true;
        } else {
            $therapyStats['pending_alta'][$patId] = true;
        }
        if (!empty($ep['has_vasoactives'])) {
            $therapyStats['vaso_pids'][$patId] = true;
            foreach (explode(',', (string)($ep['vasoactives_list'] ?? '')) as $drg) {
                $drg = trim($drg);
                if ($drg !== '') $therapyStats['vaso_drugs'][$drg][$patId] = true;
            }
        }
        if (!empty($ep['has_antibiotics'])) {
            $therapyStats['abx_pids'][$patId] = true;
            foreach (explode(',', (string)($ep['antibiotics_list'] ?? '')) as $drg) {
                $drg = trim($drg);
                if ($drg !== '') $therapyStats['abx_drugs'][$drg][$patId] = true;
            }
        }
        if (!empty($ep['has_sedoanalgesia'])) {
            $therapyStats['sedo_pids'][$patId] = true;
            foreach (explode(',', (string)($ep['sedoanalgesia_list'] ?? '')) as $drg) {
                $drg = trim($drg);
                if ($drg !== '') $therapyStats['sedo_drugs'][$drg][$patId] = true;
            }
        }
        if (!empty($ep['has_mechanical_vent'])) {
            $therapyStats['vent_pids'][$patId] = true;
        }
        $vMode = trim((string)($ep['ventilation_mode'] ?? ''));
        if ($vMode !== '') {
            $therapyStats['vent_modes'][$vMode][$patId] = true;
        }

        // Respaldo con primary_diagnosis si no hubo filas estructuradas
        if (!$admItems && !$disItems) {
            $fb = normalize_dx_stat_label($ep['primary_diagnosis'] ?? null);
            if ($fb !== null) {
                $disItems[] = ['label' => $fb, 'raw' => (string)$ep['primary_diagnosis']];
            }
        }

        // V2: Priorizar diagnósticos de Nota de Alta/Defunción (DISCHARGE), respaldando con Admisión si no hay Alta o para procedimientos quirúrgicos mayores
        $allItems = array_merge($disItems, $admItems);
        $disHasSurgery = false;
        foreach ($disItems as $it) {
            if (dx_priority_rank($it['label']) <= 10) {
                $disHasSurgery = true;
                break;
            }
        }
        $promoted = [];
        if (!$disHasSurgery) {
            foreach ($admItems as $it) {
                if (dx_priority_rank($it['label']) <= 10) {
                    $promoted[] = $it;
                }
            }
        }

        // Observación 3b: capturar neumonía intrahospitalaria / nosocomial / broncoaspiración también del egreso
        $nosocomialItems = [];
        foreach ($allItems as $it) {
            if (preg_match('/(INTRAHOSPITALARIA|NOSOCOMIAL|BRONCOASPIRACION)/', $it['label'])) {
                $nosocomialPatients[$it['label']][$patId] = true;
                $nosocomialItems[] = $it;
            }
        }

        // Tomar los 3 primeros diagnósticos de la Nota de Alta (respaldo Admisión) + procedimientos promovidos + complicaciones nosocomiales
        $basePrimary = $disItems ? array_slice($disItems, 0, 3) : array_slice($admItems, 0, 3);
        $candidatePool = array_merge($promoted, $basePrimary, $nosocomialItems);
        if (!$candidatePool) {
            // Último intento sobre todas las filas válidas antes de marcar sin diagnóstico
            $candidatePool = array_slice($allItems, 0, 3);
        }

        // Deduplicar candidatos en el episodio manteniendo el mejor orden
        $dedupPool = [];
        $seenLbl = [];
        foreach ($candidatePool as $it) {
            if (!isset($seenLbl[$it['label']])) {
                $seenLbl[$it['label']] = true;
                $dedupPool[] = $it;
            }
        }

        // Separar principales vs secundarios
        $principals = array_values(array_filter($dedupPool, static fn(array $x): bool => !is_secondary_dx($x['label'])));
        $selectedForStats = $includeSecondary ? $dedupPool : ($principals ?: $dedupPool);

        // Si hay búsqueda o filtro clínico específico, restringir diagnósticos del Top 10 al filtro correspondiente
        if ($clinicalGroup !== '' || ($category !== '' && $catKeywords)) {
            $filteredByGroup = array_values(array_filter(
                $selectedForStats,
                static fn(array $x): bool => dx_matches_clinical_filter($x['label'], $x['raw'], $clinicalGroup, $category, $catKeywords)
            ));
            // Respaldo: si las 3 primeras de admisión no contenían la patología del grupo filtrado, buscar en todo el episodio
            if (!$filteredByGroup) {
                $seenFallback = [];
                foreach ($allItems as $it) {
                    if (!$includeSecondary && is_secondary_dx($it['label'])) {
                        continue;
                    }
                    if (!isset($seenFallback[$it['label']]) && dx_matches_clinical_filter($it['label'], $it['raw'], $clinicalGroup, $category, $catKeywords)) {
                        $seenFallback[$it['label']] = true;
                        $filteredByGroup[] = $it;
                    }
                }
            }
            $selectedForStats = $filteredByGroup;
        }
        if ($hasKw) {
            $kwMatched = array_values(array_filter(
                $allItems,
                static fn(array $x): bool => dx_matches_kw($x['label'] . ' ' . $x['raw'], $kwInfo)
            ));
            if ($kwMatched) {
                $selectedForStats = [];
                $seenKw = [];
                foreach ($kwMatched as $it) {
                    if (!isset($seenKw[$it['label']])) {
                        $seenKw[$it['label']] = true;
                        $selectedForStats[] = $it;
                    }
                }
            } else {
                $matchedByIdentity = identity_matches_kw((string)($ep['canonical_name'] ?? ''), (string)($ep['document_id'] ?? ''), $kwInfo);
                if (!$matchedByIdentity) {
                    if (($kwInfo['mode'] ?? '') === 'shock') {
                        $fbShockText = ($ep['primary_diagnosis'] ?? '') . ' '
                            . ($ep['keywords_cache'] ?? '') . ' '
                            . mb_substr((string)($ep['clinical_excerpt'] ?? ''), 0, 4000, 'UTF-8');
                        $fbShockFlat = classify_shock_types($fbShockText);
                        $selectedForStats = [];
                        foreach ($fbShockFlat as $stLbl) {
                            $normLbl = normalize_dx_stat_label($stLbl) ?? mb_strtoupper(remove_accents($stLbl), 'UTF-8');
                            $selectedForStats[] = ['label' => $normLbl, 'raw' => $stLbl];
                        }
                    } elseif (empty($kwInfo['include_postop'])) {
                        // Búsqueda clínica activa sin diagnóstico coincidente: evitar mostrar diagnósticos no relacionados
                        $selectedForStats = [];
                    }
                }
            }
        }

        // Sub-estadísticas cardíacas y Shock (antes de descartar episodios sin diagnóstico en Top 10)
        $epRawBlob = ($ep['primary_diagnosis'] ?? '') . ' ' . ($ep['keywords_cache'] ?? '') . ' ' . implode(' ', array_column($allItems, 'raw'));
        $epLowBlob = norm_lower($epRawBlob);
        $vAttr = classify_valve_attributes($epRawBlob);
        if ($vAttr['is_replacement']) {
            $valveStats['total']++;
            $valveStats['patient_ids'][$patId] = true;
            $valveStats['by_type'][$vAttr['type']][$patId] = true;
            $valveStats['by_position'][$vAttr['position']][$patId] = true;
        }
        if ($vAttr['is_plastia']) {
            $plastiaStats['total']++;
            $plastiaStats['patient_ids'][$patId] = true;
            foreach ($vAttr['plastia_labels'] as $pLbl) {
                $plastiaStats['by_type'][$pLbl][$patId] = true;
            }
        }
        if (preg_match('/(revascularizacion|revacularizacion|bypass|by\s*pass\s*(?:aorto\s*coronario|coronario)|puente\s+(?:arterial|venoso|aortocoronario))/', $epLowBlob)) {
            $bridges = extract_cabg_bridges($epRawBlob);
            $cabgStats['total']++;
            $cabgStats['patient_ids'][$patId] = true;
            $cabgStats['by_bridges'][$bridges][$patId] = true;
        }
        if (preg_match('/(angioplastia|postangioplastia|post\s+angioplastia|\bstent\b)/', $epLowBlob)) {
            $stents = extract_stent_count($epRawBlob);
            $angioStats['total']++;
            $angioStats['patient_ids'][$patId] = true;
            $angioStats['by_stents'][$stents][$patId] = true;
        }
        $shockBlob = $epRawBlob;
        $shockHier = classify_shock_hierarchy($shockBlob);
        if (!$shockHier['matched'] && ($kwInfo['mode'] ?? '') === 'shock' && !empty($ep['clinical_excerpt'])) {
            $shockHier = classify_shock_hierarchy($shockBlob . ' ' . mb_substr((string)$ep['clinical_excerpt'], 0, 4000, 'UTF-8'));
        }
        if ($shockHier['matched']) {
            $shockStats['total']++;
            $shockStats['patient_ids'][$patId] = true;
            foreach ($shockHier['main'] as $mType) {
                $shockStats['main_types'][$mType][$patId] = true;
                if ($mType !== 'Shock Distributivo') {
                    $shockStats['by_type'][$mType][$patId] = true;
                }
            }
            foreach ($shockHier['distributivo_subs'] as $dSub) {
                $shockStats['distributivo_subs'][$dSub][$patId] = true;
                $shockStats['by_type'][$dSub][$patId] = true;
            }
        }

        if (!$selectedForStats) {
            if ($ym !== 'SIN-FECHA' && $clinicalGroup === '' && $category === '') {
                $monthUndiagnosed[$ym][$patId] = $ep['canonical_name'];
            }
            continue;
        }

        // Ordenar candidatos del episodio por prioridad clínica
        usort($selectedForStats, static function (array $a, array $b): int {
            return dx_priority_rank($a['label']) <=> dx_priority_rank($b['label']);
        });

        // 1 patología principal única por paciente por mes para el gráfico mensual (evita contar 1 paciente como 3)
        if ($ym !== 'SIN-FECHA') {
            $valveProcs = [];
            foreach ($selectedForStats as $it) {
                if (in_array($it['label'], ['REEMPLAZO DE VALVULA AORTICA', 'REEMPLAZO DE VALVULA MITRAL', 'PLASTIA VALVULAR'], true)) {
                    $valveProcs[] = $it['label'];
                }
            }
            $primaryForMonth = count($valveProcs) >= 2
                ? 'CIRUGIA VALVULAR COMBINADA (' . count($valveProcs) . ' PROC.)'
                : $selectedForStats[0]['label'];

            $pmKeySingle = $patId . '|' . $ym;
            if (!isset($patientMonthPrimaryPicked[$pmKeySingle]) || dx_priority_rank($primaryForMonth) < dx_priority_rank($patientMonthPrimaryPicked[$pmKeySingle])) {
                if (isset($patientMonthPrimaryPicked[$pmKeySingle])) {
                    unset($monthPrimaryPatients[$ym][$patientMonthPrimaryPicked[$pmKeySingle]][$patId]);
                }
                $patientMonthPrimaryPicked[$pmKeySingle] = $primaryForMonth;
                $monthPrimaryPatients[$ym][$primaryForMonth][$patId] = true;
            }
        }

        // Registrar para Top 10 e Informe completo (1 por diagnóstico/mes/paciente)
        $admDate = !empty($ep['admission_date']) ? (string)$ep['admission_date'] : '';
        $sortDate = $admDate !== '' ? $admDate : ($ym !== 'SIN-FECHA' ? $ym . '-01' : '9999-12-31');

        foreach ($selectedForStats as $it) {
            $lbl = $it['label'];
            $pmKey = $patId . '|' . $ym . '|' . $lbl;
            if (!isset($patientMonthDxSeen[$pmKey])) {
                $patientMonthDxSeen[$pmKey] = true;
                $rangeDxPatients[$lbl][$patId] = true;
                $rangeDxPatientMonths[$lbl][$patId . '|' . $ym] = true;
                if (!isset($patientReport[$patId])) {
                    $patientReport[$patId] = [
                        'patient_id' => $patId,
                        'canonical_name' => $ep['canonical_name'],
                        'document_id' => $ep['document_id'],
                        'sex' => $ep['sex'],
                        'months' => [],
                        'admission_dates' => [],
                        'dx_dates' => [],
                        'diagnoses' => [],
                        'by_month' => [],
                        'by_month_dates' => [],
                    ];
                }
                $patientReport[$patId]['months'][$ym] = true;
                $patientReport[$patId]['diagnoses'][$lbl] = true;
                $patientReport[$patId]['by_month'][$ym][$lbl] = true;
                if ($admDate !== '') {
                    $patientReport[$patId]['admission_dates'][$admDate] = true;
                    $patientReport[$patId]['by_month_dates'][$ym][$admDate] = true;
                }
                if (!isset($patientReport[$patId]['dx_dates'][$lbl]) || strcmp($sortDate, $patientReport[$patId]['dx_dates'][$lbl]['sort_date']) < 0) {
                    $patientReport[$patId]['dx_dates'][$lbl] = [
                        'sort_date' => $sortDate,
                        'ym' => $ym,
                        'adm_date' => $admDate,
                    ];
                }
            }
        }
    }

    $patientsWithDxCount = count($patientReport);

    $rankedDx = [];
    foreach ($rangeDxPatients as $dxName => $pats) {
        $patCnt = count($pats);
        $pmCnt = count($rangeDxPatientMonths[$dxName] ?? []);
        $rankedDx[] = [
            'dx' => $dxName,
            'patients' => $patCnt,
            'patient_months' => $pmCnt,
            'priority' => dx_priority_rank($dxName),
            'is_secondary' => is_secondary_dx($dxName),
            'pct' => $totalUniquePatients > 0 ? round(($patCnt / $totalUniquePatients) * 100, 1) : 0.0,
        ];
    }
    usort($rankedDx, static function (array $a, array $b): int {
        return ($b['patients'] <=> $a['patients'])
            ?: ($a['priority'] <=> $b['priority'])
            ?: ($b['patient_months'] <=> $a['patient_months'])
            ?: strcmp($a['dx'], $b['dx']);
    });

    $patientsList = [];
    foreach ($patientReport as $pRow) {
        $months = array_keys($pRow['months']);
        sort($months);
        $admDates = array_keys($pRow['admission_dates']);
        sort($admDates);
        $dxs = array_keys($pRow['diagnoses']);
        sort($dxs);
        $byMonth = [];
        $byMonthDates = [];
        foreach ($months as $ym) {
            $list = array_keys($pRow['by_month'][$ym] ?? []);
            usort($list, static fn(string $a, string $b): int => dx_priority_rank($a) <=> dx_priority_rank($b) ?: strcmp($a, $b));
            $byMonth[$ym] = $list;
            $mDates = array_keys($pRow['by_month_dates'][$ym] ?? []);
            sort($mDates);
            $byMonthDates[$ym] = $mDates;
        }
        $firstYm = $months[0] ?? 'SIN-FECHA';
        $firstAdmDate = $admDates[0] ?? '';
        $sortDate = $firstAdmDate !== '' ? $firstAdmDate : ($firstYm !== 'SIN-FECHA' ? $firstYm . '-01' : '9999-12-31');

        $patientsList[] = [
            'patient_id' => $pRow['patient_id'],
            'canonical_name' => $pRow['canonical_name'],
            'document_id' => $pRow['document_id'],
            'sex' => $pRow['sex'],
            'months' => $months,
            'admission_dates' => $admDates,
            'first_admission_date' => $firstAdmDate,
            'first_ym' => $firstYm,
            'sort_date' => $sortDate,
            'dx_dates' => $pRow['dx_dates'],
            'diagnoses' => $dxs,
            'by_month' => $byMonth,
            'by_month_dates' => $byMonthDates,
        ];
    }
    usort($patientsList, static fn(array $a, array $b): int => strcmp($a['sort_date'], $b['sort_date']) ?: strcmp($a['canonical_name'], $b['canonical_name']));

    $finalizeStatMap = static function (array $bucket): array {
        $out = [];
        foreach ($bucket as $k => $pids) {
            $out[$k] = ['count' => count($pids), 'pids' => array_keys($pids)];
        }
        uasort($out, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        return $out;
    };

    $shockHierarchy = [];
    $shockMainOrder = ['Shock Cardiogénico', 'Shock Hipovolémico', 'Shock Distributivo', 'Shock Obstructivo'];
    $distSubOrder = ['Shock Séptico', 'Shock Anafiláctico', 'Shock Neurogénico', 'Shock Vasopléjico'];
    foreach ($shockMainOrder as $mLbl) {
        $mPids = array_keys($shockStats['main_types'][$mLbl] ?? []);
        $subs = [];
        if ($mLbl === 'Shock Distributivo') {
            foreach ($distSubOrder as $sLbl) {
                $sPids = array_keys($shockStats['distributivo_subs'][$sLbl] ?? []);
                $subs[] = ['label' => $sLbl, 'count' => count($sPids), 'pids' => $sPids];
            }
            if (!empty($shockStats['distributivo_subs']['Distributivo (Otro / No esp.)'])) {
                $oPids = array_keys($shockStats['distributivo_subs']['Distributivo (Otro / No esp.)']);
                $subs[] = ['label' => 'Distributivo (Otro / No esp.)', 'count' => count($oPids), 'pids' => $oPids];
            }
        }
        $shockHierarchy[] = [
            'label' => $mLbl,
            'count' => count($mPids),
            'pids' => $mPids,
            'subtypes' => $subs,
        ];
    }
    foreach (['Shock Mixto (Sin subtipo)', 'Shock (No especificado)'] as $extraLbl) {
        if (!empty($shockStats['main_types'][$extraLbl])) {
            $ePids = array_keys($shockStats['main_types'][$extraLbl]);
            $shockHierarchy[] = [
                'label' => $extraLbl,
                'count' => count($ePids),
                'pids' => $ePids,
                'subtypes' => [],
            ];
        }
    }

    return [
        'total_unique_patients' => $totalUniquePatients,
        'patients_with_dx_count' => $patientsWithDxCount,
        'total_patient_month_dx' => count($patientMonthDxSeen),
        'ranked_dx' => $rankedDx,
        'month_dx_patients' => $monthPrimaryPatients,
        'month_undiagnosed' => $monthUndiagnosed,
        'patients_list' => $patientsList,
        'valve_stats' => [
            'total' => $valveStats['total'],
            'pids' => array_keys($valveStats['patient_ids']),
            'by_type' => $finalizeStatMap($valveStats['by_type']),
            'by_position' => $finalizeStatMap($valveStats['by_position']),
        ],
        'plastia_stats' => [
            'total' => $plastiaStats['total'],
            'pids' => array_keys($plastiaStats['patient_ids']),
            'by_type' => $finalizeStatMap($plastiaStats['by_type']),
        ],
        'cabg_stats' => [
            'total' => $cabgStats['total'],
            'pids' => array_keys($cabgStats['patient_ids']),
            'by_bridges' => $finalizeStatMap($cabgStats['by_bridges']),
        ],
        'angio_stats' => [
            'total' => $angioStats['total'],
            'pids' => array_keys($angioStats['patient_ids']),
            'by_stents' => $finalizeStatMap($angioStats['by_stents']),
        ],
        'shock_stats' => [
            'total' => $shockStats['total'],
            'pids' => array_keys($shockStats['patient_ids']),
            'by_type' => $finalizeStatMap($shockStats['by_type']),
            'hierarchy' => $shockHierarchy,
        ],
        'patient_names' => $patientNameMap,
        'category_patients' => array_map(static fn(array $pMap): array => array_keys($pMap), $categoryPatients),
        'nosocomial_stats' => array_map('count', $nosocomialPatients),
        'therapy_stats' => [
            'formal_alta' => ['count' => count($therapyStats['formal_alta']), 'pids' => array_keys($therapyStats['formal_alta'])],
            'pending_alta' => ['count' => count($therapyStats['pending_alta']), 'pids' => array_keys($therapyStats['pending_alta'])],
            'vasoactives' => ['count' => count($therapyStats['vaso_pids']), 'pids' => array_keys($therapyStats['vaso_pids']), 'by_drug' => $finalizeStatMap($therapyStats['vaso_drugs'])],
            'antibiotics' => ['count' => count($therapyStats['abx_pids']), 'pids' => array_keys($therapyStats['abx_pids']), 'by_drug' => $finalizeStatMap($therapyStats['abx_drugs'])],
            'sedoanalgesia' => ['count' => count($therapyStats['sedo_pids']), 'pids' => array_keys($therapyStats['sedo_pids']), 'by_drug' => $finalizeStatMap($therapyStats['sedo_drugs'])],
            'ventilation' => ['count' => count($therapyStats['vent_pids']), 'pids' => array_keys($therapyStats['vent_pids']), 'by_mode' => $finalizeStatMap($therapyStats['vent_modes'])],
        ],
    ];
}

function build_top_dx_for_month_map(array $dxMap, int $totalPatients, int $limit = 3, array $patientNames = []): array
{
    $list = [];
    foreach ($dxMap as $dxName => $pats) {
        $cnt = count($pats);
        if ($cnt <= 0) {
            continue;
        }
        $pids = array_keys($pats);
        $pDetails = [];
        foreach ($pids as $pid) {
            $pDetails[] = [
                'id' => (int)$pid,
                'name' => $patientNames[(int)$pid] ?? ('Paciente #' . $pid),
            ];
        }
        $list[] = [
            'dx' => $dxName,
            'patients' => $cnt,
            'pids' => $pids,
            'patients_list' => $pDetails,
            'priority' => dx_priority_rank($dxName),
            'pct' => $totalPatients > 0 ? round(($cnt / $totalPatients) * 100, 1) : 0.0,
        ];
    }
    usort($list, static function (array $a, array $b): int {
        return ($b['patients'] <=> $a['patients'])
            ?: ($a['priority'] <=> $b['priority'])
            ?: strcmp($a['dx'], $b['dx']);
    });
    return array_slice($list, 0, $limit);
}

function describe_active_filters(array $f, array $rawGet = [], string $baseFile = 'index.php'): array
{
    $parts = [];
    $chips = [];

    $makeRemoveUrl = static function (array $keys) use ($rawGet, $baseFile): string {
        $copy = $rawGet;
        unset($copy['export']);
        foreach ($keys as $k) {
            unset($copy[$k]);
        }
        if (in_array('clinical_group', $keys, true)) {
            unset($copy['cardiac']);
        }
        return $baseFile . ($copy ? '?' . http_build_query($copy) : '');
    };

    $year = (string)($f['year'] ?? '');
    $month = (string)($f['month'] ?? '');
    $monthTo = (string)($f['month_to'] ?? '');
    if ($year !== '') {
        $parts[] = 'Año ' . $year;
        $chips[] = ['label' => 'Año: ' . $year, 'url' => $makeRemoveUrl(['year'])];
    }
    if ($month !== '' && $monthTo !== '') {
        $lbl = month_name_es((int)$month) . ' a ' . month_name_es((int)$monthTo);
        $parts[] = $lbl;
        $chips[] = ['label' => 'Rango: ' . $lbl, 'url' => $makeRemoveUrl(['month', 'month_to'])];
    } elseif ($month !== '') {
        $lbl = month_name_es((int)$month);
        $parts[] = 'Mes: ' . $lbl;
        $chips[] = ['label' => 'Mes: ' . $lbl, 'url' => $makeRemoveUrl(['month'])];
    } elseif ($monthTo !== '') {
        $lbl = 'Hasta ' . month_name_es((int)$monthTo);
        $parts[] = $lbl;
        $chips[] = ['label' => $lbl, 'url' => $makeRemoveUrl(['month_to'])];
    }

    $groupMap = [
        'cardiac' => 'Solo Cirugía Cardíaca',
        'neuro_surg' => 'Neurológicos Quirúrgicos',
        'neuro_nonsurg' => 'Neurológicos No Quirúrgicos',
        'neuro_all' => 'Neurológicos (Todos)',
        'surgical_all' => 'Todos los Quirúrgicos',
    ];
    $cg = (string)($f['clinical_group'] ?? '');
    if ($cg !== '' && isset($groupMap[$cg])) {
        $parts[] = $groupMap[$cg];
        $chips[] = ['label' => 'Grupo: ' . $groupMap[$cg], 'url' => $makeRemoveUrl(['clinical_group'])];
    }

    $alert = (string)($f['alert'] ?? '');
    if ($alert !== '') {
        $alertLbl = $alert === 'DEFUNCION' ? 'Fallecido' : ($alert === 'CARDIAC' ? 'Cirugía Cardíaca' : ($alert === 'NEURO_SURG' ? 'Neurológico Quirúrgico' : ($alert === 'NEURO_NONSURG' ? 'Neurológico No Quirúrgico' : $alert)));
        $parts[] = 'Alerta: ' . $alertLbl;
        $chips[] = ['label' => 'Alerta: ' . $alertLbl, 'url' => $makeRemoveUrl(['alert'])];
    }

    $kw = trim((string)($f['kw'] ?? ($f['q'] ?? '')));
    if ($kw !== '') {
        $kwKey = isset($f['q']) ? 'q' : 'kw';
        $parts[] = 'Búsqueda: "' . $kw . '"';
        $chips[] = ['label' => 'Búsqueda: ' . $kw, 'url' => $makeRemoveUrl([$kwKey])];
    }

    if (!empty($f['status'])) {
        $parts[] = 'Estado: ' . $f['status'];
        $chips[] = ['label' => 'Estado: ' . $f['status'], 'url' => $makeRemoveUrl(['status'])];
    }
    if (!empty($f['category'])) {
        $parts[] = 'Categoría: ' . $f['category'];
        $chips[] = ['label' => 'Categoría: ' . $f['category'], 'url' => $makeRemoveUrl(['category'])];
    }
    if (!empty($f['sex'])) {
        $sexLbl = $f['sex'] === 'F' ? 'Femenino' : 'Masculino';
        $parts[] = 'Sexo: ' . $sexLbl;
        $chips[] = ['label' => 'Sexo: ' . $sexLbl, 'url' => $makeRemoveUrl(['sex'])];
    }
    $ageMinF = (string)($f['age_min'] ?? '');
    $ageMaxF = (string)($f['age_max'] ?? '');
    if ($ageMinF !== '' || $ageMaxF !== '') {
        $aLbl = ($ageMinF !== '' && $ageMaxF !== '') ? "{$ageMinF}–{$ageMaxF} años" : ($ageMinF !== '' ? "≥ {$ageMinF} años" : "≤ {$ageMaxF} años");
        $parts[] = 'Edad: ' . $aLbl;
        $chips[] = ['label' => 'Edad: ' . $aLbl, 'url' => $makeRemoveUrl(['age_min', 'age_max'])];
    }
    $losMinF = (string)($f['los_min'] ?? '');
    $losMaxF = (string)($f['los_max'] ?? '');
    if ($losMinF !== '' || $losMaxF !== '') {
        $lLbl = ($losMinF !== '' && $losMaxF !== '') ? "{$losMinF}–{$losMaxF} días" : ($losMinF !== '' ? "≥ {$losMinF} días" : "≤ {$losMaxF} días");
        $parts[] = 'Estadía UTI: ' . $lLbl;
        $chips[] = ['label' => 'Estadía: ' . $lLbl, 'url' => $makeRemoveUrl(['los_min', 'los_max'])];
    }
    if (!empty($f['origin_service'])) {
        $parts[] = 'Procedencia: ' . $f['origin_service'];
        $chips[] = ['label' => 'Procedencia: ' . $f['origin_service'], 'url' => $makeRemoveUrl(['origin_service'])];
    }
    if (!empty($f['has_alta'])) {
        $haLbl = $f['has_alta'] === 'formal' ? 'Con Nota Alta formal' : 'Sin Nota Alta formal';
        $parts[] = 'Control Alta: ' . $haLbl;
        $chips[] = ['label' => $haLbl, 'url' => $makeRemoveUrl(['has_alta'])];
    }
    $thOpt = therapy_filter_options();
    if (!empty($f['therapy']) && isset($thOpt[$f['therapy']])) {
        $parts[] = 'Soporte: ' . $thOpt[$f['therapy']];
        $chips[] = ['label' => 'Soporte: ' . $thOpt[$f['therapy']], 'url' => $makeRemoveUrl(['therapy'])];
    }
    if (!empty($f['repeats'])) {
        $parts[] = 'Solo Repetidos (≥ 2 ingresos)';
        $chips[] = ['label' => 'Solo Repetidos', 'url' => $makeRemoveUrl(['repeats'])];
    }

    return [
        'summary' => $parts ? implode(' · ', $parts) : 'Todos los registros (sin filtros)',
        'chips' => $chips,
    ];
}
