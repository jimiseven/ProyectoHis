-- Esquema MySQL 8 / MariaDB para cPanel (phpMyAdmin)
-- Base de datos del Sistema de Estadísticas y Reingresos UCI

SET NAMES utf8mb4;
SET time_zone = '-04:00';

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(60) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(120) NOT NULL,
    role VARCHAR(30) NOT NULL DEFAULT 'admin',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Usuario inicial: admin / uci2026 (cambia la contraseña desde el panel o phpMyAdmin tras instalar)
INSERT IGNORE INTO users (username, password_hash, full_name, role) VALUES
('admin', '$2y$10$FwAG13cmLMbnj3CaBVFYmexxQWTDjoaganq093yKGVUwQIuNlapIa', 'Administrador UCI', 'admin');

CREATE TABLE IF NOT EXISTS patients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    canonical_name VARCHAR(180) NOT NULL,
    phonetic_key VARCHAR(180) NOT NULL,
    document_id VARCHAR(50) NULL,
    sex ENUM('M','F','UNKNOWN') NOT NULL DEFAULT 'UNKNOWN',
    birth_year_est INT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_phonetic (phonetic_key),
    INDEX idx_doc_id (document_id),
    INDEX idx_name (canonical_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS import_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source_name VARCHAR(180) NOT NULL,
    source_type ENUM('JSON_LOTE','ZIP_MES','PACIENTE_INDIVIDUAL','JSON_MANUAL') NOT NULL,
    episodes_imported INT NOT NULL DEFAULT 0,
    episodes_updated INT NOT NULL DEFAULT 0,
    uploaded_by VARCHAR(60) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS episodes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    batch_id INT NULL,
    episode_key VARCHAR(255) NOT NULL UNIQUE,
    year INT NULL,
    month INT NULL,
    admission_year INT NULL,
    admission_month INT NULL,
    discharge_year INT NULL,
    discharge_month INT NULL,
    folder_paths TEXT NULL,
    age_at_admission INT NULL,
    admission_date DATE NULL,
    discharge_date DATE NULL,
    los_days INT NULL,
    stay_status ENUM('ALTA_UCI','ALTA_SOLICITADA','DEFUNCION','TRASLADO','INTERNADO_EN_CURSO','SIN_NOTA_ALTA') NOT NULL DEFAULT 'SIN_NOTA_ALTA',
    has_formal_alta TINYINT(1) NOT NULL DEFAULT 0,
    is_postoperative TINYINT(1) NOT NULL DEFAULT 0,
    is_cardiac_surgery TINYINT(1) NOT NULL DEFAULT 0,
    origin_service VARCHAR(120) NULL,
    primary_diagnosis VARCHAR(500) NULL,
    categories_cache VARCHAR(500) NULL,
    keywords_cache VARCHAR(500) NULL,
    has_vasoactives TINYINT(1) NOT NULL DEFAULT 0,
    vasoactives_list VARCHAR(400) NULL,
    has_antibiotics TINYINT(1) NOT NULL DEFAULT 0,
    antibiotics_list VARCHAR(500) NULL,
    has_sedoanalgesia TINYINT(1) NOT NULL DEFAULT 0,
    sedoanalgesia_list VARCHAR(400) NULL,
    has_mechanical_vent TINYINT(1) NOT NULL DEFAULT 0,
    ventilation_mode VARCHAR(120) NULL,
    indications_count INT NOT NULL DEFAULT 0,
    therapies_summary TEXT NULL,
    is_readmission TINYINT(1) NOT NULL DEFAULT 0,
    episode_sequence INT NOT NULL DEFAULT 1,
    days_since_prev_discharge INT NULL,
    needs_review TINYINT(1) NOT NULL DEFAULT 0,
    review_reasons TEXT NULL,
    duplicate_files_skipped INT NOT NULL DEFAULT 0,
    clinical_excerpt MEDIUMTEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ep_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    CONSTRAINT fk_ep_batch FOREIGN KEY (batch_id) REFERENCES import_batches(id) ON DELETE SET NULL,
    INDEX idx_ym (year, month),
    INDEX idx_dis_ym (discharge_year, discharge_month),
    INDEX idx_status (stay_status),
    INDEX idx_cardiac (is_cardiac_surgery),
    INDEX idx_readm (is_readmission),
    INDEX idx_review (needs_review),
    INDEX idx_adm_date (admission_date),
    INDEX idx_batch (batch_id),
    INDEX idx_vaso (has_vasoactives),
    INDEX idx_abx (has_antibiotics),
    INDEX idx_sedo (has_sedoanalgesia),
    INDEX idx_vent (has_mechanical_vent)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS diagnoses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    episode_id INT NOT NULL,
    phase ENUM('ADMISSION','DISCHARGE') NOT NULL,
    raw_text VARCHAR(600) NOT NULL,
    matched_categories VARCHAR(300) NULL,
    matched_keywords VARCHAR(400) NULL,
    CONSTRAINT fk_dx_ep FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE CASCADE,
    INDEX idx_phase (phase)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS episode_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    episode_id INT NOT NULL,
    filename VARCHAR(255) NOT NULL,
    rel_path VARCHAR(500) NULL,
    doc_role VARCHAR(30) NOT NULL,
    doc_date DATE NULL,
    file_md5 VARCHAR(32) NULL,
    CONSTRAINT fk_doc_ep FOREIGN KEY (episode_id) REFERENCES episodes(id) ON DELETE CASCADE,
    INDEX idx_md5 (file_md5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS keyword_rules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(120) NOT NULL UNIQUE,
    is_cardiac_surgery TINYINT(1) NOT NULL DEFAULT 0,
    color VARCHAR(20) NOT NULL DEFAULT '#2563eb',
    keywords_text TEXT NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO keyword_rules (category_name, is_cardiac_surgery, color, keywords_text) VALUES
('Cirugía Cardíaca', 1, '#dc2626', 'cirugia cardiaca, postoperatorio de cirugia cardiaca, revascularizacion miocardica, revacularizacion miocardica, revascularizacion, cambio valvular, recambio valvular, reemplazo valvular, reemplazo de valvula, plastia valvular, plastia tricuspide, plastia mitral, plastia aortica, protesis biologica, protesis mecanica, valvula biologica, valvula mecanica, on-x, onx, cec, circulacion extracorporea, puente aortocoronario, puente arterial mamaria, puente venoso, arteria mamaria interna, vena safena, bypass coronario, by pass coronario, bypass aortocoronario, by pass aortocoronario, bypass aorto coronario, by pass aorto-aortico, bypass aorto-aortico, bentall, diseccion aortica, valvula aortica, valvula mitral, protesis valvular, tumor intracardiaco, pericardiectomia, tetralogia de fallot, complejo de shone, cia, civ, cie, estenosis aortica severa'),
('Cardiovascular / Hemodinamia', 0, '#ea580c', 'infarto agudo de miocardio, iamcest, iamsest, sindrome coronario, enfermedad arterial coronaria, angioplastia, stent, insuficiencia cardiaca, fibrilacion auricular, taquicardia ventricular, bloqueo av, marcapasos, paro cardiorrespiratorio, hipertension arterial, crisis hipertensiva, edema agudo de pulmon, tromboembolismo pulmonar, shock cardiogenico, choque cardiogenico'),
('Sepsis / Infeccioso', 0, '#ca8a04', 'sepsis, shock septico, choque septico, neumonia, neumonia intrahospitalaria, neumonia nosocomial, neumonitis por broncoaspiracion, absceso, colangitis, celulitis, peritonitis, bacteriemia, candidiasis, muguet oral, klebsiella, pseudomona, tuberculosis, covid, sars-cov, infeccion urinaria, pielonefritis, meningitis'),
('Neurológico / Neuroquirúrgico', 0, '#7c3aed', 'hematoma subdural, hematoma epidural, hemorragia subaracnoidea, hemorragia intraparenquimatosa, acv, accidente cerebrovascular, evento cerebrovascular, infarto cerebral, ictus, tce, tec, traumatismo craneoencefalico, traumatismo encefalocraneano, craneotomia, craniectomia, macroadenoma, tumor hipofisario, tumor hipofisiario, tumor selar, transesfenoidal, derivacion ventricular, descompresion neurovascular, estatus epileptico, convulsion, encefalopatia, tumor cerebral'),
('Abdominal / Digestivo', 0, '#0d9488', 'pancreatitis, abdomen agudo, hemorragia digestiva, ulcera duodenal, ulcera gastrica, colecistitis, coledocolitiasis, ercp, cpre, laparotomia, laparostomia, obstruccion intestinal, isquemia mesenterica, insuficiencia hepatica, cirrosis, trombosis de vena porta'),
('Respiratorio', 0, '#2563eb', 'insuficiencia respiratoria, sdra, distres respiratorio, epoc, asma bronquial, derrame pleural, neumotorax, hemotorax, ventilacion mecanica, traqueostomia, broncoaspiracion, neumonitis'),
('Renal / Hidroelectrolítico', 0, '#0284c7', 'injuria renal, lesion renal, insuficiencia renal, enfermedad renal cronica, hemodialisis, sindrome uremico, trastorno hidroelectrolitico, hipokalemia, hiperkalemia, hiponatremia, hipernatremia, acidosis, alcalosis'),
('Metabólico / Endocrino', 0, '#059669', 'cetoacidosis diabetica, estado hiperosmolar, diabetes mellitus, hipoglicemia, hiperglicemia, dislipidemia, obesidad'),
('Trauma / Politraumatismo', 0, '#b45309', 'politraumatismo, policontuso, trauma cerrado, trauma abierto, trauma toracico, trauma abdominal, fractura, shock hipovolemico, choque hipovolemico'),
('Obstétrico / Ginecológico', 0, '#db2777', 'preeclampsia, eclampsia, sindrome de hellp, hemorragia obstetrica, atonia uterina, cesarea, histerectomia, puerperio'),
('Postoperatorio General', 0, '#4f46e5', 'postoperatorio, post operatorio, posoperatorio, post opertorio, posoperado, post operado, posquirurgico, postquirurgico, post angioplastia, po inmediato, po mediato, p.o. inmediato, p.o. mediato');
