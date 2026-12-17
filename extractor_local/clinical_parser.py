"""Deterministic clinical note parser for ICU Word/PDF documents."""

from __future__ import annotations

import re
from dataclasses import dataclass
from datetime import date
from typing import Any, Optional

from inventory import RawFileEntry
from readers import DocComReader, read_document_bytes
from taxonomy import CategoryRule, classify_episode_diagnoses, norm_lower, norm_upper


FEMALE_NAMES = {
    "MARIA", "ANA", "ERICA", "ERIKA", "ROSA", "JUANA", "BERTHA", "BERTA", "ANTONIA",
    "OLGA", "LUCIA", "TERESA", "VIRGINIA", "CARMEN", "MARCELINA", "KARINA", "PATRICIA",
    "CELINE", "MAURA", "ELIANA", "DAMIANA", "ALBINA", "BLANCA", "CYNTHIA", "CINTHIA",
    "TANIA", "MELVY", "FLORA", "MIRNA", "CATALINA", "GENOVEVA", "JUSTINA", "INES",
    "ISABEL", "CELINDA", "JULIA", "LUCILA", "GREGORIA", "DUNIA", "LEONOR", "TEOFILA",
    "AIDEE", "LOURDES", "ASTERIA", "RITA", "NELLY", "REBECA", "SILVIA", "ELENA",
    "PAOLA", "CLAUDIA", "MARTHA", "SOFIA", "LAURA", "MONICA", "SONIA", "VERONICA",
    "LILIANA", "ADRIANA", "GLADYS", "NORMA", "BEATRIZ", "NANCY", "FANNY", "YOLA",
}

MALE_NAMES = {
    "JUAN", "JOSE", "CARLOS", "LUIS", "JORGE", "PEDRO", "REMIGIO", "EVARISTO",
    "RICARDO", "RODRIGO", "HUMBERTO", "ASTERIO", "RONALDO", "WALKER", "RAMIRO",
    "WILSON", "ALBERTO", "MARIO", "FERNANDO", "ALVARO", "JOHHANES", "BENJAMIN",
    "GABINO", "MARTIN", "SILVERIO", "FROILAN", "PASTOR", "ISIDORO", "MARCELO",
    "ALBANO", "ISAAC", "FREDDY", "ZENON", "HECTOR", "ABEL", "ABELARDO", "ALEJANDRO",
    "VICTOR", "MIGUEL", "ANGEL", "DANIEL", "DAVID", "EDUARDO", "RAUL", "OSCAR",
    "SERGIO", "ROBERTO", "PABLO", "DIEGO", "MARCOS", "HUGO", "RUBEN", "NESTOR",
}


@dataclass
class ParsedDocument:
    """Structured metadata extracted from a single clinical file."""

    entry: RawFileEntry
    role: str  # ADMISION | DEFUNCION | ALTA | INFORME | EVOLUCION
    doc_date: Optional[date]
    text: str
    patient_name: Optional[str]
    age_years: Optional[int]
    sex: str
    origin_service: Optional[str]
    document_id: Optional[str]
    day_of_stay: Optional[int]
    is_postoperative: bool
    diagnoses: list[str]
    declared_death: bool
    declared_alta_solicitada: bool
    declared_alta: bool


def extract_date_str(text: str, default_year: Optional[int] = None) -> Optional[date]:
    """Parse DD/MM/YY, DD.MM.YYYY, DD..MM.YY or DD MM YY into a valid date."""
    m = re.search(r"\b(\d{1,2})\s*[./\-\s]{1,2}\s*(\d{1,2})\s*[./\-\s]{1,2}\s*(\d{2,4})\b", text)
    if not m:
        return None
    d_i, m_i, y_raw = int(m.group(1)), int(m.group(2)), m.group(3)
    if len(y_raw) == 2:
        y_i = 2000 + int(y_raw)
    elif len(y_raw) == 4:
        y_i = int(y_raw)
    else:
        return None
    if default_year and abs(y_i - default_year) > 3:
        return None
    if not (2018 <= y_i <= 2030 and 1 <= m_i <= 12 and 1 <= d_i <= 31):
        return None
    try:
        return date(y_i, m_i, d_i)
    except ValueError:
        return None


def resolve_doc_date(
    filename: str, first_lines: str, folder_year: Optional[int], folder_month: Optional[int]
) -> Optional[date]:
    """Resolve document date while guarding against copy-paste year/month typos in titles."""
    fn_date = extract_date_str(filename, default_year=folder_year)
    txt_date = extract_date_str(first_lines, default_year=folder_year)

    if fn_date and txt_date:
        if folder_year and folder_month:
            fn_matches_folder = (fn_date.year == folder_year and fn_date.month == folder_month) or (
                folder_month == 1 and fn_date.year == folder_year - 1 and fn_date.month == 12
            )
            txt_matches_folder = (txt_date.year == folder_year and txt_date.month == folder_month) or (
                folder_month == 1 and txt_date.year == folder_year - 1 and txt_date.month == 12
            )
            if fn_matches_folder and not txt_matches_folder:
                return fn_date
            if txt_matches_folder and not fn_matches_folder:
                return txt_date
            if fn_date.year == folder_year and txt_date.year != folder_year:
                return fn_date
            if txt_date.year == folder_year and fn_date.year != folder_year:
                return txt_date
        # Filename timestamps are typically updated per save even when header template text retains an older day
        return fn_date
    return fn_date or txt_date


def classify_role(filename: str, first_lines: str) -> str:
    """Classify document role from filename and document title lines."""
    fn = norm_upper(filename)
    head = norm_upper(first_lines)
    combined = f"{fn}\n{head}"

    if any(k in fn for k in ("DEFUN", "OBITO", "FALLEC")) or any(
        k in head
        for k in (
            "NOTA DE DEFUNCION",
            "NOTA DE PARO Y DEFUNCION",
            "NOTA DE OBITO",
            "CERTIFICADO MEDICO DE DEFUNCION",
            "CERTIFICADO DE DEFUNCION",
            "DIAGNOSTICOS DE DEFUNCION",
        )
    ):
        return "DEFUNCION"
    if any(k in fn for k in ("ALTA", "EPICRISIS", "EGRESO")) or re.search(
        r"\b(NOTA\s+DE\s+ALTA|RESUMEN\s+DE\s+ALTA|INFORME\s+DE\s+ALTA|EVOLUCION\s+[YDE]+\s+ALTA|"
        r"INDICACIONES\s+(?:DE\s+)?ALTA|ALTA\s+(?:DE\s+(?:SALAS\s+DE\s+)?|POR\s+)?U\.?[CT]\.?I\.?|"
        r"NOTA\s+DE\s+EGRESO|EGRESO\s+DE\s+U[CT]I|EPICRISIS|CONDICIONES\s+DE\s+ALTA|NOTA\s+DE\s+TRASLADO)\b",
        head,
    ):
        return "ALTA"
    if any(k in fn for k in ("INFORME", "CERTIFICADO", "CONSENTIMIENTO", "ECOCARDIO")) or head.startswith(
        ("INFORME", "CERTIFICADO")
    ):
        return "INFORME"
    if any(k in fn for k in ("ADMISION", "ADMI", "INGRESO")) or re.search(r"\bAD\b", fn) or any(
        k in head for k in ("NOTA DE ADMISION", "ADMISION A UCI", "ADMISION A UTI", "ADMISION UCI", "ADMISION UTI", "NOTA DE INGRESO")
    ):
        return "ADMISION"
    if "EVOLUCION" in combined:
        return "EVOLUCION"
    return "EVOLUCION"


BAD_FOLDER_PATIENT_NAMES = {
    "ALTAS", "ALTA", "DEFUNCION", "DEFUNCIONES", "NUEVA CARPETA",
    "PACIENTES", "PACIENTE", "PACIENTES OLIVOS A", "VARIOS", "DESCONOCIDO",
    "ENERO", "FEBRERO", "MARZO", "ABRIL", "MAYO", "JUNIO",
    "JULIO", "AGOSTO", "SEPTIEMBRE", "SETIEMBRE", "OCTUBRE", "NOVIEMBRE", "DICIEMBRE",
}


_BAD_NAME_WORDS_RE = re.compile(
    r"\b("
    r"DERIVAD[OA]|TRANSFERID[OA]|REFERID[OA]|TRASLADAD[OA]|"
    r"CAJA\s+(?:BANCARIA|NACIONAL|PETROLERA|CNS|CORDES|COSSMIL)|SEGURO\s+SOCIAL|"
    r"CIUDAD\s+DE|HOSPITAL|CLINICA|QUIROFANO|POSTCIRUGIA|POSCIRUGIA|"
    r"POSTOPERATORIO|POSOPERATORIO|TOLERA|DIETA|BLANDA|HIPOGRASA|"
    r"EVOLUCION|DIAGNOSTIC\w*|INGRESA|EGRESA|ACTUALMENTE|ESTABLE|HEMODINAMIC\w*|"
    r"VENTILAD[OA]|INTUBAD[OA]|EXTUBAD[OA]|FALLEC\w*|OBITO|MASCULIN[OA]|FEMENIN[OA]|"
    r"CONSCIENTE|ORIENTAD[OA]|AÑOS|ANOS|MESES|SERVICIO|TERAPIA|INTENSIVA|"
    r"UTI|UCI|PISO|SALA|CURSA|PRESENTA|REFIERE|CUADRO|CLINIC[OA]|HISTORIA|IDENTIFICACION"
    r")\b",
    re.IGNORECASE,
)


def clean_and_validate_patient_name(raw: Optional[str]) -> Optional[str]:
    """Normalize and reject clinical prose, insurance strings, or noise words."""
    if not raw:
        return None
    cand = re.sub(r"[-–—]+", " ", raw)
    cand = re.sub(r"\s+", " ", cand).strip(" .:-_\"'“”()")
    if not cand or re.search(r"\d", cand):
        return None
    up = norm_upper(cand)
    # Strip trailing clinical clauses if accidentally captured
    up = re.split(
        r"\s+\b(?:DE\s+\d+\s*ANOS|CON\s+(?:EL\s+)?DIAGNOSTIC|INTERNAD[OA]|TRANSFERID[OA]|"
        r"DERIVAD[OA]|TRASLADAD[OA]|INGRESA|CON\s+ANTECEDENT|CON\s+HISTORIA|PORTADOR|"
        r"QUIEN\s+CURSA|DE\s+SEXO|SEXO|MASCULIN|FEMENIN|PROCEDENTE|CAJA\s+BANCARIA|"
        r"CAJA\s+NACIONAL|SEGURO)\b",
        up,
        maxsplit=1,
    )[0].strip(" .:-")
    # Iteratively strip leading noisy tokens ("PACIENTE ", "DE ", "NOMBRE ", etc.)
    while True:
        new_up = re.sub(
            r"^(?:PACIENTE|NOMBRES?(?:\s+Y\s+APELLIDOS?)?|APELLIDOS?|DE|DEL|SR\.?|SRA\.?|SRTA\.?|DON|DONA|N\.?N\.?)\s+",
            "",
            up,
        ).strip(" .:-")
        if new_up == up:
            break
        up = new_up

    tokens = [t for t in up.split() if len(t) >= 2 or t in {"Y", "DE"}]
    if len(tokens) < 2 or len(tokens) > 7:
        return None
    if tokens[0] in {"EN", "CON", "QUE", "SIN", "POR", "PARA", "DESDE", "HACIA", "SOBRE", "AL", "EL", "LA", "LOS", "LAS", "UN", "UNA", "DE", "DEL", "ES", "SE"}:
        return None
    if _BAD_NAME_WORDS_RE.search(up):
        return None
    return up


def names_share_token(name_a: Optional[str], name_b: Optional[str]) -> bool:
    """Return True if two names share at least one meaningful word or 4-char surname prefix."""
    if not name_a or not name_b:
        return False
    stop = {"DE", "LA", "DEL", "LOS", "LAS", "Y"}
    ta = [t for t in norm_upper(name_a).split() if len(t) >= 2 and t not in stop]
    tb = [t for t in norm_upper(name_b).split() if len(t) >= 2 and t not in stop]
    if not ta or not tb:
        return False
    if set(ta) & set(tb):
        return True
    for a in ta:
        if len(a) >= 4:
            for b in tb:
                if len(b) >= 4 and (a[:4] == b[:4] or a in b or b in a):
                    return True
    return False


def infer_sex(name: Optional[str], text: str) -> str:
    """Infer biological sex from clinical text markers and Spanish given names."""
    low = norm_lower(text)
    if re.search(r"\b(sexo\s*:?\s*femenino|paciente\s+mujer|femenina|cesarea|cesareas|histerectomia|puerperio|embarazo|dada de alta|algica|taquipneica|orientada|hipertensa)\b", low):
        return "F"
    if re.search(r"\b(sexo\s*:?\s*masculino|paciente\s+varon|masculino|hiperplasia prostatica|dado de alta|algico|taquipneico|orientado|hipertenso)\b", low):
        return "M"
    if name:
        tokens = [t for t in norm_upper(name).split() if len(t) > 1]
        for tok in tokens:
            if tok in FEMALE_NAMES:
                return "F"
            if tok in MALE_NAMES:
                return "M"
    return "UNKNOWN"


def extract_ident_fields(text: str) -> tuple[Optional[str], Optional[int], Optional[str], Optional[int], Optional[str]]:
    """Extract patient_name, age_years, origin_service, day_of_stay, and CI/HCL."""
    name: Optional[str] = None
    age: Optional[int] = None
    origin: Optional[str] = None
    day_of_stay: Optional[int] = None
    doc_id: Optional[str] = None

    # Look at the first ~30 lines for identification sentence
    lines = [ln.strip() for ln in text.splitlines() if ln.strip()]
    head_block = " ".join(lines[:30])

    # Try explicit label patterns across multiple matches so prose matches don't block real name matches
    name_patterns = [
        r"(?:Nombre(?:\s+y\s+apellido)?s?|Apellidos?\s+y\s+nombres?)\s*:?\s+([A-ZÁÉÍÓÚÑÜa-záéíóúñü\s\-]{4,75}?)(?:\s+de\s+(\d{1,3})\s*a[ñn]os|,|\.|;|\s+cursa|\s+ingresa|\s+con\s+C\.?I\.?|\s+edad|\s+sexo|\s+H\.?C\.?|$)",
        r"(?:IDENTIFICACI[OÓ]N\s+(?:DEL\s+)?PACIENTE\s*:?\s*)?(?:Paciente|Nombre)\s*:?\s+([A-ZÁÉÍÓÚÑÜa-záéíóúñü\s\-]{4,75}?)(?:\s+de\s+(\d{1,3})\s*a[ñn]os|,|\.|;|\s+cursa|\s+ingresa|\s+procedente|\s+derivad|\s+con\s+(?:C\.?I\.?|H\.?C\.?)|\s+sexo|\s+edad|$)",
    ]
    for rx in name_patterns:
        for m_pac in re.finditer(rx, head_block, re.IGNORECASE):
            cand_valid = clean_and_validate_patient_name(m_pac.group(1))
            if cand_valid and name is None:
                name = cand_valid
            if age is None and m_pac.group(2):
                age_val = int(m_pac.group(2))
                if 0 < age_val <= 115:
                    age = age_val
            if name is not None and age is not None:
                break
        if name is not None:
            break

    # Check consecutive lines (e.g. "PACIENTE:" followed on the next line by "MILTHON JAVIER LUNA MAMANI")
    if name is None:
        for i, ln in enumerate(lines[:20]):
            if re.match(r"^(?:IDENTIFICACI[OÓ]N\s+(?:DEL\s+)?PACIENTE|PACIENTE|NOMBRE(?:\s+COMPLETO|\s+Y\s+APELLIDOS?)?)\s*:?$", ln, re.IGNORECASE):
                if i + 1 < len(lines):
                    cand_valid = clean_and_validate_patient_name(lines[i + 1])
                    if cand_valid:
                        name = cand_valid
                        break

    if age is None:
        m_age = re.search(r"\b(?:de|edad\s*:?)\s+(\d{1,3})\s*a[ñn]os\b", head_block, re.IGNORECASE)
        if m_age and 0 < int(m_age.group(1)) <= 115:
            age = int(m_age.group(1))

    m_orig = re.search(
        r"(?:procedente|ingresa|transferid[oa]|derivad[oa]|trasladad[oa])\s+(?:del?\s+servicio\s+de\s+|desde\s+(?:el\s+servicio\s+de\s+)?|de\s+(?:salas\s+de\s+)?|de\s+)([A-ZÁÉÍÓÚÑa-záéíóúñ0-9/\s\-]{3,55}?)(?:\s+con\s+los|\s+en\s+su|\s+para\s+|\.|,|;|$)",
        head_block,
        re.IGNORECASE,
    )
    if m_orig:
        origin = re.sub(r"\s+", " ", m_orig.group(1)).strip(" .:-")
    elif re.search(r"\b(postoperatorio|posoperatorio|post\s+operad[oa])\b.{0,35}\b(?:cirugia|quirofano)\b", head_block, re.IGNORECASE):
        origin = "Quirófano"

    m_day = re.search(
        r"cursa\s+(?:su\s+)?(\d{1,3})(?:ro|do|to|vo|mo|no|°|º)?\s+d[ií]a\s+de\s+internaci[oó]n",
        head_block,
        re.IGNORECASE,
    )
    if m_day:
        day_of_stay = int(m_day.group(1))

    # CI or HCL (careful not to match HCO3)
    m_id = re.search(
        r"(?:H\.?\s*C\.?\s*L\.?|HISTORIA\s+CL[IÍ]NICA|N[°º]?\s*HISTORIA|\bC\.?\s*I\.?)\s*:?\s*([0-9]{4,12}(?:\s*[A-Z]{1,3})?)\b",
        head_block,
        re.IGNORECASE,
    )
    if m_id:
        doc_id = re.sub(r"\s+", "", m_id.group(1)).upper()

    return name, age, origin, day_of_stay, doc_id


DIAG_STOP_RE = re.compile(
    r"^(?:(?:[IVX]+|\d+)\s*[\.\-\)]+\s*)?(?:PROBLEMAS\s+ACTIVOS|PROBLEMAS\s+ESPECIFICOS|LABORATORIO|EXAMENES|GASOMETRIA|ELECTROCARDIOGRAMA|REVISION\s+POR\s+SISTEMAS|PLAN\b|INDICACIONES|CONDUCTA|TRATAMIENTO|MEDICACION|DR\.|DRA\.|EVOLUCION|RESUMEN|INTERCONSULTA|MOTIVO\s+DE\s+INTERNACION|ESTADO\s+INICIAL|DIAS\s+DE\s+INTERNACION)",
    re.IGNORECASE,
)

DIAG_HEADER_RE = re.compile(
    r"^(?:(?:[IVX]+|\d+)\s*[\.\-\)]+\s*)?(?:DIAGN[OÓ]STIC[OA](?:\(S\)|S)?(?:\s+[A-Z0-9\.\(\)\/\- ]{0,60})?|IMPRESI[OÓ]N\s+DIAGN[OÓ]STICA)\s*:?$",
    re.IGNORECASE,
)


def _is_diag_header(up: str) -> bool:
    if len(up) > 90:
        return False
    return bool(
        DIAG_HEADER_RE.match(up)
        or re.search(r"DIAGN[OÓ]STIC[OA](?:\(S\)|S)?\s*(?:ACTUAL\w*|DE\s+INGRESO|DE\s+EGRESO|UTI\s+EGRESO|CL[IÍ]NICOS|DEFINITIVOS)?(?:\s*\([^)]*\))?\s*[\.:]?$", up)
        or "SIGUIENTES DIAGNOSTICOS" in up
    )


def extract_diagnoses(text: str) -> list[str]:
    """Extract diagnosis list items from clinical note sections."""
    lines = [ln.strip() for ln in text.splitlines() if ln.strip()]
    diagnoses: list[str] = []
    capturing = False

    for ln in lines:
        up = norm_upper(ln)
        if not capturing:
            if _is_diag_header(up):
                capturing = True
                if ":" in ln:
                    tail = ln.split(":", 1)[1].strip()
                    if tail and len(tail) > 3 and not re.match(r"^(DE|ACTUALES|UTI|UCI)$", norm_upper(tail)):
                        diagnoses.append(tail)
                continue
        else:
            if _is_diag_header(up):
                continue
            if DIAG_STOP_RE.match(up):
                break
            # Stop if long prose narrative paragraph starts after diagnoses
            if len(ln) > 500 and not re.match(r"^(\d+[\.\)\-]|[•●\-*])", ln):
                break
            if re.match(r"^(?:PACIENTE\s+(?:CON|QUE|DE)|SE\s+DECLARA|SE\s+REALIZA|ACTUALMENTE|AL\s+MOMENTO)\b", up) and len(ln) > 100:
                break
            cleaned = re.sub(r"^(?:\d+[\.\)\-\s]+|[•●\-*]+\s*)", "", ln).strip()
            cleaned = re.sub(r"\s+", " ", cleaned)
            if len(cleaned) >= 3:
                diagnoses.append(cleaned)
            if len(diagnoses) >= 20:
                break

    # Deduplicate preserving order
    seen: set[str] = set()
    unique: list[str] = []
    for d in diagnoses:
        k = norm_upper(d)
        if k not in seen:
            seen.add(k)
            unique.append(d)
    return unique


def parse_document(
    entry: RawFileEntry,
    folder_year: Optional[int],
    folder_month: Optional[int],
    doc_reader: Optional[DocComReader] = None,
) -> ParsedDocument:
    """Read and parse a single clinical document."""
    text = read_document_bytes(entry.filename, entry.data, doc_reader=doc_reader)
    lines = [ln.strip() for ln in text.splitlines() if ln.strip()]
    role_head_lines = "\n".join(lines[:15])
    date_head_lines = "\n".join(lines[:8])

    role = classify_role(entry.filename, role_head_lines)
    doc_date = resolve_doc_date(entry.filename, date_head_lines, folder_year, folder_month)
    name, age, origin, day_of_stay, doc_id = extract_ident_fields(text)
    sex = infer_sex(name, text[:2500])
    diagnoses = extract_diagnoses(text)

    low_all = norm_lower(text)
    low_fn = norm_lower(entry.filename)
    is_postop = bool(
        re.search(
            r"\b(postoperatorio|post operatorio|posoperatorio|post opertorio|posoperado|post operado|posquirurgico|postquirurgico|quirofano|po inmediato|po mediato|p\.o\.?\s*(?:inmediato|mediato|alejado)?|post angioplastia|cirugia cardiaca)\b",
            low_all[:3500],
        )
    )
    low_no_risk_death = re.sub(
        r"\b(?:riesgo(?:\s+inminente|\s+elevado|\s+alto)?\s+de|posibilidad\s+de|escenario\s+de|probable|eventual)\s+fallecimiento\b",
        " ",
        low_all,
    )
    declared_death = role == "DEFUNCION" or bool(
        re.search(
            r"\b(se declara defuncion|certificado de defuncion|paciente fallece|fallecio|nota de defuncion|"
            r"parada cardiorrespiratoria irreversible|se constata(?:\s+su)?\s+fallecimiento|"
            r"fallecimiento\s+a\s+(?:las\s+|horas)|diagnosticos?\s+de\s+defuncion)\b",
            low_no_risk_death,
        )
    )
    declared_alta_solicitada = bool(
        re.search(r"\b(alta solicitada|alta voluntaria|alta a solicitud|retiro voluntario)\b", f"{low_fn} {low_all}")
    )
    low_clean_alta = re.sub(
        r"\b(?:sin\s+(?:criterio|criterios|posibilidad)\s+de|no\s+(?:amerita|candidato\s+a|en\s+condiciones\s+de)|"
        r"probable|posible|pendiente\s+(?:de\s+)?|evaluar(?:\s+para)?|valorar(?:\s+para)?|futuro|eventual)\s+(?:su\s+)?(?:alta|traslado|egreso)\b|"
        r"\b(?:fibrilacion\s+auricular\s+(?:con|de)|hemorragia\s+digestiva|obstruccion\s+intestinal)\s+alta\b",
        " ",
        low_all,
    )
    alta_body_rx = (
        r"\b("
        r"(?:dad[oa]|se\s+(?:decide|indica|otorga|autoriza|da))\s+(?:su\s+)?alta(?:\s+(?:medica|hospitalaria|de\s+(?:salas\s+de\s+)?u\.?[ct]\.?i\.?|por\s+u\.?[ct]\.?i\.?|por\s+terapia\s+intensiva|por\s+unidad\s+de\s+cuidados\s+intensivos))?|"
        r"alta\s+(?:medica|hospitalaria|de\s+(?:salas\s+de\s+)?u\.?[ct]\.?i\.?|por\s+u\.?[ct]\.?i\.?|por\s+terapia\s+intensiva|por\s+unidad\s+de\s+cuidados\s+intensivos|u\.?c\.?i\.?|u\.?t\.?i\.?)|"
        r"es\s+trasladad[oa]\s+a\s+(?:pisos?|salas?(?:\s+generales|\s+comunes)?|domicilio|servicio\s+de)|"
        r"se\s+traslada\s+a\s+(?:pisos?|salas?(?:\s+generales|\s+comunes)?|domicilio)|"
        r"(?:pasa|paso|egresa)\s+a\s+(?:pisos?|salas?(?:\s+generales|\s+comunes)?|hospitalizacion|terapia\s+intermedia|ucim|domicilio)|"
        r"indicaciones\s+(?:de\s+)?alta\s+de\s+u\.?[ct]\.?i\.?|"
        r"nota\s+de\s+alta|resumen\s+de\s+egreso|condiciones\s+de\s+alta"
        r")\b"
    )
    declared_alta = role == "ALTA" or (
        role != "ADMISION" and bool(re.search(alta_body_rx, low_clean_alta))
    )

    return ParsedDocument(
        entry=entry,
        role=role,
        doc_date=doc_date,
        text=text,
        patient_name=name,
        age_years=age,
        sex=sex,
        origin_service=origin,
        document_id=doc_id,
        day_of_stay=day_of_stay,
        is_postoperative=is_postop,
        diagnoses=diagnoses,
        declared_death=declared_death,
        declared_alta_solicitada=declared_alta_solicitada,
        declared_alta=declared_alta,
    )


def summarize_episode(
    episode_key: str,
    folder_paths: list[str],
    folder_patient_name: str,
    parsed_docs: list[ParsedDocument],
    indicaciones_dates: list[str],
    rules: list[CategoryRule],
    year: Optional[int],
    month: Optional[int],
    duplicate_files_skipped: int,
    in_altas_subdir: bool = False,
) -> dict[str, Any]:
    """Consolidate all documents of one ICU stay into the final structured episode JSON."""
    # Sort chronologically: dated docs first, undated at end
    dated = [d for d in parsed_docs if d.doc_date is not None]
    undated = [d for d in parsed_docs if d.doc_date is None]
    dated.sort(key=lambda d: (d.doc_date, 0 if d.role == "ADMISION" else 1))
    ordered = dated + undated

    adm_docs = [d for d in ordered if d.role == "ADMISION"]
    def_docs = [d for d in ordered if d.role == "DEFUNCION" or d.declared_death]
    alta_docs = [d for d in ordered if d.role == "ALTA" or d.declared_alta]
    inf_docs = [d for d in ordered if d.role == "INFORME"]
    evo_docs = [d for d in ordered if d.role == "EVOLUCION"]

    adm_doc = adm_docs[0] if adm_docs else (ordered[0] if ordered else None)
    if def_docs:
        close_doc = def_docs[-1]
    elif alta_docs:
        # Prefer formal EVOLUCIONES ALTA over INDICACIONES ALTA when sharing the same date
        alta_docs_sorted = sorted(
            alta_docs,
            key=lambda d: (d.doc_date or date.min, 0 if d.entry.area == "INDICACIONES" else 1),
        )
        close_doc = alta_docs_sorted[-1]
    elif evo_docs:
        close_doc = evo_docs[-1]
    elif ordered:
        close_doc = ordered[-1]
    else:
        close_doc = None

    # Best patient demographics across docs (prefer internal name when folder is generic like ALTAS/Nueva carpeta or overlapping)
    folder_up = norm_upper(folder_patient_name)
    folder_clean_ok = None if folder_up in BAD_FOLDER_PATIENT_NAMES else (clean_and_validate_patient_name(folder_patient_name) or folder_patient_name)
    candidate_names = [d.patient_name for d in ([adm_doc, close_doc] + ordered) if d and d.patient_name]
    patient_name = None
    if folder_clean_ok and len(folder_clean_ok.split()) >= 2:
        patient_name = next((n for n in candidate_names if names_share_token(n, folder_clean_ok)), None)
        if not patient_name:
            patient_name = folder_clean_ok
    else:
        patient_name = candidate_names[0] if candidate_names else folder_patient_name

    age = next((d.age_years for d in ([adm_doc, close_doc] + ordered) if d and d.age_years), None)
    doc_id = next((d.document_id for d in (inf_docs + ordered) if d and d.document_id), None)
    origin_service = next((d.origin_service for d in ([adm_doc] + ordered) if d and d.origin_service), None)
    sex = next((d.sex for d in ([adm_doc, close_doc] + ordered) if d and d.sex != "UNKNOWN"), "UNKNOWN")
    if sex == "UNKNOWN":
        sex = infer_sex(patient_name, "")

    is_postop = any(d.is_postoperative for d in ordered)

    # Stay status
    review_reasons: list[str] = []
    if def_docs:
        stay_status = "DEFUNCION"
    elif any(d.declared_alta_solicitada for d in ordered):
        stay_status = "ALTA_SOLICITADA"
    elif alta_docs:
        stay_status = "ALTA_UCI"
    elif in_altas_subdir and (adm_docs or len(ordered) >= 2):
        stay_status = "ALTA_UCI"
    else:
        stay_status = "SIN_NOTA_ALTA"
        review_reasons.append("Sin nota formal de alta o defunción (reconstruido desde evoluciones)")

    # Dates & Length of Stay
    all_dates = [d.doc_date for d in ordered if d.doc_date is not None]
    for ind_fn in indicaciones_dates:
        ind_dt = extract_date_str(ind_fn, default_year=year)
        if ind_dt:
            all_dates.append(ind_dt)

    if adm_doc and adm_doc.doc_date:
        adm_cands = [adm_doc.doc_date]
        for dt in all_dates:
            if 0 < (adm_doc.doc_date - dt).days <= 5:
                adm_cands.append(dt)
        admission_date = min(adm_cands)
    else:
        admission_date = min(all_dates) if all_dates else None
    discharge_date = close_doc.doc_date if (close_doc and close_doc.doc_date) else (max(all_dates) if all_dates else None)
    if all_dates and discharge_date and max(all_dates) > discharge_date and close_doc and close_doc.role == "EVOLUCION":
        discharge_date = max(all_dates)

    los_days: Optional[int] = None
    if admission_date and discharge_date:
        diff = (discharge_date - admission_date).days
        if diff >= 0:
            los_days = max(1, diff)
        else:
            review_reasons.append("Fecha de egreso anterior a admisión")
    if close_doc and close_doc.day_of_stay and (los_days is None or (not adm_docs and close_doc.day_of_stay > (los_days or 0))):
        los_days = close_doc.day_of_stay
        if not adm_docs:
            review_reasons.append(f"Estancia estimada por texto ('{close_doc.day_of_stay}° día de internación')")

    if not admission_date or not discharge_date:
        review_reasons.append("Falta fecha de ingreso o egreso")

    # Diagnoses (Observación 3a: promover cirugía/postoperatorio de readmisión/alta si la admisión fue solo pre-op)
    admission_dx = list(adm_doc.diagnoses) if adm_doc else []
    if not admission_dx:
        for d in ordered:
            if d.diagnoses:
                admission_dx = list(d.diagnoses)
                break

    discharge_dx = list(close_doc.diagnoses) if close_doc else []
    if not discharge_dx and ordered:
        for d in reversed(ordered):
            if d.diagnoses:
                discharge_dx = list(d.diagnoses)
                break

    postop_rx = re.compile(
        r"\b(p\.?o\.?|po\.?|posoperatorio|postoperatorio|post\s+operatorio|posoperado|post\s+operado|post\s+opertorio|reemplazo|recambio|plastia|revascularizacion|bypass|by\s+pass|puente\s+(?:arterial|venoso|aortocoronario)|craneotomia|craniectomia)\b",
        re.IGNORECASE,
    )
    adm_has_postop = any(postop_rx.search(norm_lower(x)) for x in admission_dx)
    if not adm_has_postop:
        promoted = []
        for d in ordered:
            if d is adm_doc:
                continue
            for dx_line in d.diagnoses:
                if postop_rx.search(norm_lower(dx_line)) and norm_upper(dx_line) not in {norm_upper(a) for a in admission_dx}:
                    promoted.append(dx_line)
        if promoted:
            is_postop = True
            admission_dx = promoted + admission_dx

    if not admission_dx and not discharge_dx:
        review_reasons.append("No se detectaron diagnósticos estructurados")

    extra_clinical = "\n".join(
        d.text[:2000] for d in ([adm_doc, close_doc] + ordered[:2] + inf_docs[:1]) if d and d.text
    )
    tax = classify_episode_diagnoses(admission_dx, discharge_dx, extra_clinical, rules)
    if "Postoperatorio General" in tax["categories"] or tax["is_cardiac_surgery"]:
        is_postop = True

    primary_dx = discharge_dx[0] if discharge_dx else (admission_dx[0] if admission_dx else None)

    # Compact excerpt for web audit without storing full raw Word files
    excerpt_parts: list[str] = []
    if adm_doc and adm_doc.text:
        excerpt_parts.append(f"=== {adm_doc.entry.filename} ===\n" + adm_doc.text[:1800])
    if close_doc and close_doc is not adm_doc and close_doc.text:
        excerpt_parts.append(f"=== {close_doc.entry.filename} ===\n" + close_doc.text[:1800])

    return {
        "episode_key": episode_key,
        "year": admission_date.year if admission_date else year,
        "month": admission_date.month if admission_date else month,
        "folder_paths": folder_paths,
        "patient_name": patient_name,
        "patient_name_folder": folder_patient_name,
        "document_id": doc_id,
        "age_years": age,
        "sex": sex,
        "origin_service": origin_service,
        "is_postoperative": is_postop,
        "is_cardiac_surgery": tax["is_cardiac_surgery"],
        "admission_date": admission_date.isoformat() if admission_date else None,
        "discharge_date": discharge_date.isoformat() if discharge_date else None,
        "los_days": los_days,
        "stay_status": stay_status,
        "primary_diagnosis": primary_dx,
        "admission_diagnoses": admission_dx,
        "discharge_diagnoses": discharge_dx,
        "categories": tax["categories"],
        "keywords": tax["keywords"],
        "diagnoses_classified": tax["diagnoses_classified"],
        "needs_review": len(review_reasons) > 0,
        "review_reasons": review_reasons,
        "duplicate_files_skipped": duplicate_files_skipped,
        "documents": [
            {
                "filename": d.entry.filename,
                "rel_path": d.entry.rel_path,
                "role": d.role,
                "doc_date": d.doc_date.isoformat() if d.doc_date else None,
                "md5": d.entry.md5,
            }
            for d in ordered
        ],
        "clinical_excerpt": "\n\n".join(excerpt_parts),
    }
