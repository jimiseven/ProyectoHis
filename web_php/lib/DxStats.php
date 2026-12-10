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
    if ($cardiacOnly) {
        $where[] = 'e.is_cardiac_surgery = 1';
    }
    if ($category !== '') {
        $where[] = 'e.categories_cache LIKE ?';
        $params[] = '%' . $category . '%';
    }
    if ($kw !== '') {
        $kwNorm = '%' . norm_lower($kw) . '%';
        $where[] = '(LOWER(COALESCE(e.primary_diagnosis,"")) LIKE ? OR LOWER(COALESCE(e.keywords_cache,"")) LIKE ? OR LOWER(p.canonical_name) LIKE ?)';
        $params[] = $kwNorm;
        $params[] = $kwNorm;
        $params[] = $kwNorm;
    }

    return [
        'filters' => [
            'year' => $year,
            'month' => $month,
            'month_to' => $monthTo,
            'status' => $status,
            'sex' => $sex,
            'category' => $category,
            'kw' => $kw,
            'cardiac' => $cardiacOnly,
        ],
        'whereSql' => implode(' AND ', $where),
        'params' => $params,
    ];
}

function fetch_filtered_episodes(PDO $pdo, string $whereSql, array $params): array
{
    $sql = "
        SELECT e.*, p.canonical_name, p.sex, p.document_id
        FROM episodes e
        JOIN patients p ON p.id = e.patient_id
        WHERE $whereSql
        ORDER BY COALESCE(e.admission_date, '1900-01-01') DESC, e.id DESC
    ";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function compute_diagnosis_stats(PDO $pdo, array $episodes, string $whereSql, array $params): array
{
    $uniquePatients = [];
    $epIndex = [];
    foreach ($episodes as $ep) {
        $epId = (int)$ep['id'];
        $patId = (int)$ep['patient_id'];
        $uniquePatients[$patId] = true;
        $epIndex[$epId] = $ep;
    }
    $totalUniquePatients = count($uniquePatients);

    $monthDxPatients = [];
    $rangeDxPatients = [];
    $rangeDxPatientMonths = [];
    $episodesWithDx = [];
    $patientReport = [];
    $patientMonthDxSeen = [];

    $recordDx = static function (int $patId, array $epRow, string $lbl) use (
        &$monthDxPatients,
        &$rangeDxPatients,
        &$rangeDxPatientMonths,
        &$patientReport,
        &$patientMonthDxSeen
    ): void {
        $ym = ($epRow['year'] && $epRow['month'])
            ? sprintf('%04d-%02d', (int)$epRow['year'], (int)$epRow['month'])
            : 'SIN-FECHA';

        $pmKey = $patId . '|' . $ym . '|' . $lbl;
        if (!isset($patientMonthDxSeen[$pmKey])) {
            $patientMonthDxSeen[$pmKey] = true;
            $rangeDxPatients[$lbl][$patId] = true;
            $rangeDxPatientMonths[$lbl][$patId . '|' . $ym] = true;
            if ($ym !== 'SIN-FECHA') {
                $monthDxPatients[$ym][$lbl][$patId] = true;
            }
            if (!isset($patientReport[$patId])) {
                $patientReport[$patId] = [
                    'patient_id' => $patId,
                    'canonical_name' => $epRow['canonical_name'],
                    'document_id' => $epRow['document_id'],
                    'sex' => $epRow['sex'],
                    'months' => [],
                    'admission_dates' => [],
                    'dx_dates' => [],
                    'diagnoses' => [],
                    'by_month' => [],
                    'by_month_dates' => [],
                ];
            }
            $admDate = !empty($epRow['admission_date']) ? (string)$epRow['admission_date'] : '';
            $sortDate = $admDate !== '' ? $admDate : ($ym !== 'SIN-FECHA' ? $ym . '-01' : '9999-12-31');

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
    };

    if ($episodes) {
        $dxSt = $pdo->prepare("
            SELECT e.id AS episode_id, d.phase, d.raw_text
            FROM episodes e
            JOIN patients p ON p.id = e.patient_id
            JOIN diagnoses d ON d.episode_id = e.id
            WHERE $whereSql
            ORDER BY e.id ASC, CASE WHEN d.phase = 'ADMISSION' THEN 0 ELSE 1 END, d.id ASC
        ");
        $dxSt->execute($params);
        $perEpDx = [];
        while ($dr = $dxSt->fetch()) {
            $lbl = normalize_dx_stat_label($dr['raw_text']);
            if ($lbl === null) {
                continue;
            }
            $epId = (int)$dr['episode_id'];
            $phase = $dr['phase'] === 'ADMISSION' ? 'ADMISSION' : 'DISCHARGE';
            $perEpDx[$epId][$phase][] = $lbl;
        }

        // Por cada episodio: tomar los primeros 3 diagnósticos válidos de Admisión (respaldo Egreso/principal si falta Admisión)
        foreach ($episodes as $ep) {
            $epId = (int)$ep['id'];
            $patId = (int)$ep['patient_id'];
            $admList = $perEpDx[$epId]['ADMISSION'] ?? [];
            $disList = $perEpDx[$epId]['DISCHARGE'] ?? [];
            $chosen = $admList ? array_slice($admList, 0, 3) : ($disList ? array_slice($disList, 0, 3) : []);
            if (!$chosen) {
                $fallback = normalize_dx_stat_label($ep['primary_diagnosis'] ?? null);
                if ($fallback !== null) {
                    $chosen = [$fallback];
                }
            }
            foreach ($chosen as $lbl) {
                $episodesWithDx[$epId] = true;
                $recordDx($patId, $ep, $lbl);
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
            'pct' => $totalUniquePatients > 0 ? round(($patCnt / $totalUniquePatients) * 100, 1) : 0.0,
        ];
    }
    usort($rankedDx, static function (array $a, array $b): int {
        return ($b['patients'] <=> $a['patients'])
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
            sort($list);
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

    return [
        'total_unique_patients' => $totalUniquePatients,
        'patients_with_dx_count' => $patientsWithDxCount,
        'total_patient_month_dx' => count($patientMonthDxSeen),
        'ranked_dx' => $rankedDx,
        'month_dx_patients' => $monthDxPatients,
        'patients_list' => $patientsList,
    ];
}

function build_top_dx_for_month_map(array $dxMap, int $totalPatients, int $limit = 3): array
{
    $list = [];
    foreach ($dxMap as $dxName => $pats) {
        $cnt = count($pats);
        $list[] = [
            'dx' => $dxName,
            'patients' => $cnt,
            'pct' => $totalPatients > 0 ? round(($cnt / $totalPatients) * 100, 1) : 0.0,
        ];
    }
    usort($list, static function (array $a, array $b): int {
        return ($b['patients'] <=> $a['patients']) ?: strcmp($a['dx'], $b['dx']);
    });
    return array_slice($list, 0, $limit);
}
