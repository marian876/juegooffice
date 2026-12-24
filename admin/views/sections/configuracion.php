<?php
// Vista: configuración visual de la pantalla del mapa.
?>
<div class="section <?= $activeSection === 'configuracion' ? 'active' : '' ?>" id="sec-configuracion">
  <div class="sec-title">⚙️ Configuración — Pantalla del mapa</div>

  <div class="form-card">
    <h3>🖼️ Fondos del mundo</h3>
    <p style="font-size:13px;color:var(--muted);line-height:1.6;margin-bottom:18px;">
      Elegí un fondo y marcá los cursos donde querés aplicarlo.
    </p>
    <form method="POST" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="guardar_fondos_mapa">
      <input type="hidden" name="_sec" value="configuracion">

      <div class="field" style="margin-bottom:18px;">
        <label>Subir nuevo fondo</label>
        <input type="file" name="nuevo_fondo" accept="image/png,image/jpeg,image/webp">
        <div style="font-size:12px;color:var(--muted);margin-top:6px;">PNG, JPG o WEBP. Recomendado: imagen horizontal 16:9, hasta 6 MB.</div>
      </div>

      <div class="field">
        <label>O elegir uno existente</label>
        <div class="bg-grid">
          <label class="bg-option" style="background:linear-gradient(135deg,#05050b,#101018);">
            <input type="radio" name="fondo_mapa" value="__none" checked>
            <span>Sin fondo</span>
          </label>
          <?php foreach ($fondosMapa as $bgPath => $bgLabel): ?>
          <label class="bg-option" style="background-image:url('../<?= htmlspecialchars($bgPath, ENT_QUOTES) ?>')">
            <input type="radio" name="fondo_mapa" value="<?= htmlspecialchars($bgPath) ?>">
            <span><?= htmlspecialchars($bgLabel) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:18px 0 10px;">
        <div>
          <h3 style="margin:0 0 4px;">Cursos</h3>
          <div style="font-size:12px;color:var(--muted);">Marcá uno o varios cursos para aplicar el fondo elegido.</div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <button type="button" class="btn secondary" onclick="document.querySelectorAll('#bg-course-list input[type=checkbox]').forEach(c=>c.checked=true)" style="padding:7px 12px;font-size:12px;">☑ Todos</button>
          <button type="button" class="btn secondary" onclick="document.querySelectorAll('#bg-course-list input[type=checkbox]').forEach(c=>c.checked=false)" style="padding:7px 12px;font-size:12px;">☐ Ninguno</button>
        </div>
      </div>

      <div class="table-wrap" id="bg-course-list">
        <table>
          <thead><tr><th style="width:44px;"></th><th>Curso</th><th>Fondo actual</th><th>Alumnos</th></tr></thead>
          <tbody>
            <?php foreach ($cursos as $c): ?>
            <?php
              $fondoNormalizado = normalizeMapBackground($c['fondo_mapa'] ?? null);
              if ($fondoNormalizado === '__none') {
                  $fondoActual = 'Sin fondo';
                  $fondoBadge = 'off';
              } elseif ($fondoNormalizado) {
                  $fondoActual = basename($fondoNormalizado);
                  $fondoBadge = 'curso';
              } else {
                  $fondoActual = 'Predeterminado';
                  $fondoBadge = 'off';
              }
            ?>
            <tr>
              <td><input type="checkbox" name="curso_ids[]" value="<?= $c['id'] ?>" style="width:18px;height:18px;accent-color:var(--green);"></td>
              <td><strong><?= htmlspecialchars($c['nombre']) ?></strong></td>
              <td><span class="badge <?= $fondoBadge ?>"><?= htmlspecialchars($fondoActual) ?></span></td>
              <td><?= (int)$c['total_alumnos'] ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap;">
        <button class="btn primary" type="submit">💾 Guardar configuración</button>
      </div>
    </form>
  </div>

  <?php if (admin_es_administrador()): $gapiClave = gapi_clave($pdo); ?>
  <div class="form-card">
    <h3>🔗 Conexión con GAPI</h3>
    <p style="font-size:13px;color:var(--muted);line-height:1.6;margin-bottom:18px;">
      Con estos datos GAPI trae los puntajes de las lecciones. Copialos en GAPI → Sistema → Datos del sistema.
    </p>
    <?php if ($gapiClave !== ''): ?>
    <div class="field" style="margin-bottom:14px;">
      <label>Dirección</label>
      <input type="text" readonly onclick="this.select()" value="<?= htmlspecialchars(SITE_URL . '/api/gapi.php') ?>">
    </div>
    <div class="field" style="margin-bottom:14px;">
      <label>Clave</label>
      <input type="text" readonly onclick="this.select()" value="<?= htmlspecialchars($gapiClave) ?>">
    </div>
    <?php endif; ?>
    <form method="POST"<?= $gapiClave !== '' ? ' onsubmit="return confirm(\'¿Crear una clave nueva? GAPI deja de traer puntajes hasta que pegues la nueva allí.\')"' : '' ?>>
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="generar_clave_gapi">
      <input type="hidden" name="_sec" value="configuracion">
      <button class="btn <?= $gapiClave !== '' ? 'secondary' : 'primary' ?>" type="submit"><?= $gapiClave !== '' ? 'Crear una clave nueva' : 'Crear clave' ?></button>
    </form>
  </div>
  <?php endif; ?>

</div>
