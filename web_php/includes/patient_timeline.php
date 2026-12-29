<?php
/**
 * Componente visual reutilizable: Línea de Tiempo / Gantt y Semáforo de Completitud de Ingresos.
 *
 * Variables esperadas (antes de hacer `require`):
 *   - array $timelineEpisodes: lista de episodios del mismo paciente, cada uno con `_ctrl` y `_comp`
 *   - int   $timelineCurrentEpId (opcional): episodio activo a resaltar
 *   - bool  $timelineCompact (opcional): modo compacto para mapa_ingresos.php
 */

if (!empty($timelineEpisodes)) {
    $GLOBALS['_uci_tl_seq'] = ($GLOBALS['_uci_tl_seq'] ?? 0) + 1;
    $tlUid = 'tl-' . $GLOBALS['_uci_tl_seq'];
    $tlCurrentId = (int)($timelineCurrentEpId ?? 0);
    $tlCompact = !empty($timelineCompact);

    $tlSorted = array_values($timelineEpisodes);
    usort($tlSorted, static function (array $a, array $b): int {
        $ca = $a['_ctrl'];
        $cb = $b['_ctrl'];
        $ka = $ca['adm_date'] ?: ($ca['dis_date'] ?: sprintf('%04d-%02d-01', (int)($a['year'] ?? 9999), (int)($a['month'] ?? 12)));
        $kb = $cb['adm_date'] ?: ($cb['dis_date'] ?: sprintf('%04d-%02d-01', (int)($b['year'] ?? 9999), (int)($b['month'] ?? 12)));
        return strcmp($ka, $kb) ?: ((int)$a['id'] <=> (int)$b['id']);
    });

    // Calcular rango para la vista Gantt a escala real
    $ganttStartDates = [];
    $ganttEndDates = [];
    $hasValidSpan = false;
    foreach ($tlSorted as $te) {
        $tc = $te['_ctrl'];
        $sD = $tc['adm_date'] ?? $tc['dis_date'];
        $eD = $tc['dis_date'] ?? $tc['adm_date'];
        if ($sD && $eD) {
            if ($eD < $sD) {
                $tmp = $sD;
                $sD = $eD;
                $eD = $tmp;
            }
            $ganttStartDates[] = strtotime($sD . ' 00:00:00 UTC');
            $ganttEndDates[] = strtotime($eD . ' 00:00:00 UTC') + 86400; // fin inclusivo del día
            $hasValidSpan = true;
        }
    }
    $ganttMin = $hasValidSpan ? min($ganttStartDates) : 0;
    $ganttMax = $hasValidSpan ? max($ganttEndDates) : 0;
    $rawSpan = max(86400, $ganttMax - $ganttMin);
    $pad = max(86400, (int)round($rawSpan * 0.04));
    $ganttMin -= $pad;
    $ganttMax += $pad;
    $ganttSpan = max(86400 * 3, $ganttMax - $ganttMin);
    $showGanttToggle = ($hasValidSpan && count($tlSorted) >= 2);

    $tlTicks = [];
    if ($showGanttToggle) {
        $spanDays = $ganttSpan / 86400;
        $fmt = $spanDays > 120 ? 'm/Y' : 'd/m/y';
        for ($ti = 0; $ti <= 4; $ti++) {
            $ts = (int)round($ganttMin + ($ganttSpan * ($ti / 4)));
            $tlTicks[] = gmdate($fmt, $ts);
        }
    }

    $tlCompleteCnt = 0;
    $tlPartialCnt = 0;
    $tlIncompleteCnt = 0;
    foreach ($tlSorted as $te) {
        $lv = $te['_comp']['level'] ?? 'INCOMPLETO';
        if ($lv === 'COMPLETO') $tlCompleteCnt++;
        elseif ($lv === 'PARCIAL') $tlPartialCnt++;
        else $tlIncompleteCnt++;
    }
    ?>
    <div class="tl-wrap" id="<?= h($tlUid) ?>">
      <div class="tl-head">
        <div class="tl-legend">
          <span class="tl-legend-item"><span class="tl-swatch is-complete"></span>Completo: <?= $tlCompleteCnt ?></span>
          <span class="tl-legend-item"><span class="tl-swatch is-partial"></span>Parcial: <?= $tlPartialCnt ?></span>
          <span class="tl-legend-item"><span class="tl-swatch is-incomplete"></span>Incompleto: <?= $tlIncompleteCnt ?></span>
          <?php if (!$tlCompact): ?>
            <span class="sub" style="font-size:0.74rem;">(clic en un ingreso para abrir su control)</span>
          <?php endif; ?>
        </div>
        <?php if ($showGanttToggle): ?>
          <div class="tl-mode-toggle" role="tablist" aria-label="Modo de visualización">
            <button type="button" class="tl-mode-btn active" data-mode="chain" onclick="window.switchTimelineMode('<?= h($tlUid) ?>', 'chain')">Secuencial</button>
            <button type="button" class="tl-mode-btn" data-mode="gantt" onclick="window.switchTimelineMode('<?= h($tlUid) ?>', 'gantt')">Escala real (Gantt)</button>
          </div>
        <?php endif; ?>
      </div>

      <div class="tl-chain">
        <?php
        $prevCtrl = null;
        foreach ($tlSorted as $idx => $te):
            $teId = (int)$te['id'];
            $tc = $te['_ctrl'];
            $tComp = $te['_comp'];
            [$teStLbl, $teStCls] = stay_status_badge((string)($te['stay_status'] ?? 'SIN_NOTA_ALTA'));
            $isCur = ($tlCurrentId > 0 && $teId === $tlCurrentId);

            // Conector con el episodio anterior (brecha o solapamiento)
            if ($prevCtrl !== null):
                $gapDays = compute_episodes_gap_days($prevCtrl, $tc);
                $gapCls = '';
                $gapTxt = 'sin fechas comparables';
                if ($gapDays !== null) {
                    if ($gapDays < 0) {
                        $gapCls = 'is-overlap';
                        $gapTxt = '⚠ Solapado ' . abs($gapDays) . 'd con el ingreso anterior';
                    } elseif ($gapDays === 0) {
                        $gapCls = 'is-close';
                        $gapTxt = 'Mismo día (0d de separación)';
                    } elseif ($gapDays <= 15) {
                        $gapCls = 'is-close';
                        $gapTxt = '+' . $gapDays . 'd después del egreso previo (cercano)';
                    } else {
                        $gapTxt = '+' . $gapDays . 'd después del egreso previo';
                    }
                }
        ?>
          <div class="tl-gap-wrap">
            <div class="tl-gap-line <?= $gapCls ?>"></div>
            <span class="tl-gap-pill <?= $gapCls ?>"><?= h($gapTxt) ?></span>
          </div>
        <?php endif; ?>

          <a class="tl-node <?= h($tComp['bar_class']) ?><?= $isCur ? ' is-current' : '' ?>"
             href="control_fechas.php?ep=<?= $teId ?>"
             title="Abrir control de Ingreso/Alta del Episodio #<?= $teId ?>">
            <div class="tl-node-top">
              <div class="tl-node-title">
                <strong>#<?= $teId ?></strong>
                <span class="badge <?= h($tComp['badge_class']) ?>"><?= h($tComp['label']) ?> · <?= (int)$tComp['score'] ?>/<?= (int)$tComp['max_score'] ?></span>
                <span class="badge <?= h($teStCls) ?>"><?= h($teStLbl) ?></span>
                <?php if ($isCur): ?><span class="badge badge-blue">Actual</span><?php endif; ?>
                <?php if ($tc['has_fn_mismatch']): ?><span class="badge badge-purple">Dif. nombre arch.</span><?php endif; ?>
              </div>
              <div class="sub" style="font-size:0.74rem;margin:0;">
                Adm: <strong><?= (int)$tc['n_adm'] ?></strong> · Alta/Def: <strong><?= (int)($tc['n_alta'] + $tc['n_def']) ?></strong> · Evo: <strong><?= (int)$tc['n_evo'] ?></strong> · Ind: <strong><?= (int)$tc['n_ind'] ?></strong>
              </div>
            </div>

            <div class="tl-bar-row">
              <div class="tl-date-end<?= $tc['missing_adm'] ? ' is-missing' : '' ?>">
                <?= $tc['missing_adm'] ? '✗ Sin ingreso' : ('● ' . h(format_date_es($tc['adm_date']))) ?>
              </div>
              <div class="tl-bar-track">
                <div class="tl-bar-fill <?= h($tComp['bar_class']) ?>"></div>
                <span class="tl-bar-label">
                  <?php if ($tc['inverted']): ?>
                    Fechas invertidas
                  <?php elseif ($tc['los_days'] !== null): ?>
                    <?= (int)$tc['los_days'] ?> <?= (int)$tc['los_days'] === 1 ? 'día' : 'días' ?><?= $tc['no_formal_alta'] ? ' · Sin nota formal' : '' ?>
                  <?php else: ?>
                    Estancia pendiente
                  <?php endif; ?>
                </span>
              </div>
              <div class="tl-date-end is-right<?= ($tc['missing_dis'] || $tc['no_formal_alta'] || $tc['inverted']) ? ' is-missing' : '' ?>">
                <?php if ($tc['missing_dis']): ?>
                  ✗ Sin alta
                <?php elseif ($tc['no_formal_alta']): ?>
                  ? <?= h(format_date_es($tc['dis_date'])) ?>
                <?php else: ?>
                  ◆ <?= h(format_date_es($tc['dis_date'])) ?>
                <?php endif; ?>
              </div>
            </div>

            <div class="tl-checks">
              <?php foreach ($tComp['checks'] as $ch):
                  $sym = $ch['state'] === 'ok' ? '✓' : ($ch['state'] === 'warn' ? '!' : '✗');
              ?>
                <span class="tl-check <?= h($ch['state']) ?>" title="<?= h($ch['title']) ?>"><?= $sym ?> <?= h($ch['label']) ?></span>
              <?php endforeach; ?>
            </div>
          </a>
        <?php
            $prevCtrl = $tc;
        endforeach;
        ?>
      </div>

      <?php if ($showGanttToggle): ?>
        <div class="tl-gantt">
          <div class="tl-gantt-axis">
            <?php foreach ($tlTicks as $tk): ?>
              <span><?= h($tk) ?></span>
            <?php endforeach; ?>
          </div>
          <?php foreach ($tlSorted as $te):
              $teId = (int)$te['id'];
              $tc = $te['_ctrl'];
              $tComp = $te['_comp'];
              $isCur = ($tlCurrentId > 0 && $teId === $tlCurrentId);
              $sD = $tc['adm_date'] ?? $tc['dis_date'];
              $eD = $tc['dis_date'] ?? $tc['adm_date'];
              $leftPct = 0.0;
              $widthPct = 100.0;
              if ($sD && $eD) {
                  if ($eD < $sD) {
                      $tmp = $sD;
                      $sD = $eD;
                      $eD = $tmp;
                  }
                  $ts1 = strtotime($sD . ' 00:00:00 UTC');
                  $ts2 = strtotime($eD . ' 00:00:00 UTC') + 86400;
                  $leftPct = max(0.0, min(98.0, (($ts1 - $ganttMin) / $ganttSpan) * 100));
                  $widthPct = max(1.8, min(100.0 - $leftPct, (($ts2 - $ts1) / $ganttSpan) * 100));
              }
              $tip = '#' . $teId . ' · ' . $tComp['label'] . ' (' . $tComp['score'] . '/' . $tComp['max_score'] . ') · '
                  . format_date_es($tc['adm_date']) . ' → ' . format_date_es($tc['dis_date'])
                  . ($tc['los_days'] !== null ? ' (' . $tc['los_days'] . 'd)' : '');
          ?>
            <div class="tl-gantt-row">
              <div class="tl-gantt-lbl" title="<?= h($tip) ?>">
                #<?= $teId ?> · <?= h($tComp['label']) ?>
              </div>
              <div class="tl-gantt-track">
                <a class="tl-gantt-bar <?= h($tComp['bar_class']) ?><?= $isCur ? ' is-current' : '' ?>"
                   href="control_fechas.php?ep=<?= $teId ?>"
                   style="left:<?= number_format($leftPct, 2, '.', '') ?>%;width:<?= number_format($widthPct, 2, '.', '') ?>%;"
                   title="<?= h($tip) ?>">
                  <?= $widthPct >= 9 ? h(($tc['los_days'] ?? '?') . 'd') : '' ?>
                </a>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php if (empty($GLOBALS['__uci_tl_script_loaded'])): $GLOBALS['__uci_tl_script_loaded'] = true; ?>
    <script>
    window.switchTimelineMode = function (uid, mode) {
      var wrap = document.getElementById(uid);
      if (!wrap) return;
      var chain = wrap.querySelector('.tl-chain');
      var gantt = wrap.querySelector('.tl-gantt');
      if (chain) chain.classList.toggle('hidden', mode === 'gantt');
      if (gantt) gantt.classList.toggle('active', mode === 'gantt');
      wrap.querySelectorAll('.tl-mode-btn').forEach(function (btn) {
        btn.classList.toggle('active', btn.dataset.mode === mode);
      });
    };
    </script>
    <?php endif;
}
