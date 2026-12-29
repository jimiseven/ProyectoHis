"""Unit and real-data validation tests for the UCI local extractor."""

from __future__ import annotations

import os
import sys
import unittest
from datetime import date

EXTRACTOR_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, EXTRACTOR_DIR)

from clinical_parser import (
    ParsedDocument,
    classify_role,
    clean_and_validate_patient_name,
    consolidate_episode_therapies,
    extract_date_str,
    extract_diagnoses,
    extract_doc_therapies,
    extract_ident_fields,
    extract_split_diagnoses,
    infer_sex,
    parse_document,
    resolve_doc_date,
    summarize_episode,
)
from episode_merger import _should_merge_consecutive, _split_bundle_on_internal_gap, ParsedFolderBundle, names_match_score
from inventory import PatientMonthFolder, RawFileEntry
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

        # Grafts & revascularization synonyms
        cats2, _, is_card2 = match_diagnosis_categories(
            "PO. INMEDIADO DE REVASCULARIZACION MIOCARDICA CON PUENTE VENOSO SAFENA Y ARTERIA MAMARIA INTERNA", rules
        )
        self.assertTrue(is_card2)
        self.assertIn("Cirugía Cardíaca", cats2)

    def test_long_diagnoses_and_preop_promotion(self) -> None:
        long_note = """NOTA DE ALTA DE UCI 02.10.26
Diagnóstico(s) de ingreso de UTI. (29/09/26)
PO. INMEDIATO DE BYPASS AORTO CORONARIO – REVASCULARIZACION MIOCARDICA POR: ENFERMEDAD CORONARIA TRIVASCULAR: PUENTE CON ARTERIA MAMARIA INTERNA IZQUIERDA Y PUENTES CON VENA SAFENA A ARTERIA DESCENDENTE POSTERIOR Y ARTERIA CIRCUNFLEJA POR CARDIOPATIA ISQUEMICA.
INSUFICIENCIA CARDIACA NYHA CF III
Diagnóstico(s) UTI egreso. (02/10/26)
PO. MEDIATO DE BYPASS AORTO CORONARIO – REVASCULARIZACION MIOCARDICA
V.- PLAN: Control."""
        dxs = extract_diagnoses(long_note)
        self.assertGreaterEqual(len(dxs), 3)
        self.assertIn("BYPASS AORTO CORONARIO", dxs[0])

        # Observacion 3a: pre-op valve admission followed by post-op readmission/discharge
        rules = load_taxonomy()
        e_adm = RawFileEntry("2026/05/JUAN/adm.docx", "adm.docx", ".docx", 10, "m1", b"", "EVOLUCIONES")
        e_readm = RawFileEntry("2026/05/JUAN/readm.docx", "readm.docx", ".docx", 10, "m2", b"", "EVOLUCIONES")
        d_adm = ParsedDocument(e_adm, "ADMISION", date(2026, 5, 1), "Paciente JUAN", "JUAN", 65, "M", "Emergencias", None, None, False, ["ESTENOSIS AORTICA SEVERA"], False, False, False)
        d_readm = ParsedDocument(e_readm, "EVOLUCION", date(2026, 5, 3), "Paciente JUAN", "JUAN", 65, "M", None, None, None, True, ["POSOPERADO INMEDIATO DE REEMPLAZO DE VALVULA AORTICA"], False, False, True)
        ep = summarize_episode("2026/05/JUAN", ["2026/05/JUAN"], "JUAN", [d_adm, d_readm], [], rules, 2026, 5, 0)
        self.assertTrue(ep["is_postoperative"])
        self.assertTrue(ep["is_cardiac_surgery"])
        self.assertIn("REEMPLAZO DE VALVULA AORTICA", ep["admission_diagnoses"][0])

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

    def test_name_hygiene_hyphens_and_folder_guard(self) -> None:
        # Hyphenated first name after narrative "derivado de Caja Bancaria" sentence
        sample = """NOTA DE ADMISION A UCI 01.03.26
I.- IDENTIFICACION:
Paciente derivado de Caja Bancaria de la Ciudad de la Paz.
Nombre: MILTHON-JAVIER LUNA MAMANI de 45 años de edad, C.I. 4812901.
IV.- DIAGNOSTICOS:
1. PO. CIRUGIA CARDIACA."""
        name, age, _, _, _ = extract_ident_fields(sample)
        self.assertEqual(name, "MILTHON JAVIER LUNA MAMANI")
        self.assertEqual(age, 45)

        self.assertIsNone(clean_and_validate_patient_name("DERIVADO DE CAJA BANCARIA DE LA CIUDAD DE LA PAZ"))
        self.assertIsNone(clean_and_validate_patient_name("TOLERA DIETA BLANDA HIPOGRASA"))
        self.assertEqual(clean_and_validate_patient_name("DE ROSA PEREZ FLORES"), "ROSA PEREZ FLORES")
        self.assertEqual(clean_and_validate_patient_name("MARIA GUZMAN DE LOPEZ"), "MARIA GUZMAN DE LOPEZ")

        # Folder overlap guard prevents garbage internal name replacing folder name
        rules = load_taxonomy()
        e_doc = RawFileEntry("2026/03/LUNA/adm.docx", "adm.docx", ".docx", 10, "mx", b"", "EVOLUCIONES")
        d_bad = ParsedDocument(e_doc, "ADMISION", date(2026, 3, 1), "POSTCIRUGIA CARDIACA", "POSTCIRUGIA CARDIACA", 45, "M", None, None, None, True, ["SHOCK CARDIOGENICO"], False, False, False)
        ep = summarize_episode("2026/03/LUNA", ["2026/03/LUNA"], "LUNA MAMANI MILTHON JAVIER", [d_bad], [], rules, 2026, 3, 0)
        self.assertEqual(ep["patient_name"], "LUNA MAMANI MILTHON JAVIER")

    def test_alta_detection_indicaciones_min_date_and_gap_split(self) -> None:
        head_12 = "\n".join([f"ENCABEZADO LINEA {i}" for i in range(1, 10)] + ["NOTA DE ALTA DE UCI 15.05.26"])
        self.assertEqual(classify_role("15.05.26.docx", head_12), "ALTA")

        rules = load_taxonomy()
        e1 = RawFileEntry("2026/08/CALLISAYA/evo1.docx", "30.08.26.docx", ".docx", 10, "c1", b"", "EVOLUCIONES")
        e2 = RawFileEntry("2026/08/CALLISAYA/evo2.docx", "01.09.26.docx", ".docx", 10, "c2", b"", "EVOLUCIONES")
        d1 = ParsedDocument(e1, "EVOLUCION", date(2026, 8, 30), "FRANCISCA CALLISAYA RAMOS", "FRANCISCA CALLISAYA RAMOS", 60, "F", "Emergencias", None, None, False, ["SEPSIS"], False, False, False)
        d2 = ParsedDocument(e2, "EVOLUCION", date(2026, 9, 1), "FRANCISCA CALLISAYA RAMOS", "FRANCISCA CALLISAYA RAMOS", 60, "F", None, None, None, False, ["SEPSIS"], False, False, False)
        ep = summarize_episode(
            "2026/08/CALLISAYA",
            ["2026/08/CALLISAYA"],
            "FRANCISCA CALLISAYA RAMOS",
            [d1, d2],
            ["29.08.26 INDICACIONES.docx"],
            rules,
            2026,
            8,
            0,
            in_altas_subdir=True,
        )
        self.assertEqual(ep["admission_date"], "2026-08-29")
        self.assertEqual(ep["stay_status"], "ALTA_UCI")
        self.assertEqual(ep["los_days"], 3)

        f1 = PatientMonthFolder(2026, 4, "EVOLUCIONES", "2026/04/ELVA", "VILLAGOMES ELVA", "ELVA VILLAGOMES", True)
        f2 = PatientMonthFolder(2026, 5, "EVOLUCIONES", "2026/05/ELVA", "VILLAGOMES ELVA", "ELVA VILLAGOMES", True)
        b1 = ParsedFolderBundle(f1, [], date(2026, 4, 1), date(2026, 4, 8), True, True, {"a"})
        b2 = ParsedFolderBundle(f2, [], date(2026, 4, 27), date(2026, 5, 4), False, True, {"b"})
        self.assertFalse(_should_merge_consecutive(b1, b2))

    def test_alta_evolution_phrases_and_death_guards(self) -> None:
        self.assertEqual(classify_role("23.09.23.docx", "INDICACIONES DE ALTA DE UCI\n1. Ringer"), "ALTA")
        self.assertEqual(classify_role("INFORME DE ALTA 12.05.25.docx", "INFORME MEDICO\nAlta UCI."), "ALTA")

        import io, zipfile
        def make_docx_bytes(txt: str) -> bytes:
            buf = io.BytesIO()
            with zipfile.ZipFile(buf, "w") as zf:
                zf.writestr("[Content_Types].xml", '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>')
                paras = "".join(f"<w:p><w:r><w:t>{ln}</w:t></w:r></w:p>" for ln in txt.splitlines())
                zf.writestr("word/document.xml", f'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>{paras}</w:body></w:document>')
            return buf.getvalue()

        for phrase in ("ALTA DE SALAS DE UCI.", "Alta UCI.", "Se decide alta por unidad de cuidados intensivos", "pasa a salas generales"):
            b = make_docx_bytes(f"NOTA DE EVOLUCION UCI 01.03.25\nPaciente JUAN PEREZ\nPLAN:\n{phrase}")
            e = RawFileEntry("2025/03/JUAN/01.03.25.docx", "01.03.25.docx", ".docx", len(b), "h1", b, "EVOLUCIONES")
            pd = parse_document(e, 2025, 3)
            self.assertTrue(pd.declared_alta, f"Expected declared_alta for: {phrase}")

        b_risk = make_docx_bytes("NOTA DE EVOLUCION 22.02.23\nRiesgo inminente de fallecimiento.\nProbable alta a criterio.")
        e_risk = RawFileEntry("2023/02/RIESGO/22.02.23.docx", "22.02.23.docx", ".docx", len(b_risk), "h2", b_risk, "EVOLUCIONES")
        pd_risk = parse_document(e_risk, 2023, 2)
        self.assertFalse(pd_risk.declared_death)
        self.assertFalse(pd_risk.declared_alta)

        b_death = make_docx_bytes("nota de guardia.docx\nSe constata fallecimiento a horas 18:05 pm.")
        e_death = RawFileEntry("2023/05/DEF/nota.docx", "nota de guardia.docx", ".docx", len(b_death), "h3", b_death, "EVOLUCIONES")
        pd_death = parse_document(e_death, 2023, 5)
        self.assertTrue(pd_death.declared_death)

    def test_v2_alta_timeline_split_dx_and_indicaciones_therapies(self) -> None:
        nota_alta_txt = (
            "NOTA DE ALTA DE UCI 04.01.26\n"
            "DIAGNOSTICOS DE INGRESO:\n"
            "1. PO INMEDIATO DE REEMPLAZO DE VALVULA AORTICA\n"
            "2. SHOCK CARDIOGENICO\n"
            "DIAGNOSTICOS DE EGRESO UTI:\n"
            "1. INSUFICIENCIA RESPIRATORIA AGUDA RESUELTA\n"
            "2. FIBRILACION AURICULAR PAROXISTICA\n"
        )
        adm_split, dis_split = extract_split_diagnoses(nota_alta_txt)
        self.assertTrue(any("VALVULA AORTICA" in d for d in adm_split))
        self.assertTrue(any("FIBRILACION AURICULAR" in d for d in dis_split))
        self.assertFalse(any("FIBRILACION AURICULAR" in d for d in adm_split))

        neg_txt = (
            "EVOLUCION 03.01.26\n"
            "Hemodinamicamente estable, sin requerimiento de vasoactivos.\n"
            "Sin ventilacion mecanica, respirando aire ambiente.\n"
            "Sin requerimiento de sedoanalgesia.\n"
        )
        neg_th = extract_doc_therapies(neg_txt)
        self.assertEqual(neg_th["vasoactives"], [])
        self.assertEqual(neg_th["sedoanalgesia"], [])
        self.assertNotEqual(neg_th["vent_tier"], 4)

        pos_txt = (
            "INDICACIONES MEDICAS UTI 01.01.26\n"
            "1. Ventilacion mecanica invasiva modo ACV\n"
            "2. Noradrenalina 8 mg en 100 ml SF EV BIC\n"
            "3. Meropenem 1 g EV c/8h + Vancomicina 1 g EV c/12h\n"
            "4. Fentanilo + Midazolam en infusion continua\n"
        )
        pos_th = extract_doc_therapies(pos_txt)
        self.assertIn("Noradrenalina", pos_th["vasoactives"])
        self.assertIn("Meropenem", pos_th["antibiotics"])
        self.assertIn("Vancomicina", pos_th["antibiotics"])
        self.assertIn("Fentanilo", pos_th["sedoanalgesia"])
        self.assertIn("Midazolam", pos_th["sedoanalgesia"])
        self.assertEqual(pos_th["vent_tier"], 4)
        self.assertEqual(pos_th["vent_label"], "VMI (Ventilación Mecánica Invasiva)")

        rules = load_taxonomy()
        e_adm = RawFileEntry("2025/12/CRUZ/adm.docx", "28.12.25.docx", ".docx", 10, "a1", b"", "EVOLUCIONES")
        e_alt = RawFileEntry("2025/12/CRUZ/alta.docx", "NOTA DE ALTA 04.01.26.docx", ".docx", 10, "a2", b"", "EVOLUCIONES")
        d_adm = ParsedDocument(e_adm, "ADMISION", date(2025, 12, 28), "NOTA DE ADMISION 28.12.25\nPaciente JUAN PEREZ TEST\nDIAGNOSTICO: SHOCK CARDIOGENICO", "JUAN PEREZ TEST", 62, "M", "Quirofano", None, None, True, ["SHOCK CARDIOGENICO"], False, False, False)
        d_alt = ParsedDocument(e_alt, "ALTA", date(2026, 1, 4), "NOTA DE ALTA UCI 04.01.26\nPaciente JUAN PEREZ TEST\nDIAGNOSTICO DE EGRESO: NEUMONIA ASOCIADA A VENTILADOR", "JUAN PEREZ TEST", 62, "M", None, None, None, False, ["NEUMONIA ASOCIADA A VENTILADOR"], True, False, True)
        ep = summarize_episode(
            "2025/12/CRUZ",
            ["2025/12/CRUZ"],
            "JUAN PEREZ TEST",
            [d_adm, d_alt],
            ["01.01.26 INDICACIONES.docx"],
            rules,
            2025,
            12,
            0,
            parsed_indications=[{
                "filename": "01.01.26 INDICACIONES.docx",
                "rel_path": "2025/12/CRUZ/01.01.26 INDICACIONES.docx",
                "doc_date": date(2026, 1, 1),
                "md5": "ind1",
                "text": pos_txt,
            }],
        )
        self.assertEqual(ep["year"], 2026)
        self.assertEqual(ep["month"], 1)
        self.assertEqual(ep["admission_year"], 2025)
        self.assertEqual(ep["admission_month"], 12)
        self.assertEqual(ep["discharge_year"], 2026)
        self.assertEqual(ep["discharge_month"], 1)
        self.assertTrue(ep["has_formal_alta"])
        self.assertTrue(ep["has_vasoactives"])
        self.assertTrue(ep["has_antibiotics"])
        self.assertTrue(ep["has_sedoanalgesia"])
        self.assertTrue(ep["has_mechanical_vent"])
        self.assertEqual(ep["indications_count"], 1)
        self.assertEqual(ep["ventilation_mode"], "VMI (Ventilación Mecánica Invasiva)")

    def test_v2_preop_carryover_space_collapsed_name_and_typo_split_guard(self) -> None:
        # Space-collapsed Spanish surname match: HECTOR POZOCADIMA vs HECTOR POZO CADIMA
        sc, lvl = names_match_score("HECTOR POZOCADIMA", "HECTOR POZO CADIMA")
        self.assertEqual(lvl, "EXACT_PHONETIC")
        self.assertGreaterEqual(sc, 0.99)

        # Single-folder month typo (e.g., 20-01-23 inside FEBRERO next to 20.02.23 + 21.02.23 ALTA) must NOT split unclosed orphan
        f_feb = PatientMonthFolder(2023, 2, "EVOLUCIONES", "2023/02/CARMELO", "CARMELO ANTELO", "CARMELO ANTELO", True)
        d_typo = ParsedDocument(RawFileEntry("2023/02/CARMELO/adm1.docx", "ADMISION 20-01-2023.docx", ".docx", 10, "m1", b"", "EVOLUCIONES"), "ADMISION", date(2023, 1, 20), "NOTA DE ADMISION", "CARMELO ANTELO", 55, "M", None, None, None, False, ["SEPSIS"], False, False, False)
        d_real = ParsedDocument(RawFileEntry("2023/02/CARMELO/adm2.docx", "20.02.2023.docx", ".docx", 10, "m2", b"", "EVOLUCIONES"), "ADMISION", date(2023, 2, 20), "NOTA DE ADMISION", "CARMELO ANTELO", 55, "M", None, None, None, False, ["SEPSIS"], False, False, False)
        d_alta = ParsedDocument(RawFileEntry("2023/02/CARMELO/alta.docx", "21.02.23 ALTA.docx", ".docx", 10, "m3", b"", "EVOLUCIONES"), "ALTA", date(2023, 2, 21), "NOTA DE ALTA", "CARMELO ANTELO", 55, "M", None, None, None, False, ["SEPSIS"], False, False, True)
        bundle = ParsedFolderBundle(f_feb, [d_typo, d_real, d_alta], date(2023, 1, 20), date(2023, 2, 21), True, True, {"m1", "m2", "m3"})
        self.assertEqual(len(_split_bundle_on_internal_gap(bundle)), 1)

        # Pre-op/draft carryover from month M (no close) sharing filename or <=14d to month M+1 ICU admission+alta
        f_nov = PatientMonthFolder(2026, 11, "EVOLUCIONES", "2026/11/PUMA", "FRANCISCA PUMA JUCHASARA", "FRANCISCA PUMA JUCHASARA", False)
        f_dec = PatientMonthFolder(2026, 12, "EVOLUCIONES", "2026/12/PUMA", "FRANCISCA PUMA JUCHASARA", "FRANCISCA PUMA JUCHASARA", True)
        d_nov = ParsedDocument(RawFileEntry("2026/11/PUMA/NOTA DE ADMISION A UCI 01.12.26.docx", "NOTA DE ADMISIÓN A UCI 01.12.26.docx", ".docx", 10, "p1", b"", "EVOLUCIONES"), "ADMISION", date(2026, 11, 20), "NOTA DE ADMISION 20/11/26", "FRANCISCA PUMA JUCHASARA", 42, "F", None, None, None, True, ["ESTENOSIS MITRAL"], False, False, False)
        d_dec_adm = ParsedDocument(RawFileEntry("2026/12/PUMA/NOTA DE ADMISION A UCI 01.12.26.docx", "NOTA DE ADMISIÓN A UCI 01.12.26.docx", ".docx", 10, "p2", b"", "EVOLUCIONES"), "ADMISION", date(2026, 12, 1), "NOTA DE ADMISION 01/12/26", "FRANCISCA PUMA JUCHASARA", 42, "F", None, None, None, True, ["ESTENOSIS MITRAL"], False, False, False)
        d_dec_alta = ParsedDocument(RawFileEntry("2026/12/PUMA/NOTA DE ALTA UCI 03.12.26.docx", "NOTA DE ALTA UCI 03.12.26.docx", ".docx", 10, "p3", b"", "EVOLUCIONES"), "ALTA", date(2026, 12, 3), "NOTA DE ALTA 03.12.26", "FRANCISCA PUMA JUCHASARA", 42, "F", None, None, None, True, ["ESTENOSIS MITRAL"], False, False, True)
        b_nov = ParsedFolderBundle(f_nov, [d_nov], date(2026, 11, 20), date(2026, 11, 20), True, False, {"p1"})
        b_dec = ParsedFolderBundle(f_dec, [d_dec_adm, d_dec_alta], date(2026, 12, 1), date(2026, 12, 3), True, True, {"p2", "p3"})
        self.assertTrue(_should_merge_consecutive(b_nov, b_dec))

        ep_merged = summarize_episode("2026/12/PUMA", ["2026/11/PUMA", "2026/12/PUMA"], "FRANCISCA PUMA JUCHASARA", [d_nov, d_dec_adm, d_dec_alta], [], load_taxonomy(), 2026, 12, 0, in_altas_subdir=True)
        self.assertEqual(ep_merged["admission_date"], "2026-12-01")
        self.assertEqual(ep_merged["discharge_date"], "2026-12-03")
        self.assertEqual(ep_merged["stay_status"], "ALTA_UCI")

        # Admission note ending with explicit "Alta por UCI." (e.g. ZHANG DAOZHONG short stay)
        import io, zipfile
        buf_z = io.BytesIO()
        with zipfile.ZipFile(buf_z, "w") as zf:
            zf.writestr("[Content_Types].xml", '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>')
            zf.writestr("word/document.xml", '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>NOTA DE ADMISION UCI 30.01.25</w:t></w:r></w:p><w:p><w:r><w:t>VIII.- PLAN</w:t></w:r></w:p><w:p><w:r><w:t>Alta por UCI.</w:t></w:r></w:p></w:body></w:document>')
        e_z = RawFileEntry("2025/01/ZHANG/adm.docx", "NOTA DE ADMISION UCI 30.01.25.docx", ".docx", len(buf_z.getvalue()), "hz1", buf_z.getvalue(), "EVOLUCIONES")
        pd_z = parse_document(e_z, 2025, 1)
        self.assertTrue(pd_z.declared_alta)


if __name__ == "__main__":
    unittest.main(verbosity=2)
