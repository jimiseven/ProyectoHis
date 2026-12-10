"""Unified document text readers for .docx, .doc, and .pdf files."""

from __future__ import annotations

import io
import os
import re
import tempfile
import zipfile
import xml.etree.ElementTree as ET
from typing import Optional

try:
    import pypdf  # type: ignore
except ImportError:  # pragma: no cover
    pypdf = None

try:
    import win32com.client  # type: ignore
except ImportError:  # pragma: no cover
    win32com = None


WORD_NS = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"


def read_docx_bytes(data: bytes) -> str:
    """Extract readable paragraphs from a .docx payload without external dependencies."""
    parts: list[str] = []
    with zipfile.ZipFile(io.BytesIO(data)) as dz:
        xml_names = [
            name
            for name in dz.namelist()
            if name.startswith("word/")
            and name.endswith(".xml")
            and ("document" in name or "header" in name or "footer" in name)
        ]
        # Prefer document.xml first so line 1 is the clinical title
        xml_names.sort(key=lambda x: (0 if x == "word/document.xml" else 1, x))
        for xml_name in xml_names:
            try:
                root = ET.fromstring(dz.read(xml_name))
            except ET.ParseError:
                continue
            for para in root.iter(f"{WORD_NS}p"):
                text = "".join(t.text or "" for t in para.iter(f"{WORD_NS}t")).strip()
                if text:
                    parts.append(text)
    return "\n".join(parts)


def read_pdf_bytes(data: bytes) -> str:
    """Extract text from a text-based PDF payload using pypdf."""
    if pypdf is None:
        return ""
    try:
        reader = pypdf.PdfReader(io.BytesIO(data))
        cleaned_pages: list[str] = []
        for page in reader.pages:
            raw = page.extract_text() or ""
            # pypdf sometimes emits "\n \n" between every word; collapse single-word breaks
            lines = [ln.strip() for ln in raw.splitlines()]
            avg_words = (sum(len(ln.split()) for ln in lines if ln) / max(1, sum(1 for ln in lines if ln)))
            if avg_words < 2.2:
                joined = " ".join(ln for ln in lines if ln)
                # Restore line breaks before section headers, bullets, and numbered items
                joined = re.sub(
                    r"\s+(?=(?:[IVX]+\s*[\.\-]+\s*[A-Z]|ANTECEDENTES|MEDICACION|VACUNAS|FUENTE|MOTIVO|ENFERMEDAD|DIAGNOSTICOS|PROBLEMAS|LABORATORIOS|REVISION|PLAN:|●|\d+\.\s+[A-Z]))",
                    "\n",
                    joined,
                )
                page_txt = joined
            else:
                page_txt = "\n".join(ln for ln in lines if ln)
            if page_txt.strip():
                cleaned_pages.append(page_txt.strip())
        return "\n".join(cleaned_pages)
    except Exception:
        return ""


class DocComReader:
    """Reusable Microsoft Word COM reader for legacy binary .doc files on Windows."""

    def __init__(self) -> None:
        self._app = None
        self._failed = False

    def read_bytes(self, data: bytes, suffix: str = ".doc") -> str:
        """Read a .doc payload via Word COM; returns empty string if Word is unavailable."""
        if self._failed or win32com is None:
            return ""
        tmp_path: Optional[str] = None
        doc = None
        try:
            if self._app is None:
                self._app = win32com.client.DispatchEx("Word.Application")
                self._app.Visible = False
                self._app.DisplayAlerts = 0
            fd, tmp_path = tempfile.mkstemp(suffix=suffix)
            with os.fdopen(fd, "wb") as handle:
                handle.write(data)
            doc = self._app.Documents.Open(
                os.path.abspath(tmp_path),
                ReadOnly=True,
                ConfirmConversions=False,
                AddToRecentFiles=False,
            )
            return (doc.Content.Text or "").replace("\r\x07", "\n").replace("\r", "\n")
        except Exception:
            self._failed = True
            return ""
        finally:
            if doc is not None:
                try:
                    doc.Close(False)
                except Exception:
                    pass
            if tmp_path and os.path.exists(tmp_path):
                try:
                    os.remove(tmp_path)
                except OSError:
                    pass

    def close(self) -> None:
        """Close the background Word COM instance if started."""
        if self._app is not None:
            try:
                self._app.Quit(False)
            except Exception:
                pass
            self._app = None


def read_document_bytes(
    filename: str, data: bytes, doc_reader: Optional[DocComReader] = None
) -> str:
    """Dispatch text extraction based on extension (.docx, .doc, .pdf)."""
    ext = os.path.splitext(filename)[1].lower()
    if ext == ".docx":
        try:
            return read_docx_bytes(data)
        except Exception:
            return ""
    if ext == ".pdf":
        return read_pdf_bytes(data)
    if ext == ".doc":
        # Some .doc files are actually renamed .docx or RTF
        if data[:2] == b"PK":
            try:
                return read_docx_bytes(data)
            except Exception:
                pass
        if doc_reader is not None:
            return doc_reader.read_bytes(data, suffix=".doc")
    return ""
