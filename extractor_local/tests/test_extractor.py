"""Unit and real-data validation tests for the UCI local extractor."""

from __future__ import annotations

import os
import sys
import unittest
from datetime import date

EXTRACTOR_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, EXTRACTOR_DIR)

from clinical_parser import (
    classify_role,
    extract_date_str,
    extract_diagnoses,
    extract_ident_fields,
    infer_sex,
    resolve_doc_date,
)
from episode_merger import names_match_score
from readers import read_document_bytes
from run_extract import run_extraction
from taxonomy import load_taxonomy, match_diagnosis_categories


class TestClinicalParser(unittest.TestCase):
    def test_date_typos_and_folder_guard(self) -> None:
        self.assertEqual(extract_date_str("NOTA DE ADMISIÓN A UCI 27..2.24.docx", 2024), date(2024, 2, 27))
        self.assertEqual(extract_date_str("NOTA DE ALTA DE UCI 10 10 24.docx", 2024), date(2024, 10, 10))
        # Title typo 13/11/2024 inside Jan 2024 folder should resolve to filename 13.1.24
        resolved = resolve_doc_date(
            "NOTA DE ADMISION UCI 13.1.24.docx",
            "NOTA DE ADMISIÓN UCI 13/11/2024",
            folder_year=2024,
            folder_month=1,
        )
        self.assertEqual(resolved, date(2024, 1, 13))

    def test_ident_and_diagnoses(self) -> None:
        sample = """NOTA DE ADMISION A UCI 19/08/23
I.- IDENTIFICACION:
Paciente ERICA LOURDES ZEBALLOS MONTEQUIN de 56 años de edad, procedente Cochabamba, ingresa desde el servicio de hemodinámia.
IV.- DIAGNOSTICOS ACTUALES
1. INFARTO AGUDO DE MIOCARDIO CON ELEVACION DEL ST PARED INFERIOR.
2. ENFERMEDAD ARTERIAL CORONARIA MONOVASO.
3. POST ANGIOPLASTIA CON UN STENT A LA CIRCUNFLEJA.
V.- PROBLEMAS ACTIVOS UCI:
Trastorno hemodinámico."""
        name, age, origin, day, doc_id = extract_ident_fields(sample)
        self.assertEqual(name, "ERICA LOURDES ZEBALLOS MONTEQUIN")
        self.assertEqual(age, 56)
        self.assertEqual(origin, "hemodinámia")
        self.assertIsNone(day)
        self.assertIsNone(doc_id)
        dxs = extract_diagnoses(sample)
        self.assertEqual(len(dxs), 3)
        self.assertIn("INFARTO AGUDO DE MIOCARDIO", dxs[0])

    def test_hco3_not_matched_as_hc(self) -> None:
        txt = "Paciente JUAN PEREZ LOPEZ de 60 años. Gasometria: HCO3: 20.2 mmol/L. C.I.: 4521890 CB."
        name, age, _, _, doc_id = extract_ident_fields(txt)
        self.assertEqual(name, "JUAN PEREZ LOPEZ")
        self.assertEqual(doc_id, "4521890CB")

    def test_fuzzy_name_matching(self) -> None:
        sc1, lv1 = names_match_score("ERICA ZEBALLOS", "ERIKA ZEBALLOS MONTEQUIN")
        self.assertGreaterEqual(sc1, 0.90)
        self.assertEqual(lv1, "SUBSET_TOKENS")

        sc2, lv2 = names_match_score("EVARISTO SALAZAR MENECES", "EVARISTO SALAZAR MENESES")
        self.assertGreaterEqual(sc2, 0.88)
        self.assertIn(lv2, {"EXACT_PHONETIC", "FUZZY_HIGH"})

        sc3, lv3 = names_match_score("WALKER BUSTAMANTE GARCIA", "RAMIRO WALKER BUSTAMANTE GARCIA")
        self.assertGreaterEqual(sc3, 0.90)

    def test_cardiac_taxonomy(self) -> None:
        rules = load_taxonomy()
        cats, kws, is_card = match_diagnosis_categories(
            "POSTOPERATORIO INMEDIATO DE REEMPLAZO VALVULAR AORTICO CON CEC", rules
        )
        self.assertTrue(is_card)
        self.assertIn("Cirugía Cardíaca", cats)

    def test_pdf_sample_from_workspace(self) -> None:
        pdf_path = os.path.abspath(
            os.path.join(EXTRACTOR_DIR, "..", "..", "NOTA DE ADMISION A UCI 19.08.23.docx.pdf")
        )
        if not os.path.exists(pdf_path):
            self.skipTest("Sample PDF not present")
        with open(pdf_path, "rb") as handle:
            text = read_document_bytes(pdf_path, handle.read())
        self.assertIn("ERICA LOURDES ZEBALLOS MONTEQUIN", text)
        self.assertEqual(classify_role("NOTA DE ADMISION A UCI 19.08.23.docx.pdf", text[:200]), "ADMISION")
        self.assertEqual(infer_sex("ERICA LOURDES ZEBALLOS MONTEQUIN", text), "F")


if __name__ == "__main__":
    unittest.main(verbosity=2)
