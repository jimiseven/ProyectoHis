# ProyectoHis — Sistema de Estadísticas Clínicas y Reingresos UCI

Sistema completo para extraer información clínica de expedientes UCI (`.docx`, `.doc`, `.pdf`), consolidar pacientes entre meses/años, detectar reingresos repetidos, clasificar diagnósticos por palabras clave (incluyendo **Cirugía Cardíaca**) y visualizar estadísticas en una web **PHP 8 + MySQL** lista para **cPanel**.

## Estructura del Proyecto

- `extractor_local/`: Herramienta local en Python (sin API de IA) para procesar carpetas masivas (ej. `2023–2026` o carpetas con `.doc` antiguos) y generar un lote `.json` ligero.
  - `procesar_uci.bat`: Acceso directo de doble clic en Windows (abre selector gráfico).
  - `run_extract.py`: Modo consola (`python run_extract.py "C:\ruta\2024"`).
- `web_php/`: Aplicación web PHP 8 + MySQL autocontenida para subir directamente a cPanel (`public_html/` o subcarpeta).
- `lote_2024.json`: Lote ya procesado de ejemplo sobre la carpeta `2024` listo para importar.

---

## Instalación en cPanel (Nube)

1. **Crear Base de Datos en cPanel:**
   - Entra a *MySQL Databases* (o *Asistente de Base de Datos*) en cPanel.
   - Crea una base de datos, un usuario MySQL con contraseña y asígnale **Todos los privilegios**.
2. **Importar tablas (`phpMyAdmin`):**
   - Abre *phpMyAdmin* en cPanel, selecciona tu base de datos e importa el archivo `web_php/sql/schema.sql`.
3. **Subir archivos:**
   - Comprime el contenido de `web_php/` en un `.zip`, súbelo al *Administrador de Archivos* de cPanel (por ejemplo dentro de `public_html/uci/`) y extráelo.
   - Renombra `config/config.example.php` a `config/config.php` y completa `dbname`, `username` y `password` con los datos del paso 1 (`driver` = `'mysql'`).
4. **Primer acceso:**
   - Entra a tu URL (ej. `https://tudominio.com/uci/`).
   - Usuario inicial: `admin` / Contraseña: `uci2026`. *(Recomendación: cambia el hash de contraseña en `phpMyAdmin` tabla `users` o crea un usuario nuevo).*

---

## Cómo usar el sistema en el día a día

1. **Históricos masivos (2023–2026) o carpetas con `.doc` antiguos:**
   - Haz doble clic en `extractor_local/procesar_uci.bat`.
   - Elige la carpeta del año (ej. `2024`) o el archivo `.zip` descargado de Google Drive.
   - Sube el archivo `lote_*.json` generado en **Subir / Importar > 3. Subir Lote JSON**.
2. **Mes nuevo en `.docx` o `.pdf` (varios pacientes):**
   - Ve directo a **Subir / Importar > 2. Varios Pacientes / Mes (.zip)** y sube el `.zip` mensual. La web lo procesa por lotes con barra de progreso sin agotar el tiempo de cPanel.
3. **Un solo paciente:**
   - Ve directo a **Subir / Importar > 1. Un Solo Paciente**, adjunta sus archivos `.docx` o `.pdf`, revisa la vista previa editable y guarda.
4. **Auditoría y Reingresos:**
   - Usa **Pacientes & Reingresos** para buscar cualquier paciente en concreto o filtrar `Solo Pacientes Repetidos`.
   - Usa **Revisión** para completar los casos sin Nota de Alta formal o fechas pendientes.
   - Usa **Palabras Clave** para ajustar categorías clínicas y re-clasificar toda la base al instante.
