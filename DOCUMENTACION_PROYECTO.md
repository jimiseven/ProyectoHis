# Documentación Integral del Proyecto: ProyectoHis (UCI Estadísticas & Reingresos)

**Fecha:** 05 de diciembre de 2026  
**Ubicación del proyecto:** `ProyectoHis/` (portable para mover a `C:\xampp\htdocs\ProyectoHis\` y subir `web_php/` a cPanel).

---

## 1. Objetivo y Alcance del Sistema

El proyecto automatiza la extracción, limpieza, consolidación longitudinal y visualización estadística de expedientes clínicos de la Unidad de Terapia Intensiva (UCI), resolviendo los problemas operativos identificados en el servicio y documentados en `historial.txt`:

1. **Identificación de pacientes únicos y reingresos ("pacientes repetidos")** a lo largo de varios años (`2023–2026`), aun cuando falte número de Historia Clínica (`HCL`) o Carnet de Identidad (`CI`), o existan variaciones ortográficas/parciales en los nombres de carpetas.
2. **Consolidación de estancias que cruzan de un mes a otro o de diciembre a enero**, evitando contar una misma internación continua como dos ingresos distintos.
3. **Eliminación automática de archivos repetidos** copiados entre carpetas mensuales o subcarpetas (`- copia`), mediante huella **MD5**.
4. **Respaldo en cascada cuando falta la Nota de Alta formal**, reconstruyendo fechas, estancia y diagnósticos desde la última nota de evolución (y la primera nota de ingreso), y marcando el episodio para revisión humana.
5. **Vinculación de Notas de Defunción / Óbito** con condición de egreso `DEFUNCION`.
6. **Clasificación por palabras clave editables**, incluyendo un filtro dedicado para **Cirugía Cardíaca** y categorías clínicas generales.
7. **Consulta individual por paciente** (ficha cronológica con todos sus ingresos, días entre altas y reingresos, diagnósticos de ingreso/egreso, documentos vinculados y extracto clínico) y **Dashboard estadístico** exportable a CSV/Excel.
8. **Operación sin dependencia de API de IA externa**, apta para correr en **PHP 8 + MySQL (cPanel / XAMPP)** y con un **extractor local en Python** para históricos masivos y archivos `.doc` antiguos.

---

## 2. Hallazgos del Análisis de Datos Reales

### 2.1 Análisis de `NOTA DE ADMISION A UCI 19.08.23.docx.pdf`
- Documento semi-estructurado en secciones con numeración romana (`I.- IDENTIFICACION`, `ANTECEDENTES PATOLOGICOS/QUIRURGICOS/ALERGICO`, `MEDICACION HABITUAL`, `VACUNAS`, `FUENTE DE LA HISTORIA`, `MOTIVO DE CONSULTA`, `ENFERMEDAD ACTUAL`, `IV.- DIAGNOSTICOS ACTUALES`, `V.- PROBLEMAS ACTIVOS UCI`, `LABORATORIOS DE INGRESO`, `VI.- REVISIÓN POR SISTEMAS`, `VIII.- PROBLEMAS ESPECIFICOS UCI`, `VII.- PLAN`).
- Particularidades detectadas que el parser contempla:
  - Saltos/inversiones en numeración romana (`VIII` antes de `VII`) y ausencia explícita de campo `Sexo` (se deduce por nombre y adjetivos clínicos como *"álgica, taquipneica, orientada"*).
  - Ausencia de número de `HCL` o `CI` en la mayoría de notas (en una muestra inicial de `200` archivos de `EVOLUCIONES`, solo `3/200` contenían `CI:`, únicamente dentro de `INFORME MEDICO`).
  - Presencia de `HCO3` en gasometría (el parser descarta falsos positivos de `HC`).
  - El PDF exportado desde Google Docs (`Skia/PDF m160 Google Docs Renderer`) usa fuentes CID hexadecimales con tablas `ToUnicode` CMap.

### 2.2 Análisis del Repositorio Completo `2023–2026` (`6,934` entradas en ZIP maestro)
- **Distribución real de formatos:**
  - `.docx`: `6,415` archivos (base principal de las notas clínicas).
  - `.doc`: `423` archivos totales (`406` `.doc` binarios OLE2 reales en carpetas clínicas: `268` en `2025`, `129` en `2026`, `6` en `2024`, `3` en `2023`).
  - `.pdf`: `52` archivos (en `EVOLUCIONES` fuera de `Descargas/` hubo `0` PDFs clínicos en los 4 años; los PDFs corresponden a artículos médicos en `Descargas/` o informes previos en `2026/Estadistica/`).
  - Basura/auxiliares: temporales `~$*.docx`, `.tmp`, `.lnk`, `.jpg`, `.ppt`, `.xlsx`.

### 2.3 Análisis Profundo de la Carpeta `2024`
- **Volumen total:** `1,730` archivos (`1,662` `.docx`, `47` `.pdf` en `Descargas/`, `6` `.doc`, `15` otros).
- **Carpetas paciente-mes en `EVOLUCIONES`:** `151` carpetas en los 12 meses (`Enero: 23`, `Febrero: 12`, `Marzo: 16`, `Abril: 14`, `Mayo: 12`, `Junio: 11`, `Julio: 7`, `Agosto: 14`, `Septiembre: 9`, `Octubre: 13`, `Noviembre: 10`, `Diciembre: 10`).
- **Duplicados reales:** `127` duplicados MD5 dentro de carpetas (ej. subcarpetas anidadas `CARLOS LOZANO - copia`) + `27` duplicados MD5 copiados entre meses consecutivos (`RODRIGO CALVI` nov→dic, `CARLOS LOZANO` mar→abr).
- **Inconsistencias de fechas y nombres reales detectadas:**
  - Errores de año/mes por copiar plantillas en título interno (`13/11/2024` dentro de `1. ENERO` o `02/01/2023` dentro de `1. ENERO` 2024) y fechas con doble punto o espacios (`27..2.24`, `10 10 24`).
  - Variaciones de escritura en pacientes repetidos: `EVARISTO SALAZAR MENECES` (febrero) vs. `EVARISTO SALAZAR MENESES` (abril); `WALKER BUSTAMANTE GARCIA` (septiembre) vs. `RAMIRO WALKER BUSTAMANTE GARCIA` (octubre); `ERICA ZEBALLOS` vs. `ERIKA ZEBALLOS MONTEQUIN`.
- **Reingresos reales identificados en `2024`:**
  - `OLGA VELA MEDRANO` (`3` ingresos: marzo, mayo, julio).
  - `MELVY RIOS PEREZ` (`2` ingresos: agosto, octubre).
  - `EVARISTO SALAZAR MENESES` (`2` ingresos: febrero, abril).

---

## 3. Arquitectura Implementada

El sistema combina **procesamiento local determinístico** (para históricos pesados y `.doc` antiguos) con una **aplicación web PHP 8 + MySQL autocontenida** (para XAMPP y cPanel, sin Composer ni APIs externas):

```text
ProyectoHis/
├── README.md                          # Guía rápida de instalación y uso
├── DOCUMENTACION_PROYECTO.md          # Este documento integral
├── lote_2024.json                     # Lote real extraído de la carpeta 2024 (138 episodios)
├── extractor_local/                   # Motor local Python (sin IA externa)
│   ├── .htaccess                      # Bloqueo HTTP si se aloja dentro de htdocs
│   ├── procesar_uci.bat               # Acceso directo Windows (doble clic)
│   ├── gui_launcher.py                # Ventana gráfica Tkinter (elige carpeta o .zip -> .json)
│   ├── run_extract.py                 # CLI: python run_extract.py <carpeta_o_zip>
│   ├── readers.py                     # Lectura de .docx (XML), .pdf (pypdf) y .doc (Word COM)
│   ├── inventory.py                   # Escaneo, filtro de ruido/INDICACIONES y dedup MD5
│   ├── episode_merger.py              # Consolidación de cruces de mes y fuzzy matching de pacientes
│   ├── clinical_parser.py             # Extracción determinística de campos, fechas, estancia y dx
│   ├── taxonomy.py                    # Normalización fonética y motor de palabras clave
│   ├── config_keywords.json           # Diccionario inicial (11 categorías clínicas)
│   └── tests/
│       └── test_extractor.py          # Suite unittest (6 pruebas unitarias)
└── web_php/                           # Carpeta pública para XAMPP / cPanel
    ├── .htaccess                      # Options -Indexes + DirectoryIndex index.php
    ├── index.php                      # Dashboard estadístico, KPIs, Chart.js, filtros y Exportar CSV
    ├── login.php / logout.php         # Acceso con sesión y password_hash (admin / uci2026)
    ├── import.php                     # 3 pestañas: 1 Paciente | Lote .zip AJAX | Lote JSON
    ├── ajax_import.php                # Procesador .zip por lotes (5 en 5) para evitar timeouts cPanel
    ├── patients.php                   # Buscador, filtro pacientes repetidos y fusión manual
    ├── patient_detail.php             # Ficha cronológica del paciente, episodios y extractos
    ├── episode_edit.php               # Edición manual de episodio, diagnósticos y verificación
    ├── review.php                     # Cola de revisión manual (sin nota de alta / fechas / homónimos)
    ├── keywords.php                   # CRUD de categorías/palabras clave + reclasificación global
    ├── assets/app.css                 # Hoja de estilos limpia y responsive
    ├── includes/                      # header.php, footer.php (.htaccess protegido)
    ├── config/                        # config.example.php, database.php (MySQL/SQLite), auth.php (.htaccess)
    ├── lib/                           # Helpers.php, DocxReader.php, PdfReader.php, ClinicalParser.php, PatientMatcher.php, Importer.php (.htaccess)
    ├── data/                          # Almacén SQLite local automático y jobs temporales (.htaccess)
    ├── sql/schema.sql                 # DDL MySQL + usuario inicial + reglas de palabras clave (.htaccess)
    └── tests/verify_e2e.php           # Pruebas automatizadas end-to-end en PHP (.htaccess)
```

---

## 4. Qué Se Avanzó y Resultados Verificados

### 4.1 Resultados de Extracción Real sobre la Carpeta `2024` (`lote_2024.json`)
Ejecutado con `run_extract.py` sobre la carpeta `2024`:
- **Archivos vistos:** `1,730` (`934` evoluciones conservadas, `691` indicaciones usadas como apoyo de fechas, `105` archivos ignorados).
- **Copias duplicadas MD5 eliminadas:** `127` dentro de carpetas + `27` entre meses (`154` copias redundantes omitidas).
- **Cruces de fin de mes fusionados en episodios continuos:** `13` carpetas consolidadas (evitando falsos reingresos).
- **Episodios generados:** `138`.
  - Con diagnósticos extraídos automáticamente: **`136 / 138` (98.6%)**.
  - Con días de estancia calculados: **`137 / 138` (99.3%)**.
  - Estados: `101` Alta UCI, `8` Alta Solicitada, `10` Defunción, `19` Sin Nota de Alta formal (reconstruidos desde evoluciones).
  - Marcados en Cola de Revisión: **`21`** (`19` sin nota formal de alta + casos con estancia/fecha estimada).
  - Cirugía Cardíaca detectada en extractor local: `29` episodios (`30` tras importar con las reglas SQL en PHP).

### 4.2 Pruebas Automatizadas Ejecutadas y Aprobadas
1. **Tests unitarios Python (`extractor_local/tests/test_extractor.py`):** **`6 / 6` aprobados** (`OK` en `0.447s`) — cubre fechas con typos (`27..2.24`, `10 10 24`), guarda de año/mes en títulos, identificación y diagnósticos, exclusión de `HCO3` frente a `C.I.`, coincidencia difusa de nombres (`ERICA`/`ERIKA`, `MENECES`/`MENESES`, `WALKER`/`RAMIRO WALKER`), taxonomía cardíaca y lectura del PDF real `NOTA DE ADMISION A UCI 19.08.23.docx.pdf`.
2. **Validación de sintaxis PHP (`php -l`):** **`21 / 21` archivos PHP sin errores** bajo PHP `8.2.12`.
3. **Prueba End-to-End PHP (`web_php/tests/verify_e2e.php`):** **`ALL PHP E2E TESTS PASSED!`**
   - Importación completa de `lote_2024.json`: `138` episodios, `133` pacientes únicos, `5` episodios de reingreso, `30` cirugías cardíacas, `10` defunciones, `138` episodios reclasificados.
   - Lectura nativa PHP con `DocxReader` sobre `.docx` real (`TERESA VARGAZ HIDALGO`, 69 años, `ADMISION`, `5` diagnósticos).
   - Lectura nativa PHP con `PdfReader` (con decodificador `ToUnicode` CMap) sobre `NOTA DE ADMISION A UCI 19.08.23.docx.pdf` (`ERICA LOURDES ZEBALLOS MONTEQUIN`, `56` años, `F`, `ADMISION`, `7` diagnósticos).
4. **Smoke Test HTTP en vivo (`php -S`):** Login con CSRF (`admin`/`uci2026`), importación JSON desde `import.php` (`138 nuevos episodios`) y respuesta HTTP `200` sin errores ni warnings en `index.php`, `index.php?cardiac=1&year=2024`, `patients.php?repeats=1`, `patient_detail.php?id=1`, `episode_edit.php?id=1`, `review.php`, `keywords.php` e `index.php?export=csv` (`139` filas).
5. **Compatibilidad XAMPP verificada:** `C:\xampp\php\php.exe` (PHP `8.2.12`) cuenta con `pdo_mysql`, `pdo_sqlite`, `zip`, `zlib`, `mbstring`, `SimpleXML`, `upload_max_filesize=40M`, `post_max_size=40M`.

---

## 5. Despliegue en XAMPP (`C:\xampp\htdocs\`) y cPanel

### En Local (XAMPP)
1. Copia o mueve `ProyectoHis` a `C:\xampp\htdocs\ProyectoHis\`.
2. Inicia **Apache** en el Panel de Control de XAMPP.
3. Abre en tu navegador: `http://localhost/ProyectoHis/web_php/` (usuario `admin`, contraseña `uci2026`).
   - *Modo automático sin MySQL:* Si no existe `web_php/config/config.php`, usa SQLite en `web_php/data/uci_local.sqlite`.
   - *Modo MySQL local:* Inicia **MySQL** en XAMPP, importa `web_php/sql/schema.sql` en `http://localhost/phpmyadmin`, copia `config/config.example.php` a `config/config.php` con `'driver' => 'mysql'` y tus credenciales (`root` / vacío).

### En Producción (cPanel en la Nube)
1. Crea una base de datos y usuario MySQL en cPanel (*MySQL Databases*).
2. Importa `web_php/sql/schema.sql` desde *phpMyAdmin*.
3. Comprime y sube únicamente el contenido de `web_php/` a tu carpeta pública en cPanel (ej. `public_html/uci/`).
4. Configura `config/config.php` con `'driver' => 'mysql'` y los datos de tu BD de cPanel.
5. **Seguridad:** Cambia la contraseña inicial de `admin` en la tabla `users` (hash `password_hash`) y accede siempre por **HTTPS**.

---

## 6. Próximos Pasos Recomendados

1. **Probar la app localmente con `lote_2024.json`:** Importarlo desde `Subir / Importar → 3. Subir Lote JSON` y revisar la cola de `21` casos en `Revisión` y la vista de `Pacientes & Reingresos`.
2. **Procesar los años `2023`, `2025` y `2026`:** Ejecutar `extractor_local/procesar_uci.bat` sobre el archivo maestro `PACIENTES UTI OLIVOS 2023 A 2026-20261205T174255Z-1-001.zip` (con Microsoft Word cerrado para que `win32com` lea los `406` `.doc` antiguos y consolide los cruces diciembre→enero entre años) y subir el JSON resultante.
3. **Ajustar palabras clave del servicio:** Añadir siglas frecuentes locales en la pestaña `Palabras Clave` y ejecutar **Re-clasificar toda la base**.
