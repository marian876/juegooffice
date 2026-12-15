<?php
// Vista: reporte especial de plagio y capturas.
?>
<div class="section <?= $activeSection === 'plagio' ? 'active' : '' ?>" id="sec-plagio">
  <div class="sec-title">🛡️ Reporte especial de plagio</div>

  <div class="stats-row">
    <div class="stat p"><div class="val"><?= number_format($plagioTotalIntentos) ?></div><div class="lbl">Intentos detectados</div></div>
    <div class="stat y"><div class="val"><?= number_format($plagioAlumnosMarcados) ?></div><div class="lbl">Alumnos con intentos</div></div>
    <div class="stat b"><div class="val"><?= htmlspecialchars(date('d/m', strtotime($plagioDesde))) ?> - <?= htmlspecialchars(date('d/m', strtotime($plagioHasta))) ?></div><div class="lbl">Período</div></div>
  </div>

  <div class="form-card">
    <h3>Filtros</h3>
    <form method="GET" class="form-grid">
      <input type="hidden" name="sec" value="plagio">
      <div class="field">
        <label>Desde</label>
        <input type="date" name="plagio_desde" value="<?= htmlspecialchars($plagioDesde) ?>">
      </div>
      <div class="field">
        <label>Hasta</label>
        <input type="date" name="plagio_hasta" value="<?= htmlspecialchars($plagioHasta) ?>">
      </div>
      <div class="field">
        <label>Curso</label>
        <select name="plagio_curso" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
          <option value="0">Todos los cursos</option>
          <?php foreach($cursos as $c): ?>
          <option value="<?= $c['id'] ?>" <?= $plagioCurso===$c['id']?'selected':'' ?>><?= htmlspecialchars($c['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>Alumno</label>
        <input name="plagio_alumno" value="<?= htmlspecialchars($plagioAlumno) ?>" placeholder="Nombre o correo">
      </div>
      <div class="full actions">
        <button class="btn primary" type="submit">Aplicar filtros</button>
        <a class="btn secondary" href="?sec=plagio">Limpiar</a>
      </div>
    </form>
  </div>

  <div class="form-card">
    <h3>Resumen por alumno</h3>
    <?php if(empty($plagioResumen)): ?>
      <div class="msg ok">No hay intentos detectados para el período seleccionado.</div>
    <?php else: ?>
    <div class="table-wrap"><table id="tabla-plagio-resumen">
      <thead><tr>
        <th>Alumno</th><th>Curso</th><th>Intentos</th><th>Primero</th><th>Último</th>
      </tr></thead>
      <tbody>
      <?php foreach($plagioResumen as $r): ?>
      <tr>
        <td>
          <span onclick="verDetalleAlumno(<?= $r['id'] ?>)" style="cursor:pointer;">
            <?= avatarEmoji($r, $avatares) ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars($r['nombre']) ?></strong>
          </span><br><span style="font-size:11px;color:var(--muted);"><?= htmlspecialchars($r['email'] ?? '') ?></span>
        </td>
        <td><span class="badge curso"><?= htmlspecialchars($r['curso_nombre'] ?? '—') ?></span></td>
        <td><span style="font-weight:900;color:var(--pink);"><?= number_format((int)$r['intentos']) ?></span></td>
        <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime($r['primera_fecha']))) ?></td>
        <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime($r['ultima_fecha']))) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>

  <div class="form-card">
    <h3>Detalle de intentos</h3>
    <?php if(empty($plagioDetalle)): ?>
      <div style="color:var(--muted);font-size:13px;">Sin registros para mostrar.</div>
    <?php else: ?>
    <div class="table-wrap"><table id="tabla-plagio-detalle">
      <thead><tr>
        <th>Fecha</th><th>Alumno</th><th>Curso</th><th>Lección</th><th>Tipo</th><th>Atajo</th><th>Contexto</th>
      </tr></thead>
      <tbody>
      <?php foreach($plagioDetalle as $d): ?>
      <tr>
        <td><?= htmlspecialchars(date('d/m/Y H:i:s', strtotime($d['fecha']))) ?></td>
        <td>
          <span onclick="verDetalleAlumno(<?= $d['alumno_id'] ?? $d['id'] ?? 0 ?>)" style="cursor:pointer;">
            <?= avatarEmoji($d, $avatares) ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars($d['nombre']) ?></strong>
          </span>
        </td>
        <td><?= htmlspecialchars($d['curso_nombre'] ?? '—') ?></td>
        <td><?= htmlspecialchars($d['leccion_titulo'] ?? 'Mapa del juego') ?></td>
        <td><span class="badge off"><?= htmlspecialchars($d['tipo']) ?></span></td>
        <td><code><?= htmlspecialchars($d['atajo'] ?? '—') ?></code></td>
        <td><code><?= htmlspecialchars($d['contexto'] ?? '—') ?></code></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
</div>
