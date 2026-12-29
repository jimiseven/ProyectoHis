<?php
/**
 * Conexión PDO a MySQL (cPanel) o SQLite (local).
 */

function get_app_config(): array
{
    $cfgPath = __DIR__ . '/config.php';
    if (file_exists($cfgPath)) {
        $cfg = require $cfgPath;
    } else {
        $examplePath = __DIR__ . '/config.example.php';
        $cfg = require $examplePath;
        // Si no se creó config.php ni variables de entorno, usar SQLite local por defecto
        $cfg['driver'] = 'sqlite';
    }

    // Permitir sobrescribir por variables de entorno (cPanel / Apache SetEnv) sin exponer claves en Git
    $envMap = [
        'UCI_DB_DRIVER' => 'driver',
        'UCI_DB_HOST' => 'host',
        'UCI_DB_PORT' => 'port',
        'UCI_DB_NAME' => 'dbname',
        'UCI_DB_USER' => 'username',
        'UCI_DB_PASS' => 'password',
    ];
    $hasMysqlEnv = false;
    foreach ($envMap as $envKey => $cfgKey) {
        $val = getenv($envKey);
        if ($val !== false && $val !== '') {
            $cfg[$cfgKey] = $val;
            if (in_array($envKey, ['UCI_DB_HOST', 'UCI_DB_NAME', 'UCI_DB_USER'], true)) {
                $hasMysqlEnv = true;
            }
        }
    }
    if ($hasMysqlEnv && (getenv('UCI_DB_DRIVER') === false || getenv('UCI_DB_DRIVER') === '')) {
        $cfg['driver'] = 'mysql';
    }
    return $cfg;
}

function get_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $cfg = get_app_config();
    $driver = $cfg['driver'] ?? 'mysql';

    if ($driver === 'sqlite') {
        $sqlitePath = $cfg['sqlite_path'] ?? (__DIR__ . '/../data/uci_local.sqlite');
        $dir = dirname($sqlitePath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('No se pudo crear el directorio de datos SQLite: ' . $dir);
        }
        if ((file_exists($sqlitePath) && !is_writable($sqlitePath)) || (!file_exists($sqlitePath) && !is_writable($dir))) {
            throw new RuntimeException('Sin permisos de escritura para SQLite en: ' . $sqlitePath . ' (ajusta permisos de la carpeta data/ a 0755 o 0775).');
        }
        $isNew = !file_exists($sqlitePath) || filesize($sqlitePath) === 0;
        $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        @$pdo->exec('PRAGMA journal_mode = WAL');
        if ($isNew) {
            init_sqlite_schema($pdo);
        } else {
            ensure_sqlite_indexes($pdo);
        }
        return $pdo;
    }

    $host = (string)($cfg['host'] ?? 'localhost');
    $port = (string)($cfg['port'] ?? '3306');
    $dbname = (string)($cfg['dbname'] ?? '');
    $charset = (string)($cfg['charset'] ?? 'utf8mb4');
    $hostsToTry = [$host];
    if (PHP_OS_FAMILY !== 'Windows' && $host !== 'localhost' && $host !== '127.0.0.1') {
        $hostsToTry[] = 'localhost';
    }
    $lastEx = null;
    foreach ($hostsToTry as $tryHost) {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $tryHost, $port, $dbname, $charset);
        try {
            $pdo = new PDO($dsn, $cfg['username'] ?? '', $cfg['password'] ?? '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            ensure_mysql_schema($pdo);
            return $pdo;
        } catch (PDOException $e) {
            $lastEx = $e;
        }
    }
    throw new RuntimeException('No se pudo conectar a MySQL (' . ($lastEx ? $lastEx->getCode() : '0') . '). Verifica config/config.php, privilegios del usuario en cPanel y que la base exista.');
}

function db_driver(): string
{
    $cfg = get_app_config();
    return $cfg['driver'] ?? 'mysql';
}

function init_sqlite_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            full_name TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT 'admin',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS patients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            canonical_name TEXT NOT NULL,
            phonetic_key TEXT NOT NULL,
            document_id TEXT NULL,
            sex TEXT NOT NULL DEFAULT 'UNKNOWN',
            birth_year_est INTEGER NULL,
            notes TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS import_batches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_name TEXT NOT NULL,
            source_type TEXT NOT NULL,
            episodes_imported INTEGER NOT NULL DEFAULT 0,
            episodes_updated INTEGER NOT NULL DEFAULT 0,
            uploaded_by TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS episodes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            patient_id INTEGER NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
            batch_id INTEGER NULL,
            episode_key TEXT NOT NULL UNIQUE,
            year INTEGER NULL,
            month INTEGER NULL,
            admission_year INTEGER NULL,
            admission_month INTEGER NULL,
            discharge_year INTEGER NULL,
            discharge_month INTEGER NULL,
            folder_paths TEXT NULL,
            age_at_admission INTEGER NULL,
            admission_date TEXT NULL,
            discharge_date TEXT NULL,
            los_days INTEGER NULL,
            stay_status TEXT NOT NULL DEFAULT 'SIN_NOTA_ALTA',
            has_formal_alta INTEGER NOT NULL DEFAULT 0,
            is_postoperative INTEGER NOT NULL DEFAULT 0,
            is_cardiac_surgery INTEGER NOT NULL DEFAULT 0,
            origin_service TEXT NULL,
            primary_diagnosis TEXT NULL,
            categories_cache TEXT NULL,
            keywords_cache TEXT NULL,
            has_vasoactives INTEGER NOT NULL DEFAULT 0,
            vasoactives_list TEXT NULL,
            has_antibiotics INTEGER NOT NULL DEFAULT 0,
            antibiotics_list TEXT NULL,
            has_sedoanalgesia INTEGER NOT NULL DEFAULT 0,
            sedoanalgesia_list TEXT NULL,
            has_mechanical_vent INTEGER NOT NULL DEFAULT 0,
            ventilation_mode TEXT NULL,
            indications_count INTEGER NOT NULL DEFAULT 0,
            therapies_summary TEXT NULL,
            is_readmission INTEGER NOT NULL DEFAULT 0,
            episode_sequence INTEGER NOT NULL DEFAULT 1,
            days_since_prev_discharge INTEGER NULL,
            needs_review INTEGER NOT NULL DEFAULT 0,
            review_reasons TEXT NULL,
            duplicate_files_skipped INTEGER NOT NULL DEFAULT 0,
            clinical_excerpt TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS diagnoses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            phase TEXT NOT NULL,
            raw_text TEXT NOT NULL,
            matched_categories TEXT NULL,
            matched_keywords TEXT NULL
        );
        CREATE TABLE IF NOT EXISTS episode_documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            filename TEXT NOT NULL,
            rel_path TEXT NULL,
            doc_role TEXT NOT NULL,
            doc_date TEXT NULL,
            file_md5 TEXT NULL
        );
        CREATE TABLE IF NOT EXISTS keyword_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_name TEXT NOT NULL UNIQUE,
            is_cardiac_surgery INTEGER NOT NULL DEFAULT 0,
            color TEXT NOT NULL DEFAULT '#2563eb',
            keywords_text TEXT NOT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
    ");

    // Usuario inicial: admin / uci2026
    $hash = password_hash('uci2026', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO users (username, password_hash, full_name, role) VALUES (?, ?, ?, ?)");
    $stmt->execute(['admin', $hash, 'Administrador UCI', 'admin']);

    $defaults = [
        ['Cirugía Cardíaca', 1, '#dc2626', 'cirugia cardiaca, postoperatorio de cirugia cardiaca, revascularizacion miocardica, revacularizacion miocardica, revascularizacion, cambio valvular, recambio valvular, reemplazo valvular, reemplazo de valvula, plastia valvular, plastia tricuspide, plastia mitral, plastia aortica, protesis biologica, protesis mecanica, valvula biologica, valvula mecanica, on-x, onx, cec, circulacion extracorporea, puente aortocoronario, puente arterial mamaria, puente venoso, arteria mamaria interna, vena safena, bypass coronario, by pass coronario, bypass aortocoronario, by pass aortocoronario, bypass aorto coronario, by pass aorto-aortico, bypass aorto-aortico, bentall, diseccion aortica, valvula aortica, valvula mitral, protesis valvular, tumor intracardiaco, pericardiectomia, tetralogia de fallot, complejo de shone, cia, civ, cie, estenosis aortica severa'],
        ['Cardiovascular / Hemodinamia', 0, '#ea580c', 'infarto agudo de miocardio, iamcest, iamsest, sindrome coronario, enfermedad arterial coronaria, angioplastia, stent, insuficiencia cardiaca, fibrilacion auricular, taquicardia ventricular, bloqueo av, marcapasos, paro cardiorrespiratorio, hipertension arterial, crisis hipertensiva, edema agudo de pulmon, tromboembolismo pulmonar, shock cardiogenico, choque cardiogenico'],
        ['Sepsis / Infeccioso', 0, '#ca8a04', 'sepsis, shock septico, choque septico, neumonia, neumonia intrahospitalaria, neumonia nosocomial, neumonitis por broncoaspiracion, absceso, colangitis, celulitis, peritonitis, bacteriemia, candidiasis, muguet oral, klebsiella, pseudomona, tuberculosis, covid, sars-cov, infeccion urinaria, pielonefritis, meningitis'],
        ['Neurológico / Neuroquirúrgico', 0, '#7c3aed', 'hematoma subdural, hematoma epidural, hemorragia subaracnoidea, hemorragia intraparenquimatosa, acv, accidente cerebrovascular, evento cerebrovascular, infarto cerebral, ictus, tce, tec, traumatismo craneoencefalico, traumatismo encefalocraneano, craneotomia, craniectomia, macroadenoma, tumor hipofisario, tumor hipofisiario, tumor selar, transesfenoidal, derivacion ventricular, descompresion neurovascular, estatus epileptico, convulsion, encefalopatia, tumor cerebral'],
        ['Abdominal / Digestivo', 0, '#0d9488', 'pancreatitis, abdomen agudo, hemorragia digestiva, ulcera duodenal, ulcera gastrica, colecistitis, coledocolitiasis, ercp, cpre, laparotomia, laparostomia, obstruccion intestinal, isquemia mesenterica, insuficiencia hepatica, cirrosis, trombosis de vena porta'],
        ['Respiratorio', 0, '#2563eb', 'insuficiencia respiratoria, sdra, distres respiratorio, epoc, asma bronquial, derrame pleural, neumotorax, hemotorax, ventilacion mecanica, traqueostomia, broncoaspiracion, neumonitis'],
        ['Renal / Hidroelectrolítico', 0, '#0284c7', 'injuria renal, lesion renal, insuficiencia renal, enfermedad renal cronica, hemodialisis, sindrome uremico, trastorno hidroelectrolitico, hipokalemia, hiperkalemia, hiponatremia, hipernatremia, acidosis, alcalosis'],
        ['Metabólico / Endocrino', 0, '#059669', 'cetoacidosis diabetica, estado hiperosmolar, diabetes mellitus, hipoglicemia, hiperglicemia, dislipidemia, obesidad'],
        ['Trauma / Politraumatismo', 0, '#b45309', 'politraumatismo, policontuso, trauma cerrado, trauma abierto, trauma toracico, trauma abdominal, fractura, shock hipovolemico, choque hipovolemico'],
        ['Obstétrico / Ginecológico', 0, '#db2777', 'preeclampsia, eclampsia, sindrome de hellp, hemorragia obstetrica, atonia uterina, cesarea, histerectomia, puerperio'],
        ['Postoperatorio General', 0, '#4f46e5', 'postoperatorio, post operatorio, posoperatorio, post opertorio, posoperado, post operado, posquirurgico, postquirurgico, post angioplastia, po inmediato, po mediato, p.o. inmediato, p.o. mediato'],
    ];
    $ins = $pdo->prepare("INSERT OR IGNORE INTO keyword_rules (category_name, is_cardiac_surgery, color, keywords_text) VALUES (?, ?, ?, ?)");
    foreach ($defaults as $row) {
        $ins->execute($row);
    }

    ensure_sqlite_indexes($pdo);
}

function ensure_sqlite_indexes(PDO $pdo): void
{
    $existingCols = [];
    foreach ($pdo->query('PRAGMA table_info(episodes)') as $col) {
        $existingCols[$col['name']] = true;
    }
    $v2Cols = [
        'admission_year' => 'INTEGER NULL',
        'admission_month' => 'INTEGER NULL',
        'discharge_year' => 'INTEGER NULL',
        'discharge_month' => 'INTEGER NULL',
        'has_formal_alta' => 'INTEGER NOT NULL DEFAULT 0',
        'has_vasoactives' => 'INTEGER NOT NULL DEFAULT 0',
        'vasoactives_list' => 'TEXT NULL',
        'has_antibiotics' => 'INTEGER NOT NULL DEFAULT 0',
        'antibiotics_list' => 'TEXT NULL',
        'has_sedoanalgesia' => 'INTEGER NOT NULL DEFAULT 0',
        'sedoanalgesia_list' => 'TEXT NULL',
        'has_mechanical_vent' => 'INTEGER NOT NULL DEFAULT 0',
        'ventilation_mode' => 'TEXT NULL',
        'indications_count' => 'INTEGER NOT NULL DEFAULT 0',
        'therapies_summary' => 'TEXT NULL',
    ];
    foreach ($v2Cols as $colName => $colDef) {
        if (!isset($existingCols[$colName])) {
            $pdo->exec("ALTER TABLE episodes ADD COLUMN $colName $colDef");
        }
    }

    $hasIdx = $pdo->query("SELECT 1 FROM sqlite_master WHERE type='index' AND name='idx_vent' LIMIT 1")->fetchColumn();
    if ($hasIdx) {
        return;
    }
    $pdo->exec("
        CREATE INDEX IF NOT EXISTS idx_phonetic ON patients(phonetic_key);
        CREATE INDEX IF NOT EXISTS idx_doc_id ON patients(document_id);
        CREATE INDEX IF NOT EXISTS idx_name ON patients(canonical_name);
        CREATE INDEX IF NOT EXISTS idx_ym ON episodes(year, month);
        CREATE INDEX IF NOT EXISTS idx_dis_ym ON episodes(discharge_year, discharge_month);
        CREATE INDEX IF NOT EXISTS idx_status ON episodes(stay_status);
        CREATE INDEX IF NOT EXISTS idx_cardiac ON episodes(is_cardiac_surgery);
        CREATE INDEX IF NOT EXISTS idx_readm ON episodes(is_readmission);
        CREATE INDEX IF NOT EXISTS idx_review ON episodes(needs_review);
        CREATE INDEX IF NOT EXISTS idx_adm_date ON episodes(admission_date);
        CREATE INDEX IF NOT EXISTS idx_batch ON episodes(batch_id);
        CREATE INDEX IF NOT EXISTS idx_vaso ON episodes(has_vasoactives);
        CREATE INDEX IF NOT EXISTS idx_abx ON episodes(has_antibiotics);
        CREATE INDEX IF NOT EXISTS idx_sedo ON episodes(has_sedoanalgesia);
        CREATE INDEX IF NOT EXISTS idx_vent ON episodes(has_mechanical_vent);
        CREATE INDEX IF NOT EXISTS idx_phase ON diagnoses(phase);
        CREATE INDEX IF NOT EXISTS idx_md5 ON episode_documents(file_md5);
    ");
}

function parse_sql_statements(string $sql): array
{
    $cleanLines = [];
    foreach (preg_split('/\R/', $sql) as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $clean = implode("\n", $cleanLines);
    $stmts = [];
    foreach (explode(';', $clean) as $part) {
        $part = trim($part);
        if ($part !== '') {
            $stmts[] = $part;
        }
    }
    return $stmts;
}

function ensure_mysql_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $hasEp = $pdo->query("SHOW TABLES LIKE 'episodes'")->fetchColumn();
    if (!$hasEp) {
        $schemaPath = __DIR__ . '/../sql/schema.sql';
        if (file_exists($schemaPath)) {
            foreach (parse_sql_statements((string)file_get_contents($schemaPath)) as $sqlStmt) {
                $pdo->exec($sqlStmt);
            }
        }
        return;
    }

    $existingCols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM episodes') as $col) {
        $existingCols[$col['Field']] = true;
    }
    $v2Cols = [
        'admission_year' => 'INT NULL AFTER month',
        'admission_month' => 'TINYINT NULL AFTER admission_year',
        'discharge_year' => 'INT NULL AFTER admission_month',
        'discharge_month' => 'TINYINT NULL AFTER discharge_year',
        'has_formal_alta' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER stay_status',
        'has_vasoactives' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER keywords_cache',
        'vasoactives_list' => 'VARCHAR(400) NULL AFTER has_vasoactives',
        'has_antibiotics' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER vasoactives_list',
        'antibiotics_list' => 'VARCHAR(500) NULL AFTER has_antibiotics',
        'has_sedoanalgesia' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER antibiotics_list',
        'sedoanalgesia_list' => 'VARCHAR(400) NULL AFTER has_sedoanalgesia',
        'has_mechanical_vent' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER sedoanalgesia_list',
        'ventilation_mode' => 'VARCHAR(120) NULL AFTER has_mechanical_vent',
        'indications_count' => 'INT NOT NULL DEFAULT 0 AFTER ventilation_mode',
        'therapies_summary' => 'TEXT NULL AFTER indications_count',
    ];
    foreach ($v2Cols as $colName => $colDef) {
        if (!isset($existingCols[$colName])) {
            $pdo->exec("ALTER TABLE episodes ADD COLUMN $colName $colDef");
        }
    }
}
