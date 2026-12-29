"""Inventory scanner, MD5 deduplicator, and folder/ZIP episode collector."""

from __future__ import annotations

import hashlib
import os
import re
import zipfile
from dataclasses import dataclass, field
from typing import Iterable, Optional

from readers import read_document_bytes
from taxonomy import clean_folder_patient_name, norm_upper


VALID_DOC_EXTS = {".docx", ".doc", ".pdf"}
MONTH_MAP = {
    "ENERO": 1,
    "FEBRERO": 2,
    "MARZO": 3,
    "ABRIL": 4,
    "MAYO": 5,
    "JUNIO": 6,
    "JULIO": 7,
    "AGOSTO": 8,
    "SEPTIEMBRE": 9,
    "SETIEMBRE": 9,
    "OCTUBRE": 10,
    "NOVIEMBRE": 11,
    "DICIEMBRE": 12,
}


@dataclass
class RawFileEntry:
    """Single clinical document inside a patient folder (from disk or ZIP)."""

    rel_path: str
    filename: str
    ext: str
    size: int
    md5: str
    data: bytes
    area: str  # "EVOLUCIONES" | "INDICACIONES" | "OTHER"


@dataclass
class PatientMonthFolder:
    """Grouped documents belonging to one patient folder in one year/month."""

    year: Optional[int]
    month: Optional[int]
    area: str
    folder_label: str
    patient_folder_raw: str
    patient_name_clean: str
    in_altas_subdir: bool
    files: list[RawFileEntry] = field(default_factory=list)
    indication_files: list[RawFileEntry] = field(default_factory=list)
    duplicate_files_skipped: int = 0
    indicaciones_dates: list[str] = field(default_factory=list)


def parse_year_month(parts: list[str]) -> tuple[Optional[int], Optional[int], str]:
    """Detect (year, month, area) from path segments."""
    year: Optional[int] = None
    month: Optional[int] = None
    area = "OTHER"

    for seg in parts:
        up = norm_upper(seg)
        if re.fullmatch(r"20\d{2}", up):
            year = int(up)
        if up == "EVOLUCIONES" or up == "EVOLUCION":
            area = "EVOLUCIONES"
        elif up == "INDICACIONES":
            area = "INDICACIONES"
        if month is None:
            for m_name, m_num in MONTH_MAP.items():
                if re.search(r"\b" + m_name + r"\b", up):
                    month = m_num
                    break
            if month is None:
                m_num_match = re.match(r"^0?(\d{1,2})\s*[.\- ]+[A-Z]+", up)
                if m_num_match and 1 <= int(m_num_match.group(1)) <= 12:
                    month = int(m_num_match.group(1))
    return year, month, area


def is_ignored_path(rel_path: str) -> bool:
    """Return True for temp files, downloads, statistics reports, and non-clinical artifacts."""
    parts = [p for p in rel_path.replace("\\", "/").split("/") if p]
    if not parts:
        return True
    fname = parts[-1]
    if fname.startswith("~$") or fname.startswith("."):
        return True
    if "CONSENTIMIENTO" in norm_upper(fname):
        return True
    ext = os.path.splitext(fname)[1].lower()
    if ext not in VALID_DOC_EXTS:
        return True
    upper_parts = [norm_upper(p) for p in parts[:-1]]
    for up in upper_parts:
        if "DESCARGA" in up or "ESTADIST" in up or up in {"BY CLAUDE", "BY PINPOINT"}:
            return True
    return False


def _extract_patient_folder(parts: list[str]) -> tuple[str, bool]:
    """Identify the canonical patient folder segment and whether it sits under ALTAS/."""
    # Typical paths:
    #   2024 / EVOLUCIONES / 1. ENERO / ALTAS / JUAN PEREZ / file.docx
    #   PACIENTES UTI ... / 2024 / EVOLUCIONES / 10. OCTUBRE / MELVY RIOS / file.docx
    #   1. ENERO / ALTAS / JUAN PEREZ / JUAN PEREZ - copia / file.docx
    in_altas = any(
        re.search(r"\bALTAS?\b|\bDEFUNCION\w*", norm_upper(p)) for p in parts[:-1]
    )
    # Find index after month folder (or after EVOLUCIONES/INDICACIONES)
    start_idx = 0
    for idx, seg in enumerate(parts[:-1]):
        up = norm_upper(seg)
        if any(m in up for m in MONTH_MAP):
            start_idx = idx + 1
    candidates = parts[start_idx:-1]
    # Skip ALTAS / 01. ALTAS wrapper folder
    filtered: list[str] = []
    for seg in candidates:
        up = norm_upper(seg)
        if re.fullmatch(r"(\d+[\.\s\-_]*)?(ALTA|ALTAS|ALTA\s+SOLICITADA|ALTAS\s+SOLICITADAS|DEFUNCION|DEFUNCIONES|TRASLADOS?)", up):
            continue
        filtered.append(seg)
    if filtered:
        return filtered[0], in_altas
    if len(parts) >= 2:
        return parts[-2], in_altas
    return "DESCONOCIDO", in_altas


def _iter_source_files(source_path: str) -> Iterable[tuple[str, bytes]]:
    """Yield (relative_posix_path, bytes) from either a folder tree or a .zip archive."""
    if os.path.isfile(source_path) and source_path.lower().endswith(".zip"):
        with zipfile.ZipFile(source_path, "r") as zf:
            for info in zf.infolist():
                if info.is_dir():
                    continue
                yield info.filename.replace("\\", "/"), zf.read(info.filename)
    elif os.path.isdir(source_path):
        root_abs = os.path.abspath(source_path)
        root_name = os.path.basename(root_abs)
        for cur_root, _, files in os.walk(root_abs):
            for fname in files:
                if fname.startswith("~$") or fname.startswith("."):
                    continue
                full = os.path.join(cur_root, fname)
                rel = os.path.relpath(full, root_abs).replace("\\", "/")
                full_rel = f"{root_name}/{rel}"
                if is_ignored_path(full_rel):
                    continue
                try:
                    with open(full, "rb") as handle:
                        yield full_rel, handle.read()
                except PermissionError:
                    continue
    else:
        raise FileNotFoundError(f"Ruta no encontrada o formato no soportado: {source_path}")


def scan_source(source_path: str) -> tuple[list[PatientMonthFolder], dict[str, int]]:
    """Scan folder or ZIP, deduplicate identical files per folder, and collect episodes."""
    stats = {
        "total_files_seen": 0,
        "ignored_files": 0,
        "evoluciones_files_kept": 0,
        "indicaciones_files_seen": 0,
        "md5_duplicates_within_folder": 0,
    }

    evo_groups: dict[tuple[Optional[int], Optional[int], str], PatientMonthFolder] = {}
    ind_dates_by_key: dict[tuple[Optional[int], Optional[int], str], list[str]] = {}

    for rel_path, data in _iter_source_files(source_path):
        stats["total_files_seen"] += 1
        if is_ignored_path(rel_path):
            stats["ignored_files"] += 1
            continue

        parts = [p for p in rel_path.split("/") if p]
        year, month, area = parse_year_month(parts[:-1])
        patient_raw, in_altas = _extract_patient_folder(parts)
        patient_clean = clean_folder_patient_name(patient_raw) or norm_upper(patient_raw)
        fname = parts[-1]

        # If area is OTHER (e.g. user uploaded a single patient folder directly), treat as EVOLUCIONES
        if area == "INDICACIONES":
            stats["indicaciones_files_seen"] += 1
            m_date = re.search(r"(\d{1,2})[./-](\d{1,2})[./-](\d{2,4})", fname)
            if m_date:
                ind_dates_by_key.setdefault((year, month, patient_clean), []).append(fname)
            up_fn = norm_upper(fname)
            rescue_ind = bool(
                re.search(
                    r"\b(ALTA|EGRESO|EPICRISIS|DEFUN\w*|OBITO|FALLEC\w*|TRASLADO|ADMISION|INGRESO)\b",
                    up_fn,
                )
            )
            if not rescue_ind and fname.lower().endswith((".docx", ".pdf")):
                try:
                    txt_hdr = read_document_bytes(fname, data)
                    hdr_lines = "\n".join(ln.strip()[:120] for ln in txt_hdr.splitlines() if ln.strip())
                    head10 = norm_upper("\n".join(hdr_lines.splitlines()[:10]))
                    if re.search(
                        r"\b(INDICACIONES\s+(?:DE\s+)?ALTA|ALTA\s+(?:DE\s+)?(?:U\.?C\.?I\.?|U\.?T\.?I\.?)|EGRESO\s+DE\s+U[CT]I|EPICRISIS|DEFUN\w*|OBITO|FALLEC\w*|TRASLADO\s+A\s+(?:PISO|SALAS?)|SOLICITUD\s+DE\s+ALTA|ALTA\s+VOLUNTARIA|ALTA\s+SOLICITADA)\b",
                        head10,
                    ):
                        rescue_ind = True
                except Exception:
                    rescue_ind = False

            key = (year, month, patient_clean)
            if key not in evo_groups:
                folder_label = "/".join(
                    str(x) for x in (year or "SIN_ANIO", f"{month:02d}" if month else "00", patient_raw)
                )
                evo_groups[key] = PatientMonthFolder(
                    year=year,
                    month=month,
                    area="EVOLUCIONES" if rescue_ind else area,
                    folder_label=folder_label,
                    patient_folder_raw=patient_raw,
                    patient_name_clean=patient_clean,
                    in_altas_subdir=in_altas,
                )
            group = evo_groups[key]
            md5 = hashlib.md5(data).hexdigest()

            if not rescue_ind:
                if any(existing.md5 == md5 for existing in group.indication_files) or any(
                    existing.md5 == md5 for existing in group.files
                ):
                    group.duplicate_files_skipped += 1
                    stats["md5_duplicates_within_folder"] += 1
                    continue
                stats["indicaciones_therapy_kept"] = stats.get("indicaciones_therapy_kept", 0) + 1
                group.indication_files.append(
                    RawFileEntry(
                        rel_path=rel_path,
                        filename=fname,
                        ext=os.path.splitext(fname)[1].lower(),
                        size=len(data),
                        md5=md5,
                        data=data,
                        area=area,
                    )
                )
                continue
            stats["indicaciones_clinical_rescued"] = stats.get("indicaciones_clinical_rescued", 0) + 1

        stats["evoluciones_files_kept"] += 1
        key = (year, month, patient_clean)
        if key not in evo_groups:
            folder_label = "/".join(
                str(x) for x in (year or "SIN_ANIO", f"{month:02d}" if month else "00", patient_raw)
            )
            evo_groups[key] = PatientMonthFolder(
                year=year,
                month=month,
                area=area,
                folder_label=folder_label,
                patient_folder_raw=patient_raw,
                patient_name_clean=patient_clean,
                in_altas_subdir=in_altas,
            )

        md5 = hashlib.md5(data).hexdigest()
        group = evo_groups[key]
        if any(existing.md5 == md5 for existing in group.files):
            group.duplicate_files_skipped += 1
            stats["md5_duplicates_within_folder"] += 1
            continue

        group.files.append(
            RawFileEntry(
                rel_path=rel_path,
                filename=fname,
                ext=os.path.splitext(fname)[1].lower(),
                size=len(data),
                md5=md5,
                data=data,
                area=area,
            )
        )

    # Attach auxiliary INDICACIONES filenames when available
    for key, group in evo_groups.items():
        if key in ind_dates_by_key:
            group.indicaciones_dates = sorted(ind_dates_by_key[key])

    folders = sorted(
        evo_groups.values(),
        key=lambda g: (g.year or 0, g.month or 0, g.patient_name_clean),
    )
    return folders, stats
