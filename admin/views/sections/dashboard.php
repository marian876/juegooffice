<?php
// Vista: resumen general del panel docente.
?>
<div class="section <?= $activeSection === 'dashboard' ? 'active' : '' ?>" id="sec-dashboard">
  <div class="sec-title">📊 Resumen general</div>
  <div class="stats-row">
    <div class="stat g"><div class="val"><?=$totalAlumnos?></div><div class="lbl">Alumnos</div></div>
    <div class="stat b"><div class="val"><?=count($lecciones)?></div><div class="lbl">Lecciones</div></div>
    <div class="stat y"><div class="val"><?=$totalComp?></div><div class="lbl">Completaciones</div></div>
    <?php
    $xpMaxRow = $pdo->query("
        SELECT AVG(total) as avg_max FROM (
            SELECT a.id, COALESCE(SUM(l.xp_max),0) AS total
            FROM eq_alumnos a
            LEFT JOIN eq_curso_lecciones cl ON cl.curso_id=a.curso_id AND cl.activa=1
            LEFT JOIN eq_lecciones l ON l.id=cl.leccion_id AND l.activa=1
            GROUP BY a.id
        ) t
    ")->fetchColumn();
    $xpMaxProm = (int)($xpMaxRow ?? 0);
    ?>
    <div class="stat p">
      <div class="val"><?=number_format($promedioXP)?></div>
      <div class="lbl">XP promedio</div>
      <?php if($xpMaxProm > 0): ?>
      <div style="font-size:11px;color:var(--muted);margin-top:4px;">
        de <?=number_format($xpMaxProm)?> posibles
      </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="form-card">
    <h3>🏆 Top alumnos</h3>
    <div class="table-wrap"><table>
      <thead><tr><th>#</th><th>Alumno</th><th>Curso</th><th>XP / Máx posible</th><th>%</th><th>Nivel</th><th>Lecciones</th><th>Logros</th><th>Racha</th></tr></thead>
      <tbody>
      <?php $top=$pdo->query("
        SELECT a.*, c.nombre AS cn,
               COUNT(DISTINCT p.id) AS comp,
               COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0) AS xp_real,
               COALESCE((
                 SELECT SUM(l2.xp_max)
                 FROM eq_progreso p2
                 JOIN eq_lecciones l2 ON l2.id=p2.leccion_id
                 WHERE p2.alumno_id=a.id
               ),0) AS xp_posible,
               (SELECT COUNT(*) FROM eq_logros_alumno la WHERE la.alumno_id=a.id) AS logros
        FROM eq_alumnos a
        LEFT JOIN eq_cursos c ON c.id=a.curso_id
        LEFT JOIN eq_progreso p ON p.alumno_id=a.id AND p.completado=1
        LEFT JOIN eq_lecciones l ON l.id=p.leccion_id
        GROUP BY a.id ORDER BY a.xp DESC LIMIT 10
      ")->fetchAll();
      foreach($top as $i=>$a):
        $pct = $a['xp_posible'] > 0 ? min(100, round(($a['xp_real'] / $a['xp_posible']) * 100)) : 0;
        $pctColor = $pct >= 90 ? 'var(--green)' : ($pct >= 60 ? 'var(--yellow)' : 'var(--pink)');
      ?>
      <tr><td><?=$i+1?></td>
      <td>
        <span onclick="verDetalleAlumno(<?= $a['id'] ?>)" style="cursor:pointer;">
          <?=$avatares[$a['avatar']]??'🦊'?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?=htmlspecialchars($a['nombre'])?></strong>
        </span>
      </td>
      <td><span class="badge curso"><?=htmlspecialchars($a['cn']??'—')?></span></td>
      <td style="color:var(--yellow);font-weight:800">
        <?=number_format($a['xp_real'])?>
        <span style="color:var(--muted);font-weight:400;font-size:11px;">/ <?=number_format($a['xp_posible'])?></span>
      </td>
      <td style="font-weight:800;color:<?=$pctColor?>"><?=$pct?>%</td>
      <td><?=$a['nivel']?></td><td><?=$a['comp']?></td><td style="text-align:center"><?= ($a['logros']??0)>0 ? '🏅 '.($a['logros']??0) : '<span style="color:var(--muted)">—</span>' ?></td><td>🔥<?=$a['racha']?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
</div>
