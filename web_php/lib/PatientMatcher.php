<?php
/**
 * Resolución de identidad de pacientes en BD y recálculo de reingresos cronológicos.
 */

require_once __DIR__ . '/Helpers.php';

class PatientMatcher
{
    public static function matchScore(string $nameA, string $nameB): array
    {
        $tokA = phonetic_tokens($nameA);
        $tokB = phonetic_tokens($nameB);
        if (!$tokA || !$tokB) {
            return [0.0, 'NONE'];
        }
        if ($tokA === $tokB) {
            return [1.0, 'EXACT_PHONETIC'];
        }
        $keyA = implode(' ', $tokA);
        $keyB = implode(' ', $tokB);
        similar_text($keyA, $keyB, $pct);
        $ratio = $pct / 100.0;

        $common = array_intersect($tokA, $tokB);
        $isSubset = count($common) >= 2 && (count($common) === count($tokA) || count($common) === count($tokB));
        if ($isSubset) {
            return [max($ratio, 0.90), 'SUBSET_TOKENS'];
        }
        if ($ratio >= 0.88 && count($common) >= 1) {
            return [$ratio, 'FUZZY_HIGH'];
        }
        if ($ratio >= 0.78 && count($common) >= 2) {
            return [$ratio, 'FUZZY_REVIEW'];
        }
        return [$ratio, 'NONE'];
    }

    public static function resolveOrCreatePatient(PDO $pdo, array $ep): array
    {
        $name = clip_str(norm_upper($ep['patient_name'] ?: ($ep['patient_name_folder'] ?? 'DESCONOCIDO')), 180) ?? 'DESCONOCIDO';
        $pKey = clip_str(phonetic_key($name), 180) ?? $name;
        $docId = clip_str(!empty($ep['document_id']) ? (string)$ep['document_id'] : null, 50);
        $age = isset($ep['age_years']) && $ep['age_years'] !== null ? (int)$ep['age_years'] : null;
        $year = isset($ep['year']) && $ep['year'] !== null ? (int)$ep['year'] : (int)date('Y');
        $birthEst = $age !== null ? ($year - $age) : null;
        $sex = normalize_sex($ep['sex'] ?? 'UNKNOWN');

        // 1. Coincidencia exacta por CI / HCL si existe
        if ($docId !== null) {
            $st = $pdo->prepare('SELECT * FROM patients WHERE document_id = ? LIMIT 1');
            $st->execute([$docId]);
            $found = $st->fetch();
            if ($found) {
                return [(int)$found['id'], false];
            }
        }

        // 2. Coincidencia exacta por clave fonética
        $st = $pdo->prepare('SELECT * FROM patients WHERE phonetic_key = ? LIMIT 1');
        $st->execute([$pKey]);
        $exact = $st->fetch();
        if ($exact) {
            self::enrichPatient($pdo, $exact, $name, $docId, $sex, $birthEst);
            return [(int)$exact['id'], false];
        }

        // 3. Coincidencia difusa contra pacientes existentes
        $all = $pdo->query('SELECT id, canonical_name, phonetic_key, document_id, sex, birth_year_est FROM patients')->fetchAll();
        $best = null;
        $bestScore = 0.0;
        $bestLevel = 'NONE';
        foreach ($all as $row) {
            [$sc, $lvl] = self::matchScore($name, $row['canonical_name']);
            if ($lvl !== 'NONE' && $sc > $bestScore) {
                $bestScore = $sc;
                $bestLevel = $lvl;
                $best = $row;
            }
        }

        if ($best !== null && in_array($bestLevel, ['EXACT_PHONETIC', 'SUBSET_TOKENS', 'FUZZY_HIGH'], true)) {
            $ageCompatible = true;
            if ($birthEst !== null && $best['birth_year_est'] !== null) {
                $ageCompatible = abs($birthEst - (int)$best['birth_year_est']) <= 3;
            }
            if ($ageCompatible) {
                self::enrichPatient($pdo, $best, $name, $docId, $sex, $birthEst);
                return [(int)$best['id'], false];
            }
        }

        $possibleDup = ($best !== null && $bestLevel === 'FUZZY_REVIEW');

        $ins = $pdo->prepare(
            'INSERT INTO patients (canonical_name, phonetic_key, document_id, sex, birth_year_est) VALUES (?, ?, ?, ?, ?)'
        );
        $ins->execute([$name, $pKey, $docId, $sex, $birthEst]);
        return [(int)$pdo->lastInsertId(), $possibleDup];
    }

    private static function enrichPatient(PDO $pdo, array $row, string $name, ?string $docId, string $sex, ?int $birthEst): void
    {
        $newName = clip_str(strlen($name) > strlen($row['canonical_name']) ? $name : $row['canonical_name'], 180) ?? $row['canonical_name'];
        $newKey = clip_str(phonetic_key($newName), 180) ?? $row['phonetic_key'];
        $newDoc = clip_str($row['document_id'] ?: $docId, 50);
        $newSex = normalize_sex(($row['sex'] === 'UNKNOWN' && $sex !== 'UNKNOWN') ? $sex : $row['sex']);
        $newBirth = $row['birth_year_est'] ?: $birthEst;
        $upd = $pdo->prepare('UPDATE patients SET canonical_name = ?, phonetic_key = ?, document_id = ?, sex = ?, birth_year_est = ? WHERE id = ?');
        $upd->execute([$newName, $newKey, $newDoc, $newSex, $newBirth, $row['id']]);
    }

    public static function recalculateReadmissionsForPatient(PDO $pdo, int $patientId): void
    {
        $st = $pdo->prepare('SELECT id, admission_date, discharge_date, year, month FROM episodes WHERE patient_id = ? ORDER BY id ASC');
        $st->execute([$patientId]);
        $rows = $st->fetchAll();

        usort($rows, static function (array $a, array $b): int {
            $ka = $a['admission_date'] ?: sprintf('%04d-%02d-01', (int)($a['year'] ?? 9999), (int)($a['month'] ?? 12));
            $kb = $b['admission_date'] ?: sprintf('%04d-%02d-01', (int)($b['year'] ?? 9999), (int)($b['month'] ?? 12));
            return $ka !== $kb ? strcmp($ka, $kb) : ((int)$a['id'] <=> (int)$b['id']);
        });

        $prevDis = null;
        $upd = $pdo->prepare('UPDATE episodes SET is_readmission = ?, episode_sequence = ?, days_since_prev_discharge = ? WHERE id = ?');
        foreach ($rows as $idx => $ep) {
            $seq = $idx + 1;
            $isReadm = $idx > 0 ? 1 : 0;
            $daysGap = null;
            if ($idx > 0 && $prevDis && !empty($ep['admission_date'])) {
                $daysGap = (int)((strtotime($ep['admission_date']) - strtotime($prevDis)) / 86400);
            }
            $upd->execute([$isReadm, $seq, $daysGap, $ep['id']]);
            if (!empty($ep['discharge_date'])) {
                $prevDis = $ep['discharge_date'];
            }
        }
    }
}
