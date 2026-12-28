"""Patient identity resolution, cross-month stay consolidation, and readmission detection."""

from __future__ import annotations

import difflib
import re
from dataclasses import dataclass, field
from datetime import date
from typing import Any, Optional

from clinical_parser import (
    BAD_FOLDER_PATIENT_NAMES,
    ParsedDocument,
    clean_and_validate_patient_name,
    extract_doc_therapies,
    names_share_token,
    parse_document,
    resolve_doc_date,
    summarize_episode,
)
from inventory import PatientMonthFolder
from readers import DocComReader, read_document_bytes
from taxonomy import CategoryRule, phonetic_tokens


def names_match_score(name_a: str, name_b: str) -> tuple[float, str]:
    """Compare two Spanish patient names and return (score 0..1, match_level)."""
    toks_a = set(phonetic_tokens(name_a))
    toks_b = set(phonetic_tokens(name_b))
    if not toks_a or not toks_b:
        return 0.0, "NONE"
    if toks_a == toks_b:
        return 1.0, "EXACT_PHONETIC"

    common = toks_a & toks_b
    rem_a = sorted(toks_a - common)
    rem_b = sorted(toks_b - common)
    if common and (
        (len(rem_a) == 1 and len(rem_b) == 2 and rem_a[0] in (rem_b[0] + rem_b[1], rem_b[1] + rem_b[0]))
        or (len(rem_b) == 1 and len(rem_a) == 2 and rem_b[0] in (rem_a[0] + rem_a[1], rem_a[1] + rem_a[0]))
    ):
        return 0.99, "EXACT_PHONETIC"

    key_a = " ".join(sorted(toks_a))
    key_b = " ".join(sorted(toks_b))
    ratio = difflib.SequenceMatcher(None, key_a, key_b).ratio()

    # Subset match like "WALKER BUSTAMANTE GARCIA" vs "RAMIRO WALKER BUSTAMANTE GARCIA"
    if len(common) >= 2 and (toks_a <= toks_b or toks_b <= toks_a):
        return max(ratio, 0.90), "SUBSET_TOKENS"

    # Fuzzy match for minor typos like "MENECES" vs "MENESES"
    if ratio >= 0.88 and len(common) >= 1:
        return ratio, "FUZZY_HIGH"
    if ratio >= 0.78 and len(common) >= 2:
        return ratio, "FUZZY_REVIEW"
    return ratio, "NONE"


@dataclass
class ParsedFolderBundle:
    """Folder along with its parsed clinical documents and date span."""

    folder: PatientMonthFolder
    docs: list[ParsedDocument]
    min_date: Optional[date]
    max_date: Optional[date]
    has_admission: bool
    has_formal_close: bool
    md5s: set[str]
    indications: list[dict[str, Any]] = field(default_factory=list)


def _month_index(year: Optional[int], month: Optional[int]) -> Optional[int]:
    if year is None or month is None:
        return None
    return year * 12 + (month - 1)


def _should_merge_consecutive(prev_b: ParsedFolderBundle, next_b: ParsedFolderBundle) -> bool:
    """Decide if two bundles of the same patient belong to the same ICU stay."""
    # Standalone follow-up INFORME MEDICO written right at or before prev discharge belongs to prev stay
    if next_b.docs and all(d.role == "INFORME" for d in next_b.docs):
        if prev_b.max_date and next_b.min_date and (next_b.min_date - prev_b.max_date).days <= 3:
            return True

    # INDICACIONES-only folder continuing a stay across month boundary or sharing folder dates
    if not next_b.docs and next_b.indications:
        if prev_b.max_date and next_b.min_date:
            gap = (next_b.min_date - prev_b.max_date).days
            if gap <= 5:
                return True
        elif _month_index(prev_b.folder.year, prev_b.folder.month) == _month_index(next_b.folder.year, next_b.folder.month):
            return True

    # Identical clinical docs copied across folders -> same stay if dates overlap or gap <= 14d
    if prev_b.md5s & next_b.md5s:
        if prev_b.max_date and next_b.min_date:
            if (next_b.min_date - prev_b.max_date).days <= 14:
                return True
        else:
            return True

    # Unclosed pre-op/draft carryover into the following month's ICU admission+alta (e.g. PUMA JUCHASARA / VEGA CABA)
    if not prev_b.has_formal_close:
        prev_fn = {d.entry.filename.strip().lower() for d in prev_b.docs if d.entry.filename}
        next_fn = {d.entry.filename.strip().lower() for d in next_b.docs if d.entry.filename}
        if prev_fn & next_fn:
            if not (prev_b.max_date and next_b.min_date) or (next_b.min_date - prev_b.max_date).days <= 35:
                return True
        m1_tmp = _month_index(prev_b.folder.year, prev_b.folder.month)
        m2_tmp = _month_index(next_b.folder.year, next_b.folder.month)
        if m1_tmp is not None and m2_tmp is not None and (m2_tmp - m1_tmp) == 1:
            if prev_b.max_date and next_b.min_date and -15 <= (next_b.min_date - prev_b.max_date).days <= 14:
                if len(prev_b.docs) <= 2 and all(d.role in {"ADMISION", "INFORME"} for d in prev_b.docs):
                    return True

    # Separate stays when there is an explicit >7-day clinical gap (except unclosed same-month notes e.g. SANDRA AGUIRRE 02->10/09)
    m1 = _month_index(prev_b.folder.year, prev_b.folder.month)
    m2 = _month_index(next_b.folder.year, next_b.folder.month)
    if prev_b.max_date and next_b.min_date:
        gap = (next_b.min_date - prev_b.max_date).days
        if gap > 7:
            if m1 is not None and m1 == m2 and not prev_b.has_formal_close and gap <= 15:
                return True
            return False

    if m1 is None or m2 is None:
        return False
    month_diff = m2 - m1
    if month_diff == 0:
        return True
    if month_diff != 1:
        return False

    # Adjacent month (month_diff == 1):
    if prev_b.max_date and next_b.min_date:
        gap = (next_b.min_date - prev_b.max_date).days
        if prev_b.has_formal_close and gap > 1:
            return False
        if next_b.has_admission and (gap > 2 or prev_b.has_formal_close):
            return False
        if -15 <= gap <= 7:
            return True
        return False

    if not next_b.has_admission:
        return True
    return False


def _split_bundle_on_internal_gap(bundle: ParsedFolderBundle) -> list[ParsedFolderBundle]:
    """Split a single folder only when clinical stay docs (or standalone indications) show a genuine >7-day gap."""
    if not bundle.docs and bundle.indications:
        dated_inds = sorted([i for i in bundle.indications if i.get("doc_date") is not None], key=lambda i: i["doc_date"])
        if len(dated_inds) < 2:
            return [bundle]
        ind_chunks: list[list[dict[str, Any]]] = [[dated_inds[0]]]
        for ind in dated_inds[1:]:
            if (ind["doc_date"] - ind_chunks[-1][-1]["doc_date"]).days > 7:
                ind_chunks.append([ind])
            else:
                ind_chunks[-1].append(ind)
        if len(ind_chunks) == 1:
            return [bundle]
        undated_inds = [i for i in bundle.indications if i.get("doc_date") is None]
        ind_chunks[-1].extend(undated_inds)
        out_inds: list[ParsedFolderBundle] = []
        for ch_i in ind_chunks:
            dts = [x["doc_date"] for x in ch_i if x.get("doc_date") is not None]
            out_inds.append(
                ParsedFolderBundle(
                    folder=bundle.folder,
                    docs=[],
                    min_date=min(dts) if dts else None,
                    max_date=max(dts) if dts else None,
                    has_admission=False,
                    has_formal_close=False,
                    md5s={x["md5"] for x in ch_i},
                    indications=ch_i,
                )
            )
        return out_inds

    dated = sorted([d for d in bundle.docs if d.doc_date is not None], key=lambda d: (d.doc_date, 0 if d.role == "ADMISION" else 1))
    undated = [d for d in bundle.docs if d.doc_date is None]
    if len(dated) < 2:
        return [bundle]

    fy = bundle.folder.year
    # Keep non-INFORME dated clinical notes from within +/-1 year of folder for gap detection
    clinical_dated = [
        d for d in dated
        if d.role != "INFORME" and (fy is None or abs(d.doc_date.year - fy) <= 1)
    ]
    if len(clinical_dated) < 2:
        return [bundle]

    chunks: list[list[ParsedDocument]] = [[clinical_dated[0]]]
    for doc in clinical_dated[1:]:
        prev_doc = chunks[-1][-1]
        gap = (doc.doc_date - prev_doc.doc_date).days
        prev_closed = any(d.role in {"ALTA", "DEFUNCION"} or d.declared_death or d.declared_alta for d in chunks[-1])
        if gap > 7 and prev_closed:
            chunks.append([doc])
        else:
            chunks[-1].append(doc)

    if len(chunks) == 1:
        return [bundle]

    # Attach INFORME/historical/undated docs cleanly to the nearest matching chunk (or last chunk)
    extra_docs = [d for d in dated if d not in clinical_dated] + undated
    chunks[-1].extend(extra_docs)
    out: list[ParsedFolderBundle] = []
    for idx_ch, ch in enumerate(chunks):
        c_dates = [d.doc_date for d in ch if d.doc_date is not None]
        c_min = min(c_dates) if c_dates else None
        c_max = max(c_dates) if c_dates else None
        ch_inds: list[dict[str, Any]] = []
        if bundle.indications:
            for ind in bundle.indications:
                idt = ind.get("doc_date")
                if idt and c_min and c_max:
                    if (c_min - idt).days <= 2 and (idt - c_max).days <= 2:
                        ch_inds.append(ind)
                elif idx_ch == len(chunks) - 1:
                    ch_inds.append(ind)
        out.append(
            ParsedFolderBundle(
                folder=bundle.folder,
                docs=ch,
                min_date=c_min,
                max_date=c_max,
                has_admission=any(d.role == "ADMISION" for d in ch),
                has_formal_close=any(d.role in {"ALTA", "DEFUNCION"} or d.declared_death or d.declared_alta for d in ch),
                md5s={d.entry.md5 for d in ch},
                indications=ch_inds,
            )
        )
    return out


def build_episodes(
    folders: list[PatientMonthFolder],
    rules: list[CategoryRule],
    doc_reader: Optional[DocComReader] = None,
) -> tuple[list[dict[str, Any]], dict[str, int]]:
    """Parse all folders (EVOLUCIONES + INDICACIONES), merge stays, and mark repeat patients."""
    bundles: list[ParsedFolderBundle] = []
    for folder in folders:
        parsed_docs: list[ParsedDocument] = []
        for entry in folder.files:
            parsed_docs.append(
                parse_document(entry, folder.year, folder.month, doc_reader=doc_reader)
            )
        parsed_indications: list[dict[str, Any]] = []
        for ind_entry in getattr(folder, "indication_files", []):
            txt = read_document_bytes(ind_entry.filename, ind_entry.data, doc_reader=doc_reader)
            lines = [ln.strip() for ln in txt.splitlines() if ln.strip()]
            ind_dt = resolve_doc_date(ind_entry.filename, "\n".join(lines[:8]), folder.year, folder.month)
            parsed_indications.append(
                {
                    "filename": ind_entry.filename,
                    "rel_path": ind_entry.rel_path,
                    "md5": ind_entry.md5,
                    "doc_date": ind_dt,
                    "text": txt,
                    "therapies": extract_doc_therapies(txt),
                }
            )

        doc_dates = [d.doc_date for d in parsed_docs if d.doc_date is not None]
        ind_dates_all = [i["doc_date"] for i in parsed_indications if i.get("doc_date") is not None]
        if doc_dates:
            d_lo, d_hi = min(doc_dates), max(doc_dates)
            dates = doc_dates + [
                dt for dt in ind_dates_all
                if (d_lo - dt).days <= 3 and (dt - d_hi).days <= 3
            ]
        else:
            dates = ind_dates_all
        raw_bundle = ParsedFolderBundle(
            folder=folder,
            docs=parsed_docs,
            min_date=min(dates) if dates else None,
            max_date=max(dates) if dates else None,
            has_admission=any(d.role == "ADMISION" for d in parsed_docs),
            has_formal_close=any(d.role in {"ALTA", "DEFUNCION"} or d.declared_death or d.declared_alta for d in parsed_docs),
            md5s={d.entry.md5 for d in parsed_docs} | {i["md5"] for i in parsed_indications},
            indications=parsed_indications,
        )
        bundles.extend(_split_bundle_on_internal_gap(raw_bundle))

    # Cluster folders by patient identity across all months/years
    patient_clusters: list[dict[str, Any]] = []
    for b in bundles:
        # Use internal parsed name if folder is generic wrapper (ALTAS/FEBRERO/Nueva carpeta) or overlaps folder
        raw_fld = b.folder.patient_name_clean
        fld_clean = None if raw_fld in BAD_FOLDER_PATIENT_NAMES else (clean_and_validate_patient_name(raw_fld) or raw_fld)
        doc_names = [d.patient_name for d in b.docs if d.patient_name]
        if fld_clean and len(fld_clean.split()) >= 2:
            rep_name = next((n for n in doc_names if names_share_token(n, fld_clean)), None) or fld_clean
        else:
            rep_name = doc_names[0] if doc_names else raw_fld
        best_cluster = None
        best_score = 0.0
        best_level = "NONE"

        for cluster in patient_clusters:
            score, level = names_match_score(rep_name, cluster["canonical_name"])
            score2, level2 = names_match_score(b.folder.patient_name_clean, cluster["canonical_name"])
            if score2 > score and level2 != "NONE":
                score, level = score2, level2
            if level != "NONE" and score > best_score:
                best_score = score
                best_level = level
                best_cluster = cluster

        if best_cluster is not None and best_level in {"EXACT_PHONETIC", "SUBSET_TOKENS", "FUZZY_HIGH"}:
            best_cluster["bundles"].append((b, best_level, best_score))
            if len(rep_name) > len(best_cluster["canonical_name"]):
                best_cluster["canonical_name"] = rep_name
        else:
            patient_clusters.append(
                {
                    "canonical_name": rep_name,
                    "bundles": [(b, "ORIGIN", 1.0)],
                }
            )

    episodes_out: list[dict[str, Any]] = []
    seen_episode_keys: dict[str, int] = {}
    cross_month_merged = 0
    cross_month_md5_deduped = 0

    for cluster in patient_clusters:
        items = sorted(
            cluster["bundles"],
            key=lambda x: (
                x[0].min_date or date(x[0].folder.year or 1900, x[0].folder.month or 1, 1),
                x[0].folder.year or 0,
                x[0].folder.month or 0,
                0 if x[0].folder.area == "EVOLUCIONES" else 1,
            ),
        )

        # Group folders belonging to the same stay (matching against any existing stay group in reverse order)
        stay_groups: list[list[tuple[ParsedFolderBundle, str, float]]] = []
        for item in items:
            b = item[0]
            target_sg = None
            b_fns = {d.entry.filename.strip().lower() for d in b.docs if d.entry.filename}
            for sg in reversed(stay_groups):
                grp_bundles = [x[0] for x in sg]
                last_b = grp_bundles[-1]
                grp_min_dates = [gb.min_date for gb in grp_bundles if gb.min_date is not None]
                grp_max_dates = [gb.max_date for gb in grp_bundles if gb.max_date is not None]
                grp_md5s = set().union(*(gb.md5s for gb in grp_bundles))
                grp_has_close = any(gb.has_formal_close for gb in grp_bundles)
                grp_fns = {d.entry.filename.strip().lower() for gb in grp_bundles for d in gb.docs if d.entry.filename}
                agg_prev = ParsedFolderBundle(
                    folder=last_b.folder,
                    docs=[d for gb in grp_bundles for d in gb.docs],
                    min_date=min(grp_min_dates) if grp_min_dates else None,
                    max_date=max(grp_max_dates) if grp_max_dates else None,
                    has_admission=any(gb.has_admission for gb in grp_bundles),
                    has_formal_close=grp_has_close,
                    md5s=grp_md5s,
                    indications=[ind for gb in grp_bundles for ind in gb.indications],
                )
                if _should_merge_consecutive(last_b, b) or _should_merge_consecutive(agg_prev, b):
                    target_sg = sg
                    break
                if not grp_has_close and (grp_fns & b_fns):
                    if not (agg_prev.max_date and b.min_date) or (b.min_date - agg_prev.max_date).days <= 35:
                        target_sg = sg
                        break
            if target_sg is not None:
                target_sg.append(item)
                cross_month_merged += 1
            else:
                stay_groups.append([item])

        prev_discharge: Optional[date] = None
        ep_seq = 0
        for idx, grp in enumerate(stay_groups):
            all_docs: list[ParsedDocument] = []
            all_indications: list[dict[str, Any]] = []
            seen_md5: set[str] = set()
            dup_count = sum(x[0].folder.duplicate_files_skipped for x in grp)
            folder_paths: list[str] = []
            ind_dates: list[str] = []

            for bundle, match_lvl, match_sc in grp:
                folder_paths.append(bundle.folder.folder_label)
                ind_dates.extend(bundle.folder.indicaciones_dates)
                for doc in bundle.docs:
                    if doc.entry.md5 in seen_md5:
                        dup_count += 1
                        cross_month_md5_deduped += 1
                        continue
                    seen_md5.add(doc.entry.md5)
                    all_docs.append(doc)
                for ind in bundle.indications:
                    if ind["md5"] in seen_md5:
                        dup_count += 1
                        cross_month_md5_deduped += 1
                        continue
                    seen_md5.add(ind["md5"])
                    all_indications.append(ind)

            # Skip orphan INDICACIONES-only group if no clinical evolution/admission/alta doc exists in the stay
            if not all_docs:
                continue

            ep_seq += 1
            first_folder = grp[0][0].folder
            base_ep_key = folder_paths[0]
            seen_cnt = seen_episode_keys.get(base_ep_key, 0) + 1
            seen_episode_keys[base_ep_key] = seen_cnt
            ep_key = base_ep_key if seen_cnt == 1 else f"{base_ep_key}#{seen_cnt}"
            ep = summarize_episode(
                episode_key=ep_key,
                folder_paths=folder_paths,
                folder_patient_name=first_folder.patient_name_clean,
                parsed_docs=all_docs,
                indicaciones_dates=ind_dates,
                rules=rules,
                year=first_folder.year,
                month=first_folder.month,
                duplicate_files_skipped=dup_count,
                in_altas_subdir=any(x[0].folder.in_altas_subdir for x in grp),
                parsed_indications=all_indications,
            )
            ep["canonical_patient_key"] = " ".join(phonetic_tokens(cluster["canonical_name"]))
            ep["is_readmission"] = ep_seq > 1
            ep["episode_sequence"] = ep_seq
            ep["merged_month_folders"] = len(grp)

            # Calculate days since previous discharge if repeat admission
            if ep_seq > 1 and prev_discharge and ep["admission_date"]:
                adm_dt = date.fromisoformat(ep["admission_date"])
                ep["days_since_prev_discharge"] = (adm_dt - prev_discharge).days
            else:
                ep["days_since_prev_discharge"] = None

            if ep["discharge_date"]:
                prev_discharge = date.fromisoformat(ep["discharge_date"])

            episodes_out.append(ep)

    episodes_out.sort(key=lambda e: (e["discharge_date"] or e["admission_date"] or "9999-99-99", e["patient_name"]))
    merge_stats = {
        "episodes_generated": len(episodes_out),
        "unique_patients_estimated": len(patient_clusters),
        "readmission_episodes": sum(1 for e in episodes_out if e["is_readmission"]),
        "cross_month_folders_merged": cross_month_merged,
        "cross_month_md5_duplicates_removed": cross_month_md5_deduped,
        "episodes_needing_review": sum(1 for e in episodes_out if e["needs_review"]),
    }
    return episodes_out, merge_stats
