<?php
// Vista: solicitudes de aprobación de alumnos.
?>
<div class="section <?= $activeSection === 'pendientes' ? 'active' : '' ?>" id="sec-pendientes">
  <div class="sec-title">⏳ Solicitudes de aprobación</div>
  <p style="font-size:12px;color:var(--muted);margin:-6px 0 14px;">
    Las cuentas del correo de la escuela se activan solas cuando el alumno confirma su correo.
    Si no le llega el mensaje, podés aprobarla desde acá.
  </p>
  <?php if(empty($pendientes)): ?>
  <div style="text-align:center;padding:48px;color:var(--muted);">
    <div style="font-size:48px;margin-bottom:12px;">✅</div>
    <div style="font-size:15px;font-weight:700;">No hay solicitudes</div>
  </div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Nombre</th><th>Correo</th><th>Curso</th><th>Registro</th><th>Estado</th><th>Acciones</th></tr></thead>
    <tbody>
    <?php foreach($pendientes as $p): ?>
    <tr>
      <td>
        <span onclick="verDetalleAlumno(<?= $p['id'] ?>)" style="cursor:pointer;">
          <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars($p['nombre']) ?></strong>
        </span>
      </td>
      <td style="font-size:12px;color:var(--muted)"><?= htmlspecialchars($p['email']) ?></td>
      <td><span class="badge curso"><?= htmlspecialchars($p['curso_nombre']??'Sin curso') ?></span></td>
      <td style="font-size:11px;color:var(--muted)"><?= date('d/m/Y H:i', strtotime($p['creado'])) ?></td>
      <td style="font-size:11px;">
        <?php if (!empty($p['correo_vencido'])): ?>
          <span style="color:var(--muted)" title="El enlace venció sin confirmarse">⌛ Enlace vencido</span>
        <?php elseif (!empty($p['espera_correo'])): ?>
          <span style="color:#40c4ff" title="Se le envió un enlace de confirmación">📧 Esperando que confirme el correo</span>
        <?php else: ?>
          <span style="color:#ffd740">👩‍🏫 Requiere tu aprobación</span>
        <?php endif; ?>
      </td>
      <td>
        <div class="actions">
          <form method="POST" style="display:inline">
            <input type="hidden" name="accion" value="aprobar_alumno">
            <input type="hidden" name="id" value="<?= $p['id'] ?>">
            <button class="btn primary" style="padding:6px 10px;font-size:14px;" title="Aprobar alumno">✅</button>
          </form>
          <form method="POST" style="display:inline" onsubmit="return confirm('¿Rechazar y eliminar esta solicitud?')">
            <input type="hidden" name="accion" value="rechazar_alumno">
            <input type="hidden" name="id" value="<?= $p['id'] ?>">
            <button class="btn danger" style="padding:6px 10px;font-size:14px;" title="Rechazar solicitud">❌</button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
