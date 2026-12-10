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
        return txt_date
    return fn_date or txt_date


def classify_role(filename: str, first_lines: str) -> str:
    """Classify document role from filename and document title lines."""
    fn = norm_upper(filename)
    head = norm_upper(first_lines)
    combined = f"{fn}\n{head}"

    if any(k in fn for k in ("DEFUN", "OBITO", "FALLEC")) or any(
        k in head for k in ("NOTA DE DEFUNCION", "NOTA DE PARO Y DEFUNCION", "NOTA DE OBITO")
    ):
        return "DEFUNCION"
    if any(k in fn for k in ("INFORME", "CERTIFICADO", "CONSENTIMIENTO", "ECOCARDIO")) or head.startswith(
        ("INFORME", "CERTIFICADO")
    ):
        return "INFORME"
    if any(k in fn for k in ("ALTA", "EPICRISIS", "EGRESO")) or any(
        k in head for k in ("NOTA DE ALTA", "EVOLUCION Y ALTA", "EVOLUCION DE ALTA", "ALTA DE UCI", "ALTA UCI", "EPICRISIS")
    ):
        return "ALTA"
    if any(k in fn for k in ("ADMISION", "ADMI", "INGRESO")) or re.search(r"\bAD\b", fn) or any(
        k in head for k in ("NOTA DE ADMISION", "ADMISION A UCI", "ADMISION UCI")
    ):
        return "ADMISION"
    if "EVOLUCION" in combined:
        return "EVOLUCION"
    return "EVOLUCION"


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

    # Look at the first ~25 lines for identification sentence
    lines = [ln.strip() for ln in text.splitlines() if ln.strip()]
    head_block = " ".join(lines[:25])

    # Pattern: Paciente NOMBRE COMPLETO de 56 años...
    m_pac = re.search(
        r"(?:Paciente|Nombre(?:\s+y\s+apellido)?s?)\s*:?\s+([A-ZÁÉÍÓÚÑÜa-záéíóúñü\s]{4,70}?)(?:\s+de\s+(\d{1,3})\s*a[ñn]os|,|\s+cursa|\s+ingresa|\s+con\s+C\.?I\.?)",
        head_block,
        re.IGNORECASE,
    )
    if m_pac:
        cand = re.sub(r"\s+", " ", m_pac.group(1)).strip(" .:-")
        # Avoid capturing generic words like "en mal estado"
        if len(cand.split()) >= 2 and not re.match(r"^(EN|CON|QUE|DEL|CURSA|INGRESA)\b", norm_upper(cand)):
            name = norm_upper(cand)
        if m_pac.group(2):
            age_val = int(m_pac.group(2))
            if 0 < age_val <= 115:
                age = age_val

    if age is None:
        m_age = re.search(r"\bde\s+(\d{1,3})\s*a[ñn]os\b", head_block, re.IGNORECASE)
        if m_age and 0 < int(m_age.group(1)) <= 115:
            age = int(m_age.group(1))

    m_orig = re.search(
        r"(?:procedente|ingresa)\s+(?:del?\s+servicio\s+de\s+|desde\s+(?:el\s+servicio\s+de\s+)?|de\s+(?:salas\s+de\s+)?)([A-ZÁÉÍÓÚÑa-záéíóúñ\s]{3,45}?)(?:\s+con\s+los|\s+en\s+|\.|,|$)",
        head_block,
        re.IGNORECASE,
    )
    if m_orig:
        origin = re.sub(r"\s+", " ", m_orig.group(1)).strip(" .:-")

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
    r"^(?:[IVX]+\s*[\.\-]+\s*)?(?:PROBLEMAS\s+ACTIVOS|PROBLEMAS\s+ESPECIFICOS|LABORATORIO|EXAMENES|GASOMETRIA|ELECTROCARDIOGRAMA|REVISION\s+POR\s+SISTEMAS|PLAN\b|INDICACIONES|CONDUCTA|TRATAMIENTO|MEDICACION|DR\.|DRA\.|EVOLUCION|RESUMEN|INTERCONSULTA)",
    re.IGNORECASE,
)


def extract_diagnoses(text: str) -> list[str]:
    """Extract diagnosis list items from clinical note sections."""
    lines = [ln.strip() for ln in text.splitlines() if ln.strip()]
    diagnoses: list[str] = []
    capturing = False

    for ln in lines:
        up = norm_upper(ln)
        if not capturing:
            if (
                re.search(r"DIAGN[OÓ]STICOS?\s*(ACTUALES|DE\s+INGRESO|DE\s+EGRESO|CL[IÍ]NICOS|DEFINITIVOS)?\s*:?$", up)
                or "SIGUIENTES DIAGNOSTICOS" in up
                or re.match(r"^(?:[IVX]+\s*[\.\-]+\s*)?DIAGN[OÓ]STICOS?\b", up)
            ):
                capturing = True
                # Check if inline diagnosis follows a colon
                if ":" in ln:
                    tail = ln.split(":", 1)[1].strip()
                    if tail and len(tail) > 3 and not re.match(r"^(DE|ACTUALES)$", norm_upper(tail)):
                        diagnoses.append(tail)
                continue
        else:
            if DIAG_STOP_RE.match(up):
                break
            # Stop if long prose narrative paragraph starts after diagnoses
            if len(ln) > 220 and not re.match(r"^(\d+[\.\)\-]|[•●\-*])", ln):
                break
            if re.match(r"^(?:PACIENTE|SE\s+DECLARA|SE\s+REALIZA|ACTUALMENTE|AL\s+MOMENTO)\b", up) and len(ln) > 80:
                break
            cleaned = re.sub(r"^(?:\d+[\.\)\-\s]+|[•●\-*]+\s*)", "", ln).strip()
            cleaned = re.sub(r"\s+", " ", cleaned)
            if len(cleaned) >= 3:
                diagnoses.append(cleaned)
            if len(diagnoses) >= 15:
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
    first_lines = "\n".join(lines[:4])

    role = classify_role(entry.filename, first_lines)
    doc_date = resolve_doc_date(entry.filename, first_lines, folder_year, folder_month)
    name, age, origin, day_of_stay, doc_id = extract_ident_fields(text)
    sex = infer_sex(name, text[:2500])
    diagnoses = extract_diagnoses(text)

    low_all = norm_lower(text)
    low_fn = norm_lower(entry.filename)
    is_postop = bool(
        re.search(
            r"\b(postoperatorio|post operatorio|posquirurgico|postquirurgico|quirofano|po inmediato|po mediato|post angioplastia|cirugia cardiaca)\b",
            low_all[:2500],
        )
    )
    declared_death = role == "DEFUNCION" or bool(
        re.search(
            r"\b(se declara defuncion|certificado de defuncion|paciente fallece|fallecio|nota de defuncion|parada cardiorrespiratoria irreversible)\b",
            low_all,
        )
    )
    declared_alta_solicitada = bool(
        re.search(r"\b(alta solicitada|alta voluntaria|alta a solicitud)\b", f"{low_fn} {low_all}")
    )
    declared_alta = role == "ALTA" or bool(
        re.search(r"\b(dada de alta de uci|dado de alta de uci|alta de uci|alta medica|alta hospitalaria)\b", low_all)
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
        close_doc = alta_docs[-1]
    elif evo_docs:
        close_doc = evo_docs[-1]
    elif ordered:
        close_doc = ordered[-1]
    else:
        close_doc = None

    # Best patient demographics across docs
    patient_name = next((d.patient_name for d in ([adm_doc, close_doc] + ordered) if d and d.patient_name), None)
    if not patient_name:
        patient_name = folder_patient_name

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
    else:
        stay_status = "SIN_NOTA_ALTA"
        review_reasons.append("Sin nota formal de alta o defunción (reconstruido desde evoluciones)")

    # Dates & Length of Stay
    all_dates = [d.doc_date for d in ordered if d.doc_date is not None]
    for ind_fn in indicaciones_dates:
        ind_dt = extract_date_str(ind_fn, default_year=year)
        if ind_dt:
            all_dates.append(ind_dt)

    admission_date = adm_doc.doc_date if (adm_doc and adm_doc.doc_date) else (min(all_dates) if all_dates else None)
    discharge_date = close_doc.doc_date if (close_doc and close_doc.doc_date) else (max(all_dates) if all_dates else None)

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

    # Diagnoses
    admission_dx = adm_doc.diagnoses if adm_doc else []
    if not admission_dx:
        for d in ordered:
            if d.diagnoses:
                admission_dx = d.diagnoses
                break

    discharge_dx = close_doc.diagnoses if close_doc else []
    if not discharge_dx and ordered:
        for d in reversed(ordered):
            if d.diagnoses:
                discharge_dx = d.diagnoses
                break

    if not admission_dx and not discharge_dx:
        review_reasons.append("No se detectaron diagnósticos estructurados")

    extra_clinical = "\n".join(
        d.text[:1500] for d in [adm_doc, close_doc] + inf_docs[:1] if d and d.text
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
