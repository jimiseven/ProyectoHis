/**
 * Suite automatizada de pruebas visuales y funcionales (Chrome/Edge CDP sin dependencias npm externas).
 *
 * Ejecución:
 *   node web_php/tests/verify_visual.mjs [--out=ruta/reporte] [--port=18095]
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const WEB_PHP_DIR = path.resolve(__dirname, '..');

function parseArgs(argv) {
  const opts = {
    port: 18095,
    cdpPort: 19225,
    outDir: path.join(os.tmpdir(), 'uci_visual_report'),
  };
  for (const arg of argv) {
    if (arg.startsWith('--port=')) opts.port = Number(arg.slice(7)) || opts.port;
    if (arg.startsWith('--cdp-port=')) opts.cdpPort = Number(arg.slice(11)) || opts.cdpPort;
    if (arg.startsWith('--out=')) opts.outDir = path.resolve(arg.slice(6));
  }
  return opts;
}

function findExecutable(candidates) {
  for (const p of candidates) {
    if (fs.existsSync(p)) return p;
  }
  return null;
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

async function waitForHttp(url, timeoutMs = 10000) {
  const start = Date.now();
  while (Date.now() - start < timeoutMs) {
    try {
      const res = await fetch(url);
      if (res.ok) return res;
    } catch {}
    await sleep(150);
  }
  throw new Error(`Timeout esperando HTTP: ${url}`);
}

class CdpClient {
  constructor(wsUrl) {
    this.ws = new WebSocket(wsUrl);
    this.nextId = 1;
    this.pending = new Map();
    this.consoleErrors = [];
    this.pageErrors = [];
    this.failedRequests = [];
    this.loadWaiters = [];
  }

  async connect() {
    await new Promise((resolve, reject) => {
      this.ws.addEventListener('open', resolve, { once: true });
      this.ws.addEventListener('error', (e) => reject(new Error(`WS error: ${e.message || e.type}`)), { once: true });
    });

    this.ws.addEventListener('message', (evt) => {
      const msg = JSON.parse(String(evt.data));
      if (msg.id !== undefined) {
        const cb = this.pending.get(msg.id);
        if (cb) {
          this.pending.delete(msg.id);
          if (msg.error) cb.reject(new Error(`${msg.error.message} (${msg.error.code})`));
          else cb.resolve(msg.result);
        }
        return;
      }
      if (msg.method === 'Page.loadEventFired') {
        while (this.loadWaiters.length) this.loadWaiters.shift()();
      } else if (msg.method === 'Runtime.exceptionThrown') {
        const desc = msg.params?.exceptionDetails?.exception?.description || msg.params?.exceptionDetails?.text || 'JS error';
        this.pageErrors.push(desc);
      } else if (msg.method === 'Runtime.consoleAPICalled' && msg.params?.type === 'error') {
        const txt = (msg.params.args || []).map((a) => a.value ?? a.description ?? '').join(' ');
        this.consoleErrors.push(txt);
      } else if (msg.method === 'Network.responseReceived') {
        const r = msg.params?.response;
        if (r && r.url.startsWith('http://127.0.0.1') && r.status >= 400) {
          this.failedRequests.push(`${r.status} ${r.url}`);
        }
      }
    });

    await this.send('Page.enable');
    await this.send('Runtime.enable');
    await this.send('Network.enable');
  }

  send(method, params = {}) {
    const id = this.nextId++;
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }

  async setViewport(width, height, mobile = false) {
    await this.send('Emulation.setDeviceMetricsOverride', {
      width,
      height,
      deviceScaleFactor: 1,
      mobile,
    });
  }

  async navigate(url) {
    const loadPromise = new Promise((resolve) => this.loadWaiters.push(resolve));
    await this.send('Page.navigate', { url });
    await Promise.race([loadPromise, sleep(8000)]);
    await sleep(300);
  }

  async waitForNavigation(actionFn) {
    const loadPromise = new Promise((resolve) => this.loadWaiters.push(resolve));
    await actionFn();
    await Promise.race([loadPromise, sleep(8000)]);
    await sleep(350);
  }

  async evalJs(expr) {
    const res = await this.send('Runtime.evaluate', {
      expression: `(async () => { ${expr} })()`,
      returnByValue: true,
      awaitPromise: true,
    });
    if (res.exceptionDetails) {
      throw new Error(res.exceptionDetails.exception?.description || res.exceptionDetails.text || 'Runtime error');
    }
    return res.result?.value;
  }

  async click(selector) {
    const ok = await this.evalJs(`
      const el = document.querySelector(${JSON.stringify(selector)});
      if (!el) return false;
      el.scrollIntoView({ block: 'center', inline: 'nearest' });
      el.click();
      return true;
    `);
    assert.equal(ok, true, `Selector no encontrado para click: ${selector}`);
  }

  async capture(filePath, fullPage = false) {
    const { data } = await this.send('Page.captureScreenshot', {
      format: 'png',
      captureBeyondViewport: fullPage,
    });
    fs.writeFileSync(filePath, Buffer.from(data, 'base64'));
  }

  close() {
    try { this.ws.close(); } catch {}
  }
}

async function runSuite(opts) {
  const phpBin = findExecutable([
    'C:\\xampp\\php\\php.exe',
    'php',
  ]);
  const browserBin = findExecutable([
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
  ]);
  assert.ok(browserBin, 'No se encontró Chrome ni Edge para pruebas visuales.');

  fs.mkdirSync(opts.outDir, { recursive: true });
  const profileDir = fs.mkdtempSync(path.join(os.tmpdir(), 'uci_cdp_profile_'));

  const baseUrl = `http://127.0.0.1:${opts.port}`;
  const phpProc = spawn(phpBin, ['-S', `127.0.0.1:${opts.port}`, '-t', WEB_PHP_DIR], {
    stdio: 'ignore',
    windowsHide: true,
  });
  let browserProc = null;
  let client = null;
  const results = [];

  async function runCase(name, shotName, fn) {
    const t0 = Date.now();
    try {
      const detail = await fn();
      let shotFile = null;
      if (shotName) {
        shotFile = path.join(opts.outDir, shotName);
        await client.capture(shotFile);
      }
      results.push({ name, status: 'PASS', ms: Date.now() - t0, detail: detail || '', shot: shotName });
      console.log(`[PASS] ${name}${detail ? ' — ' + detail : ''}`);
    } catch (err) {
      let errShot = null;
      if (client) {
        errShot = path.join(opts.outDir, `FAIL_${shotName || name.replace(/[^a-z0-9]+/gi, '_') + '.png'}`);
        try { await client.capture(errShot); } catch {}
      }
      results.push({ name, status: 'FAIL', ms: Date.now() - t0, detail: err.message, shot: errShot ? path.basename(errShot) : null });
      console.error(`[FAIL] ${name}: ${err.message}`);
      throw err;
    }
  }

  try {
    await waitForHttp(`${baseUrl}/login.php`, 8000);
    browserProc = spawn(browserBin, [
      '--headless=new',
      `--remote-debugging-port=${opts.cdpPort}`,
      `--user-data-dir=${profileDir}`,
      '--disable-gpu',
      '--no-first-run',
      '--no-default-browser-check',
      '--window-size=1440,950',
      'about:blank',
    ], { stdio: 'ignore', windowsHide: true });

    const targetRes = await waitForHttp(`http://127.0.0.1:${opts.cdpPort}/json/list`, 10000);
    const targets = await targetRes.json();
    const pageTarget = targets.find((t) => t.type === 'page');
    assert.ok(pageTarget?.webSocketDebuggerUrl, 'No se pudo obtener endpoint CDP WebSocket.');

    client = new CdpClient(pageTarget.webSocketDebuggerUrl);
    await client.connect();
    await client.setViewport(1440, 950, false);

    // T01: Login -> Dashboard
    await runCase('T01 Login al sistema', null, async () => {
      await client.navigate(`${baseUrl}/login.php`);
      await client.waitForNavigation(async () => {
        await client.evalJs(`
          document.querySelector('input[name="username"]').value = 'admin';
          document.querySelector('input[name="password"]').value = 'uci2026';
          document.querySelector('form button[type="submit"]').click();
        `);
      });
      const url = await client.evalJs('return window.location.pathname;');
      assert.ok(url.endsWith('/index.php'), `Se esperaba index.php y llegó a ${url}`);
      return 'Sesión iniciada correctamente';
    });

    // T02: Split-pane layout (KPIs en 1 fila, izq stats en tabs, der lista pacientes, minimizar/ampliar)
    await runCase('T02 Split-pane + KPIs ancho completo + minimizar/ampliar', '01_desktop_split_light.png', async () => {
      const metrics = await client.evalJs(`
        const left = document.querySelector('.dashboard-left').getBoundingClientRect();
        const right = document.querySelector('.dashboard-right').getBoundingClientRect();
        const kpiTops = Array.from(document.querySelectorAll('.kpi-grid-top .kpi')).map(k => Math.round(k.getBoundingClientRect().top));
        const tbl = document.querySelector('#episodesRightTable');
        const wrap = document.querySelector('.split-table-wrap');
        const rows = tbl ? tbl.querySelectorAll('tbody tr').length : 0;
        const firstHash = tbl ? tbl.querySelector('tbody tr td')?.textContent.trim() : '';
        const tenthCell = tbl ? tbl.querySelectorAll('tbody tr')[9]?.querySelector('td.col-num') : null;
        const hundredCell = tbl ? tbl.querySelectorAll('tbody tr')[99]?.querySelector('td.col-num') : null;
        function measureLines(cell) {
          if (!cell || !cell.firstChild) return { lines: 0, width: 0, textHeight: 0 };
          const r = document.createRange();
          r.selectNodeContents(cell.firstChild);
          const rects = r.getClientRects();
          return {
            lines: rects.length,
            width: Math.round(cell.getBoundingClientRect().width),
            textHeight: rects[0] ? Math.round(rects[0].height) : 0
          };
        }
        const tenthMeasure = measureLines(tenthCell);
        const hundredMeasure = measureLines(hundredCell);
        const csvBtns = document.querySelectorAll('a[href*="export=csv"]').length;
        const enCursoTh = Array.from(document.querySelectorAll('th')).some(th => th.textContent.trim() === 'En Curso');
        const sinNotaTh = Array.from(document.querySelectorAll('th')).some(th => th.textContent.includes('Sin Nota / Curso'));
        return {
          leftWidth: Math.round(left.width),
          rightWidth: Math.round(right.width),
          leftRight: Math.round(left.right),
          rightLeft: Math.round(right.left),
          rightTop: Math.round(right.top),
          kpiRowSpread: kpiTops.length ? (Math.max(...kpiTops) - Math.min(...kpiTops)) : 999,
          overflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          rightTableOverflowX: wrap ? (wrap.scrollWidth - wrap.clientWidth) : 0,
          rows,
          firstHash,
          tenthMeasure,
          hundredMeasure,
          csvBtns,
          enCursoTh,
          sinNotaTh
        };
      `);
      assert.ok(metrics.kpiRowSpread <= 6, `Los 5 KPIs deben ir en una fila (spread=${metrics.kpiRowSpread}px)`);
      assert.ok(metrics.rightLeft >= metrics.leftRight, `Panel derecho debe estar al lado derecho (left.right=${metrics.leftRight}, right.left=${metrics.rightLeft})`);
      assert.ok(metrics.rightTop < 420, `Panel derecho debe verse arriba sin scrollear (top=${metrics.rightTop})`);
      assert.ok(metrics.rightTableOverflowX <= 2, `Tabla derecha no debe cortar columnas horizontalmente (${metrics.rightTableOverflowX}px)`);
      assert.ok(metrics.rows >= 100, `Esperados >=100 episodios visibles en panel derecho, obtenidos=${metrics.rows}`);
      assert.equal(metrics.firstHash, '1', 'Lista de pacientes debe tener numeración #1');
      assert.equal(metrics.tenthMeasure.lines, 1, `Celda #10 no debe partirse en múltiples líneas (${JSON.stringify(metrics.tenthMeasure)})`);
      assert.equal(metrics.hundredMeasure.lines, 1, `Celda #100 no debe partirse en múltiples líneas (${JSON.stringify(metrics.hundredMeasure)})`);
      assert.equal(metrics.csvBtns, 0, 'El botón redundante CSV debe ocultarse de la UI');
      assert.equal(metrics.enCursoTh, true, 'Columna debe decir En Curso');
      assert.equal(metrics.sinNotaTh, false, 'No debe quedar columna Sin Nota / Curso');
      assert.ok(metrics.overflowX <= 2, `Desbordamiento horizontal detectado: ${metrics.overflowX}px`);

      // Probar minimizar/restaurar barra de filtros y comprobar ahorro vertical
      await client.click('#toggleFiltersBtn');
      const filtCollapsed = await client.evalJs(`
        return {
          collapsed: document.getElementById("dashFilterCard").classList.contains("is-collapsed"),
          rightTopMin: Math.round(document.querySelector('.dashboard-right').getBoundingClientRect().top)
        };
      `);
      assert.equal(filtCollapsed.collapsed, true, 'Filtros deben poder minimizarse');
      assert.ok(filtCollapsed.rightTopMin < metrics.rightTop - 40, `Al minimizar filtros la lista debe subir (antes=${metrics.rightTop}, despues=${filtCollapsed.rightTopMin})`);
      await client.click('#toggleFiltersBtn');

      // Probar ampliar/restaurar panel derecho
      await client.click('#toggleExpandListBtn');
      const expWidth = await client.evalJs('return Math.round(document.querySelector(".dashboard-right").getBoundingClientRect().width);');
      assert.ok(expWidth >= 1100, `Al ampliar lista debe ocupar ancho completo (${expWidth}px)`);
      await client.click('#toggleExpandListBtn');

      return `izq=${metrics.leftWidth}px | der=${metrics.rightWidth}px | filas=${metrics.rows}`;
    });

    // T03: Modo Noche / Modo Día + persistencia
    await runCase('T03 Modo Noche / Día + persistencia en recarga', '02_desktop_split_dark.png', async () => {
      const lightBg = await client.evalJs('return getComputedStyle(document.body).backgroundColor;');
      await client.click('#themeToggleBtn');
      await sleep(250);
      const darkState = await client.evalJs(`
        return {
          attr: document.documentElement.getAttribute('data-theme'),
          bodyBg: getComputedStyle(document.body).backgroundColor,
          cardBg: getComputedStyle(document.querySelector('.card')).backgroundColor,
          btn: document.getElementById('themeToggleBtn').textContent.trim()
        };
      `);
      assert.notEqual(darkState.bodyBg, lightBg, 'Color de fondo debe cambiar al activar Modo Noche');
      assert.equal(darkState.attr, 'dark');
      assert.ok(darkState.btn.includes('Modo Día'), `Botón debe cambiar a Modo Día (actual: ${darkState.btn})`);

      await client.navigate(`${baseUrl}/index.php`);
      const persistedAttr = await client.evalJs('return document.documentElement.getAttribute("data-theme");');
      assert.equal(persistedAttr, 'dark', 'Modo Noche debe persistir tras recargar');

      // Captura queda en Dark Mode para 02_desktop_split_dark.png; luego restauramos Claro en T04
      return `light=${lightBg} -> dark=${darkState.bodyBg}`;
    });

    // T04: Regreso a Modo Día + Filtro Año y Rango de Meses
    await runCase('T04 Modo Día + Filtro Año 2026 (Ene-May)', '03_filtered_range_2026.png', async () => {
      await client.click('#themeToggleBtn');
      await sleep(200);
      assert.equal(await client.evalJs('return document.documentElement.getAttribute("data-theme");'), null);

      await client.waitForNavigation(async () => {
        await client.evalJs(`
          const form = document.getElementById('dashFilterForm');
          form.querySelector('select[name="year"]').value = '2026';
          const modeSel = document.getElementById('dashPeriodMode');
          modeSel.value = 'range';
          togglePeriodMode('dash', 'range');
          document.getElementById('dashMonth').value = '1';
          document.getElementById('dashMonthTo').value = '5';
          form.submit();
        `);
      });
      const info = await client.evalJs(`
        const chips = Array.from(document.querySelectorAll('.filter-strip-bar .chip')).map(c => c.textContent.trim());
        const resumen = document.body.textContent.includes('(según filtros)');
        const rows = document.querySelectorAll('#episodesRightTable tbody tr').length;
        return { chips, resumen, rows };
      `);
      assert.equal(info.resumen, true, 'Resumen Anual debe obedecer filtros activos');
      assert.ok(info.chips.some((c) => c.includes('2026')), 'Debe existir chip Año 2026');
      assert.ok(info.rows > 0 && info.rows < 150, `Listado derecho filtrado inválido (${info.rows})`);
      return `${info.rows} episodios en Ene-May 2026`;
    });

    // T05: Filtro Neurológicos Quirúrgicos 2026 estricto y 0 meses vacíos
    await runCase('T05 Neuroquirúrgicos 2026 estricto y 0 meses vacíos', '04_neuro_surg_top10.png', async () => {
      await client.navigate(`${baseUrl}/index.php?year=2026&clinical_group=neuro_surg`);
      await client.click('#tabBtnTopDx');
      await sleep(150);
      const check = await client.evalJs(`
        const dxRows = document.querySelectorAll('#topDxTable tbody tr td:nth-child(2)');
        const names = Array.from(dxRows).map(td => td.textContent.trim());
        const emptyMonths = (typeof monthlyMeta !== 'undefined')
          ? monthlyMeta.filter(m => !m.topDx || m.topDx.length === 0).map(m => m.ym)
          : [];
        const hasResp = names.some(n => n.includes('INSUFICIENCIA RESPIRATORIA'));
        const hasAorta = names.some(n => n.includes('AORTA'));
        const hasPoMediato = names.some(n => n.startsWith('PO.MEDIATO'));
        return { names, emptyMonths, hasResp, hasAorta, hasPoMediato };
      `);
      assert.equal(check.hasResp, false, 'Top 10 neuro_surg NO debe incluir Insuficiencia Respiratoria');
      assert.equal(check.hasAorta, false, 'Top 10 neuro_surg NO debe incluir Reemplazo de Aorta');
      assert.equal(check.hasPoMediato, false, 'Top 10 NO debe duplicar prefijo PO.MEDIATO');
      assert.equal(check.emptyMonths.length, 0, `Meses sin diagnóstico en neuro_surg 2026: ${check.emptyMonths.join(', ')}`);
      return `${check.names.length} dx estrictos, 0 meses vacíos`;
    });

    // T06: Buscador Shock -> Subclasificación jerárquica + tooltip estricto + enlace a pacientes
    await runCase('T06 Buscador Shock -> Subclasificación jerárquica y enlace historias', '05_shock_substats.png', async () => {
      await client.navigate(`${baseUrl}/index.php?kw=shock`);
      const cardData = await client.evalJs(`
        const h3 = Array.from(document.querySelectorAll('.card h3')).find(h => h.textContent.includes('Tipos de Shock'));
        if (!h3) return null;
        const card = h3.closest('.card');
        const items = Array.from(card.querySelectorAll('li')).map(li => li.textContent.trim());
        const subItems = Array.from(card.querySelectorAll('.shock-sublist li')).map(li => li.textContent.trim());
        const firstLink = card.querySelector('li a[href^="patients.php"]')?.getAttribute('href') || '';
        const aprMeta = (typeof monthlyMeta !== 'undefined') ? monthlyMeta.find(m => m.ym === '2026-04') : null;
        const aprNonShock = aprMeta ? (aprMeta.topDx || []).filter(d => !d.dx.includes('SHOCK') && !d.dx.includes('CHOQUE')).map(d => d.dx) : [];
        return { title: h3.textContent.trim(), items, subItems, firstLink, aprNonShock };
      `);
      assert.ok(cardData, 'Debe mostrarse la tarjeta Sub-estadística: Tipos de Shock');
      assert.ok(cardData.items.some((t) => t.includes('Shock Cardiogénico')), 'Debe listar Shock Cardiogénico');
      assert.ok(cardData.items.some((t) => t.includes('Shock Hipovolémico')), 'Debe listar Shock Hipovolémico');
      assert.ok(cardData.items.some((t) => t.includes('Shock Distributivo')), 'Debe listar Shock Distributivo');
      assert.ok(cardData.items.some((t) => t.includes('Shock Obstructivo')), 'Debe listar Shock Obstructivo');
      assert.ok(cardData.subItems.some((t) => t.includes('Shock Séptico')), 'Distributivo debe desglosar Shock Séptico');
      assert.ok(cardData.subItems.some((t) => t.includes('Shock Vasopléjico')), 'Distributivo debe desglosar Shock Vasopléjico');
      assert.ok(cardData.subItems.some((t) => t.includes('Shock Anafiláctico')), 'Distributivo debe desglosar Shock Anafiláctico');
      assert.ok(cardData.subItems.some((t) => t.includes('Shock Neurogénico')), 'Distributivo debe desglosar Shock Neurogénico');
      assert.equal(cardData.aprNonShock.length, 0, `Abril 2026 kw=shock filtró diagnósticos ajenos: ${cardData.aprNonShock.join(', ')}`);
      assert.ok(cardData.firstLink.includes('pids='), 'Sub-estadística Shock debe enlazar a patients.php?pids=...');

      await client.navigate(`${baseUrl}/${cardData.firstLink}`);
      const patChip = await client.evalJs('return document.body.textContent.includes("Subgrupo seleccionado");');
      assert.equal(patChip, true, 'patients.php?pids= debe mostrar chip Subgrupo seleccionado');
      await client.navigate(`${baseUrl}/index.php?kw=shock`);
      await client.evalJs('Array.from(document.querySelectorAll(".card h3")).find(h => h.textContent.includes("Tipos de Shock"))?.scrollIntoView({ block: "center" });');
      return `${cardData.title} (${cardData.items.length} ítems)`;
    });

    // T07: Clic en barra mensual y barra de categoría -> historias clínicas
    await runCase('T07 Clic en barras estadísticas abre historias de pacientes', '06_bar_inspector.png', async () => {
      await client.navigate(`${baseUrl}/index.php?year=2026`);
      const inspected = await client.evalJs(`
        showMonthInspector(0);
        showCatInspector(0);
        const mBox = document.getElementById('monthBarInspector');
        const cBox = document.getElementById('catBarInspector');
        const patLinks = mBox.querySelectorAll('a[href^="patient_detail.php?id="]');
        const catLinks = cBox.querySelectorAll('a[href^="patient_detail.php?id="]');
        return {
          mCount: patLinks.length,
          firstPatHref: patLinks[0]?.getAttribute('href') || '',
          cCount: catLinks.length
        };
      `);
      assert.ok(inspected.mCount >= 1, 'Barra mensual debe listar enlaces directos a historia clínica del paciente');
      assert.ok(inspected.cCount >= 1, 'Barra de categoría debe listar enlaces directos a historia clínica del paciente');

      await client.navigate(`${baseUrl}/${inspected.firstPatHref}`);
      const okDetail = await client.evalJs('return document.body.textContent.includes("Historial Cronológico de Internaciones") && document.body.textContent.includes("Terapias e Indicaciones Registradas");');
      assert.equal(okDetail, true, 'La historia clínica del paciente enlazado debe abrir y mostrar Terapias e Indicaciones Registradas');
      await client.navigate(`${baseUrl}/index.php?year=2026`);
      await client.evalJs('showMonthInspector(0); showCatInspector(0); document.getElementById("monthBarInspector")?.scrollIntoView({ block: "center" });');
      return `${inspected.mCount} historias en mes, ${inspected.cCount} en categoría`;
    });

    // T08: Filtro rápido en vivo del panel derecho
    await runCase('T08 Filtro rápido en vivo en panel derecho', null, async () => {
      const before = await client.evalJs('return document.querySelectorAll("#episodesRightTable tbody tr").length;');
      const after = await client.evalJs(`
        const inp = document.getElementById('quickEpFilter');
        const firstName = document.querySelector('#episodesRightTable tbody tr td:nth-child(2) strong').textContent.trim().split(' ')[0];
        inp.value = firstName;
        inp.dispatchEvent(new Event('input', { bubbles: true }));
        const visible = Array.from(document.querySelectorAll('#episodesRightTable tbody tr')).filter(tr => tr.style.display !== 'none').length;
        return visible;
      `);
      assert.ok(after >= 1 && after <= before, `Filtro rápido inválido (before=${before}, after=${after})`);
      return `Filtro cliente redujo de ${before} a ${after} filas`;
    });

    // T09: Navegación y cero errores en páginas secundarias
    await runCase('T09 Informe Completo, Pacientes, Revisión, Palabras Clave e Importar', '07_patients_and_reports.png', async () => {
      for (const route of ['dx_report.php?year=2026', 'review.php', 'keywords.php', 'import.php', 'patients.php?year=2026']) {
        await client.navigate(`${baseUrl}/${route}`);
        const check = await client.evalJs(`
          return {
            title: document.title,
            overflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth
          };
        `);
        assert.ok(check.title.length > 0, `Título vacío en ${route}`);
        assert.ok(check.overflowX <= 4, `Overflow horizontal en ${route}: ${check.overflowX}px`);
      }
      const hasPatNum = await client.evalJs('return document.querySelector("table tbody tr td.sub")?.textContent.trim() === "1";');
      assert.equal(hasPatNum, true, 'patients.php debe mostrar columna numerada #');
      const hasAdvMamani = await client.evalJs('return Boolean(document.querySelector("input[name=age_min]") && document.querySelector("input[name=los_min]") && document.querySelector("select[name=origin_service]") && document.querySelector("select[name=has_alta]") && document.querySelector("select[name=therapy]"));');
      assert.equal(hasAdvMamani, true, 'patients.php debe mostrar filtros de Edad, Estadía, Procedencia, Control de Alta y Terapia');
      return '5 rutas secundarias verificadas sin errores';
    });

    // T10: Responsive móvil/tablet (768x1024)
    await runCase('T10 Diseño responsivo (768x1024)', '08_mobile_stacked.png', async () => {
      await client.setViewport(768, 1024, true);
      await client.navigate(`${baseUrl}/index.php?year=2026`);
      const mob = await client.evalJs(`
        const left = document.querySelector('.dashboard-left').getBoundingClientRect();
        const right = document.querySelector('.dashboard-right').getBoundingClientRect();
        return {
          leftBottom: Math.round(left.bottom),
          rightTop: Math.round(right.top),
          overflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth
        };
      `);
      assert.ok(mob.rightTop >= mob.leftBottom - 4, `En tablet/móvil debe apilarse verticalmente (left.bottom=${mob.leftBottom}, right.top=${mob.rightTop})`);
      assert.ok(mob.overflowX <= 4, `Overflow horizontal móvil: ${mob.overflowX}px`);
      return `Apilado vertical limpio (overflow=${mob.overflowX}px)`;
    });

    // T11: Descarga Excel (.xlsx) real autenticada (PK signature + sin bytes corruptos) y filtros Dr. Mamani en UI
    await runCase('T11 Exportación Excel (.xlsx) válida y filtros Mamani en Dashboard', null, async () => {
      await client.setViewport(1440, 950, false);
      await client.navigate(`${baseUrl}/index.php?year=2026&age_min=18&origin_service=Quir%C3%B3fano`);
      const uiAndXlsx = await client.evalJs(`
        const hasAgeMin = Boolean(document.querySelector('input[name="age_min"]'));
        const hasLosMin = Boolean(document.querySelector('input[name="los_min"]'));
        const hasOrigin = Boolean(document.querySelector('select[name="origin_service"]'));
        const hasAltaSel = Boolean(document.querySelector('select[name="has_alta"]'));
        const hasTherapySel = Boolean(document.querySelector('select[name="therapy"]'));
        const hasTherapyCard = Boolean(document.getElementById('secTerapiasAltas'));
        const advVisible = getComputedStyle(document.getElementById('advFilterBox')).display !== 'none';
        const resp = await fetch('index.php?year=2026&export=xlsx');
        const ctype = resp.headers.get('content-type') || '';
        const buf = new Uint8Array(await resp.arrayBuffer());
        const sig = String.fromCharCode(buf[0] || 0, buf[1] || 0);
        const respPat = await fetch('patients.php?year=2026&export=xlsx');
        const bufPat = new Uint8Array(await respPat.arrayBuffer());
        const sigPat = String.fromCharCode(bufPat[0] || 0, bufPat[1] || 0);
        const respV2 = await fetch('index.php?year=2026&has_alta=formal&therapy=vasoactives');
        return {
          hasAgeMin,
          hasLosMin,
          hasOrigin,
          hasAltaSel,
          hasTherapySel,
          hasTherapyCard,
          advVisible,
          status: resp.status,
          ctype,
          sig,
          len: buf.length,
          statusPat: respPat.status,
          sigPat,
          lenPat: bufPat.length,
          statusV2: respV2.status
        };
      `);
      assert.equal(uiAndXlsx.hasAgeMin && uiAndXlsx.hasLosMin && uiAndXlsx.hasOrigin && uiAndXlsx.hasAltaSel && uiAndXlsx.hasTherapySel, true, 'Dashboard debe mostrar filtros Edad, Estadía, Procedencia, Control de Alta y Terapia');
      assert.equal(uiAndXlsx.hasTherapyCard, true, 'Dashboard debe incluir tarjeta de Control de Altas y Soporte UTI');
      assert.equal(uiAndXlsx.statusV2, 200, 'Filtro v2 has_alta+therapy debe responder 200');
      assert.equal(uiAndXlsx.advVisible, true, 'Panel Avanzados debe abrirse automáticamente con filtros Mamani activos');
      assert.equal(uiAndXlsx.status, 200);
      assert.ok(uiAndXlsx.ctype.includes('spreadsheetml.sheet'), `Content-Type inesperado: ${uiAndXlsx.ctype}`);
      assert.equal(uiAndXlsx.sig, 'PK', `XLSX dashboard debe iniciar con firma PK limpia (obtuvo ${uiAndXlsx.sig})`);
      assert.ok(uiAndXlsx.len > 2000, `XLSX dashboard demasiado pequeño (${uiAndXlsx.len} bytes)`);
      assert.equal(uiAndXlsx.statusPat, 200);
      assert.equal(uiAndXlsx.sigPat, 'PK', `XLSX patients debe iniciar con firma PK limpia (obtuvo ${uiAndXlsx.sigPat})`);
      assert.ok(uiAndXlsx.lenPat > 2000, `XLSX patients demasiado pequeño (${uiAndXlsx.lenPat} bytes)`);
      await client.navigate(`${baseUrl}/dx_report.php?year=2026&age_min=50&origin_service=Quir%C3%B3fano`);
      const dxRptBanner = await client.evalJs('return document.body.textContent.includes("Edad: ≥ 50") && document.body.textContent.includes("Procedencia: Quirófano");');
      assert.equal(dxRptBanner, true, 'dx_report.php debe reflejar filtros de Edad y Procedencia');
      return `XLSX Dashboard=${uiAndXlsx.len}B (PK) | Pacientes=${uiAndXlsx.lenPat}B (PK) | dx_report Mamani OK`;
    });

    assert.equal(client.pageErrors.length, 0, `Errores JS de página: ${client.pageErrors.join(' | ')}`);
    assert.equal(client.consoleErrors.length, 0, `Errores de consola: ${client.consoleErrors.join(' | ')}`);
    assert.equal(client.failedRequests.length, 0, `Peticiones fallidas: ${client.failedRequests.join(' | ')}`);

    console.log(`\nALL ${results.length} VISUAL & FUNCTIONAL TESTS PASSED!`);
  } finally {
    const htmlRows = results.map((r) => `
      <tr>
        <td><strong>${r.name}</strong></td>
        <td style="color:${r.status === 'PASS' ? '#16a34a' : '#dc2626'};font-weight:700;">${r.status}</td>
        <td>${r.ms} ms</td>
        <td>${r.detail}</td>
        <td>${r.shot ? `<a href="${r.shot}" target="_blank">${r.shot}</a>` : '—'}</td>
      </tr>
    `).join('');
    try {
      fs.writeFileSync(
        path.join(opts.outDir, 'report.html'),
        `<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Reporte Test Visual UCI</title><style>body{font-family:Segoe UI,sans-serif;padding:20px;background:#f8fafc;color:#0f172a}table{width:100%;border-collapse:collapse;background:#fff}th,td{padding:8px 10px;border:1px solid #e2e8f0;text-align:left}th{background:#0f172a;color:#fff}</style></head><body><h1>Reporte Automatizado de Pruebas Visuales y Funcionales</h1><table><thead><tr><th>Prueba</th><th>Estado</th><th>Tiempo</th><th>Detalle</th><th>Captura</th></tr></thead><tbody>${htmlRows}</tbody></table></body></html>`
      );
      fs.writeFileSync(path.join(opts.outDir, 'report.json'), JSON.stringify({ results }, null, 2));
    } catch {}

    if (client) client.close();
    if (browserProc && !browserProc.killed) browserProc.kill('SIGKILL');
    if (phpProc && !phpProc.killed) phpProc.kill('SIGKILL');
    try { fs.rmSync(profileDir, { recursive: true, force: true }); } catch {}
  }
}

runSuite(parseArgs(process.argv.slice(2))).catch((err) => {
  console.error('VISUAL SUITE FAILED:', err);
  process.exit(1);
});
