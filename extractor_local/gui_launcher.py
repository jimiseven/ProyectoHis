"""Simple Windows desktop launcher (double-click via procesar_uci.bat) for local JSON generation."""

from __future__ import annotations

import os
import sys
import threading
import tkinter as tk
from tkinter import filedialog, messagebox, scrolledtext

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from run_extract import run_extraction


class ExtractorGUI:
    """Minimal Tkinter GUI to choose a folder or ZIP and export the JSON batch."""

    def __init__(self, root: tk.Tk) -> None:
        self.root = root
        root.title("Extractor UCI -> JSON para cPanel")
        root.geometry("620x420")
        root.resizable(False, False)

        pad = {"padx": 14, "pady": 6}
        tk.Label(
            root,
            text="Generador Local de Lotes JSON (UCI 2023–2026)",
            font=("Segoe UI", 12, "bold"),
        ).pack(**pad)
        tk.Label(
            root,
            text="Elige una carpeta (ej. 2024) o un archivo .zip descargado de Google Drive.\nEl JSON generado se sube directamente en Importar > Subir JSON dentro de tu web PHP.",
            justify="left",
        ).pack(padx=14, pady=2)

        btn_frame = tk.Frame(root)
        btn_frame.pack(pady=10)
        self.btn_folder = tk.Button(
            btn_frame,
            text="Elegir Carpeta (ej. 2024)...",
            width=26,
            height=2,
            bg="#2563eb",
            fg="white",
            command=self.pick_folder,
        )
        self.btn_folder.pack(side=tk.LEFT, padx=8)

        self.btn_zip = tk.Button(
            btn_frame,
            text="Elegir Archivo .ZIP...",
            width=26,
            height=2,
            bg="#0d9488",
            fg="white",
            command=self.pick_zip,
        )
        self.btn_zip.pack(side=tk.LEFT, padx=8)

        self.log = scrolledtext.ScrolledText(root, width=72, height=15, state="disabled")
        self.log.pack(padx=14, pady=8)

    def append_log(self, msg: str) -> None:
        self.log.configure(state="normal")
        self.log.insert(tk.END, msg + "\n")
        self.log.see(tk.END)
        self.log.configure(state="disabled")

    def pick_folder(self) -> None:
        path = filedialog.askdirectory(title="Selecciona la carpeta de año o mes UCI")
        if path:
            self._start_worker(path)

    def pick_zip(self) -> None:
        path = filedialog.askopenfilename(
            title="Selecciona el archivo .zip de Drive",
            filetypes=[("Archivos ZIP", "*.zip")],
        )
        if path:
            self._start_worker(path)

    def _start_worker(self, source_path: str) -> None:
        self.btn_folder.configure(state="disabled")
        self.btn_zip.configure(state="disabled")
        self.append_log(f"Procesando: {source_path} ...")

        def worker() -> None:
            try:
                out_path, stats = run_extraction(source_path)
                self.root.after(0, lambda: self._on_done(out_path, stats))
            except Exception as exc:
                self.root.after(0, lambda: self._on_error(str(exc)))

        threading.Thread(target=worker, daemon=True).start()

    def _on_done(self, out_path: str, stats: dict) -> None:
        self.append_log("¡Listo! Resumen:")
        for k, v in stats.items():
            self.append_log(f"  • {k}: {v}")
        self.append_log(f"JSON guardado en:\n  {out_path}\n")
        self.btn_folder.configure(state="normal")
        self.btn_zip.configure(state="normal")
        messagebox.showinfo(
            "Extracción Completada",
            f"Episodios procesados: {stats.get('episodes_generated', 0)}\n"
            f"Pacientes únicos est.: {stats.get('unique_patients_estimated', 0)}\n\n"
            f"Archivo listo para subir a cPanel:\n{out_path}",
        )

    def _on_error(self, err: str) -> None:
        self.append_log(f"ERROR: {err}\n")
        self.btn_folder.configure(state="normal")
        self.btn_zip.configure(state="normal")
        messagebox.showerror("Error en extracción", err)


if __name__ == "__main__":
    app_root = tk.Tk()
    ExtractorGUI(app_root)
    app_root.mainloop()
