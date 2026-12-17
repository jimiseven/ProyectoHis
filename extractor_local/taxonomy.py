"""Shared text normalization, taxonomy keyword matching, and patient name helpers."""

from __future__ import annotations

import json
import os
import re
import unicodedata
from dataclasses import dataclass
from typing import Any


SPANISH_STOPWORDS = {"DE", "DEL", "LA", "LAS", "LOS", "Y", "E", "SAN", "SANTA"}


def strip_accents(text: str) -> str:
    """Remove diacritics while preserving ASCII characters."""
    nfkd = unicodedata.normalize("NFKD", text)
    return "".join(ch for ch in nfkd if not unicodedata.combining(ch))


def norm_upper(text: str) -> str:
    """Uppercase ASCII-normalized single-spaced string."""
    cleaned = strip_accents(text).upper()
    return re.sub(r"\s+", " ", cleaned).strip()


def norm_lower(text: str) -> str:
    """Lowercase ASCII-normalized single-spaced string."""
    cleaned = strip_accents(text).lower()
    return re.sub(r"\s+", " ", cleaned).strip()


def clean_folder_patient_name(folder_name: str) -> str:
    """Strip numbering prefixes, copy suffixes, and status tags from a folder name."""
    s = norm_upper(folder_name)
    s = re.sub(r"^\d+[\.\-\s_]+", "", s)
    s = re.sub(r"\s*-\s*COPIA(\s*\(\d+\))?$", "", s)
    s = re.sub(r"\b(ALTA|ALTAS|UCI|UTI|DEFUNCION|DEFUNCIONES)\b", " ", s)
    s = re.sub(r"\d{1,2}[./-]\d{1,2}[./-]\d{2,4}", " ", s)
    s = re.sub(r"[^A-Z\s]", " ", s)
    return re.sub(r"\s+", " ", s).strip()


def phonetic_tokens(name: str) -> list[str]:
    """Produce sorted phonetic tokens for tolerant Spanish name matching."""
    s = norm_upper(name)
    s = re.sub(r"[^A-Z\s]", " ", s)
    tokens: list[str] = []
    for tok in s.split():
        if len(tok) <= 1 or tok in SPANISH_STOPWORDS:
            continue
        t = tok
        t = re.sub(r"QU", "K", t)
        t = re.sub(r"[CKQ]+", "K", t)
        t = re.sub(r"[SZ]+", "S", t)
        t = re.sub(r"[VB]+", "B", t)
        t = re.sub(r"[YI]+", "I", t)
        t = re.sub(r"H", "", t)
        if t:
            tokens.append(t)
    return sorted(set(tokens))


def phonetic_key(name: str) -> str:
    """Join sorted phonetic tokens into a deterministic grouping key."""
    return " ".join(phonetic_tokens(name))


@dataclass
class CategoryRule:
    """Category definition loaded from config_keywords.json."""

    name: str
    is_cardiac_surgery: bool
    color: str
    keywords: list[str]


def load_taxonomy(config_path: str | None = None) -> list[CategoryRule]:
    """Load category keyword rules from JSON."""
    if config_path is None:
        config_path = os.path.join(os.path.dirname(__file__), "config_keywords.json")
    with open(config_path, "r", encoding="utf-8") as handle:
        raw = json.load(handle)
    rules: list[CategoryRule] = []
    for item in raw.get("categories", []):
        rules.append(
            CategoryRule(
                name=item["name"],
                is_cardiac_surgery=bool(item.get("is_cardiac_surgery", False)),
                color=item.get("color", "#2563eb"),
                keywords=[norm_lower(k) for k in item.get("keywords", []) if k.strip()],
            )
        )
    return rules


def match_diagnosis_categories(
    diagnosis_text: str, rules: list[CategoryRule]
) -> tuple[list[str], list[str], bool]:
    """Return (matched_categories, matched_keywords, is_cardiac_surgery) for a diagnosis."""
    text_norm = re.sub(r"\briesgo\s+de\s+acv\b", " ", norm_lower(diagnosis_text))
    categories: list[str] = []
    keywords: list[str] = []
    is_cardiac = False
    for rule in rules:
        rule_hits: list[str] = []
        for kw in rule.keywords:
            if len(kw) <= 4:
                if re.search(r"\b" + re.escape(kw) + r"\b", text_norm):
                    rule_hits.append(kw)
            elif kw in text_norm:
                rule_hits.append(kw)
        if rule_hits:
            categories.append(rule.name)
            keywords.extend(rule_hits)
            if rule.is_cardiac_surgery:
                is_cardiac = True
    return categories, sorted(set(keywords)), is_cardiac


def classify_episode_diagnoses(
    admission_dx: list[str],
    discharge_dx: list[str],
    extra_text: str,
    rules: list[CategoryRule],
) -> dict[str, Any]:
    """Classify all diagnoses of an episode and detect cardiac surgery / postoperative flags."""
    all_cats: list[str] = []
    all_kws: list[str] = []
    is_cardiac = False
    classified_dx: list[dict[str, Any]] = []

    for phase, items in (("ADMISSION", admission_dx), ("DISCHARGE", discharge_dx)):
        for dx in items:
            cats, kws, card = match_diagnosis_categories(dx, rules)
            if card:
                is_cardiac = True
            for c in cats:
                if c not in all_cats:
                    all_cats.append(c)
            for k in kws:
                if k not in all_kws:
                    all_kws.append(k)
            classified_dx.append(
                {
                    "phase": phase,
                    "raw_text": dx,
                    "categories": cats,
                    "keywords": kws,
                }
            )

    # Also check extra clinical summary text for cardiac surgery markers if diagnoses missed it
    if not is_cardiac and extra_text:
        _, kws, card = match_diagnosis_categories(extra_text, [r for r in rules if r.is_cardiac_surgery])
        if card:
            is_cardiac = True
            if "Cirugía Cardíaca" not in all_cats:
                all_cats.insert(0, "Cirugía Cardíaca")
            for k in kws:
                if k not in all_kws:
                    all_kws.append(k)

    return {
        "categories": all_cats,
        "keywords": all_kws,
        "is_cardiac_surgery": is_cardiac,
        "diagnoses_classified": classified_dx,
    }
