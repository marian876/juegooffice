<?php
// Vista: desbloqueo de alumnos bloqueados por capturas/copias.
?>
<div class="section <?= $activeSection === 'desbloqueos' ? 'active' : '' ?>" id="sec-desbloqueos">
  <div class="sec-title">🔓 Desbloqueos por capturas/copias</div>

  <div class="form-card">
    <h3>Alumnos bloqueados</h3>
    <?php if(empty($capturaBloqueados)): ?>
      <div class="msg ok">No hay alumnos bloqueados por intentos de captura o copia.</div>
    <?php else: ?>
    <div class="table-wrap"><table>
      <thead><tr>
        <th>Alumno</th><th>Curso</th><th>Fecha bloqueo</th><th>Motivo</th><th>Intentos</th><th>Acción</th>
      </tr></thead>
      <tbody>
      <?php foreach($capturaBloqueados as $b):
        $cntQ = $pdo->prepare("SELECT COUNT(*) FROM eq_captura_intentos WHERE alumno_id=?");
        $cntQ->execute([$b['id']]);
        $cnt = (int)$cntQ->fetchColumn();
      ?>
      <tr>
        <td>
          <span onclick="verDetalleAlumno(<?= $b['id'] ?>)" style="cursor:pointer;">
            <?= avatarEmoji($b, $avatares) ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars($b['nombre']) ?></strong>
          </span><br><span style="font-size:11px;color:var(--muted);"><?= htmlspecialchars($b['email'] ?? '') ?></span>
        </td>
        <td><span class="badge curso"><?= htmlspecialchars($b['curso_nombre'] ?? '—') ?></span></td>
        <td><?= $b['captura_bloqueado_fecha'] ? htmlspecialchars(date('d/m/Y H:i', strtotime($b['captura_bloqueado_fecha']))) : '—' ?></td>
        <td><code><?= htmlspecialchars($b['captura_bloqueado_motivo'] ?? 'Intento de captura/copia') ?></code></td>
        <td><a href="?sec=plagio&plagio_alumno=<?= urlencode($b['nombre']) ?>" style="color:var(--pink);font-weight:900;text-decoration:none;"><?= number_format($cnt) ?></a></td>
        <td>
          <form method="POST" onsubmit="return confirm('¿Desbloquear a <?= htmlspecialchars(addslashes($b['nombre']), ENT_QUOTES) ?>?')">
            <input type="hidden" name="accion" value="desbloquear_captura">
            <input type="hidden" name="id" value="<?= $b['id'] ?>">
            <input type="hidden" name="_sec" value="desbloqueos">
            <button class="btn primary" type="submit" title="Desbloquear alumno">🔓</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
</div>
