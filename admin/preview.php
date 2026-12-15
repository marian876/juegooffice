<?php
require_once __DIR__ . '/../api/config.php';

if (!isset($_SESSION['admin'])) {
  http_response_code(403);
  exit('Acceso denegado');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Vista previa</title>
<style>
body{margin:0;padding:0;background:#0d0d1a;}
#loading{position:fixed;inset:0;display:flex;flex-direction:column;
  align-items:center;justify-content:center;color:#8888aa;font-size:14px;gap:12px;}
.spinner{width:32px;height:32px;border:3px solid rgba(255,255,255,0.1);
  border-top-color:#00e676;border-radius:50%;animation:spin .7s linear infinite;}
#preview-frame{position:fixed;inset:0;width:100%;height:100%;border:0;background:#fff;}
@keyframes spin{to{transform:rotate(360deg);}}
</style>
</head>
<body>
<div id="loading">
  <div class="spinner"></div>
  <span>Esperando contenido...</span>
</div>
<iframe id="preview-frame" title="Vista previa de lección" sandbox="allow-scripts allow-forms"></iframe>
<script>
window.addEventListener('message', function(e) {
  if (e.origin !== window.location.origin) return;
  if (e.data && e.data.type === 'eq_preview' && e.data.html) {
    var frame = document.getElementById('preview-frame');
    var loading = document.getElementById('loading');
    if (!frame) return;
    frame.srcdoc = e.data.html;
    if (loading) loading.style.display = 'none';
  }
});
</script>
</body>
</html>
