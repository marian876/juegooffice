<?php
declare(strict_types=1);

/**
 * Genera una lección HTML de corrección de Excel a partir de:
 * - archivo inicial del ejercicio
 * - archivo modelo/solución
 *
 * Uso:
 * php tools/generar_leccion_excel.php \
 *   --titulo="Formato de tabla" \
 *   --original=/ruta/ejercicio.xlsx \
 *   --modelo=/ruta/solucion.xlsx \
 *   --salida=lecciones/formato_tabla_correccion.html
 */

function usage(): never
{
    fwrite(STDERR, "Uso: php tools/generar_leccion_excel.php --titulo=\"Título\" --original=ejercicio.xlsx --modelo=solucion.xlsx [--salida=lecciones/leccion.html] [--xp=200]\n");
    exit(1);
}

function arg_value(array $args, string $name, ?string $default = null): ?string
{
    $prefix = '--' . $name . '=';
    foreach ($args as $arg) {
        if (str_starts_with($arg, $prefix)) {
            return substr($arg, strlen($prefix));
        }
    }
    return $default;
}

function slugify(string $text): string
{
    $text = strtr($text, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ñ' => 'n',
    ]);
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9]+/', '_', $text) ?? $text;
    return trim($text, '_') ?: 'correccion_excel';
}

function xml_from_zip(ZipArchive $zip, string $path): ?SimpleXMLElement
{
    $raw = $zip->getFromName($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($raw);
    return $xml instanceof SimpleXMLElement ? $xml : null;
}

function rel_targets(ZipArchive $zip, string $path): array
{
    $rels = xml_from_zip($zip, $path);
    if ($rels === null) {
        return [];
    }
    $out = [];
    foreach ($rels->Relationship as $rel) {
        $attrs = $rel->attributes();
        $id = (string)($attrs['Id'] ?? '');
        $target = (string)($attrs['Target'] ?? '');
        if ($id && $target) {
            $target = ltrim($target, '/');
            $out[$id] = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }
    }
    return $out;
}

function normalize_zip_path(string $baseDir, string $target): string
{
    $target = ltrim(str_replace('\\', '/', $target), '/');
    $path = str_starts_with($target, 'xl/') ? $target : rtrim($baseDir, '/') . '/' . $target;
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

function rel_targets_from_base(ZipArchive $zip, string $relsPath, string $baseDir): array
{
    $rels = xml_from_zip($zip, $relsPath);
    if ($rels === null) {
        return [];
    }
    $out = [];
    foreach ($rels->Relationship as $rel) {
        $attrs = $rel->attributes();
        $id = (string)($attrs['Id'] ?? '');
        $target = (string)($attrs['Target'] ?? '');
        $type = (string)($attrs['Type'] ?? '');
        if ($id && $target) {
            $out[$id] = [
                'target' => normalize_zip_path($baseDir, $target),
                'type' => $type,
            ];
        }
    }
    return $out;
}

function canonical_xml_from_zip(ZipArchive $zip, string $path): string
{
    $raw = $zip->getFromName($path);
    if (!is_string($raw) || $raw === '') {
        return '';
    }
    $raw = preg_replace('/<\?xml[^>]*\?>/i', '', $raw) ?? $raw;
    $raw = preg_replace('/\s+/', ' ', trim($raw)) ?? trim($raw);
    return $raw;
}

function rels_path_for_part(string $partPath): string
{
    $dir = dirname($partPath);
    $base = basename($partPath);
    return ($dir === '.' ? '' : $dir . '/') . '_rels/' . $base . '.rels';
}

function sheet_charts(ZipArchive $zip, string $sheetPath, SimpleXMLElement $sheetXml): array
{
    $relsPath = rels_path_for_part($sheetPath);
    $rels = rel_targets_from_base($zip, $relsPath, dirname($sheetPath));
    if (!$rels) {
        return [];
    }
    $charts = [];
    foreach ($sheetXml->xpath('//*[local-name()="drawing"]') ?: [] as $drawing) {
        $relAttrs = $drawing->attributes('r', true);
        $rid = (string)($relAttrs['id'] ?? '');
        $drawingPath = $rels[$rid]['target'] ?? '';
        if (!$drawingPath) {
            continue;
        }
        $drawingXml = xml_from_zip($zip, $drawingPath);
        if ($drawingXml === null) {
            continue;
        }
        $drawingRels = rel_targets_from_base($zip, rels_path_for_part($drawingPath), dirname($drawingPath));
        foreach ($drawingXml->xpath('//*[local-name()="chart"]') ?: [] as $chartNode) {
            $chartRelAttrs = $chartNode->attributes('r', true);
            $chartRid = (string)($chartRelAttrs['id'] ?? '');
            $chartPath = $drawingRels[$chartRid]['target'] ?? '';
            if (!$chartPath) {
                continue;
            }
            $signature = canonical_xml_from_zip($zip, $chartPath);
            if ($signature !== '') {
                $charts[] = [
                    'path' => basename($chartPath),
                    'signature' => $signature,
                ];
            }
        }
    }
    return $charts;
}

function shared_strings(ZipArchive $zip): array
{
    $xml = xml_from_zip($zip, 'xl/sharedStrings.xml');
    if (!$xml) {
        return [];
    }
    $strings = [];
    foreach ($xml->si as $si) {
        $text = '';
        if (isset($si->t)) {
            $text = (string)$si->t;
        } else {
            foreach ($si->r as $run) {
                $text .= (string)$run->t;
            }
        }
        $strings[] = $text;
    }
    return $strings;
}

function color_value(?SimpleXMLElement $node): string
{
    if (!$node) {
        return '';
    }
    $attrs = $node->attributes();
    foreach (['rgb', 'indexed', 'theme', 'auto'] as $key) {
        if (isset($attrs[$key])) {
            return $key . ':' . strtoupper((string)$attrs[$key]);
        }
    }
    return '';
}

function styles(ZipArchive $zip): array
{
    $xml = xml_from_zip($zip, 'xl/styles.xml');
    if (!$xml) {
        return [];
    }
    $fonts = [];
    foreach (($xml->fonts->font ?? []) as $font) {
        $fonts[] = [
            'bold' => isset($font->b),
            'italic' => isset($font->i),
            'underline' => isset($font->u),
            'color' => color_value($font->color ?? null),
        ];
    }
    $fills = [];
    foreach (($xml->fills->fill ?? []) as $fill) {
        $pattern = $fill->patternFill ?? null;
        $fills[] = [
            'pattern' => $pattern ? (string)($pattern->attributes()['patternType'] ?? '') : '',
            'fg' => $pattern ? color_value($pattern->fgColor ?? null) : '',
        ];
    }
    $cellXfs = [];
    foreach (($xml->cellXfs->xf ?? []) as $xf) {
        $attrs = $xf->attributes();
        $alignment = $xf->alignment ?? null;
        $alignAttrs = $alignment ? $alignment->attributes() : null;
        $fontId = (int)($attrs['fontId'] ?? 0);
        $fillId = (int)($attrs['fillId'] ?? 0);
        $cellXfs[] = [
            'font' => $fonts[$fontId] ?? [],
            'fill' => $fills[$fillId] ?? [],
            'numFmtId' => (string)($attrs['numFmtId'] ?? ''),
            'horizontal' => $alignAttrs ? (string)($alignAttrs['horizontal'] ?? '') : '',
            'vertical' => $alignAttrs ? (string)($alignAttrs['vertical'] ?? '') : '',
            'wrapText' => $alignAttrs && isset($alignAttrs['wrapText']) && (string)$alignAttrs['wrapText'] === '1',
        ];
    }
    return $cellXfs;
}

function workbook_snapshot(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException("No se pudo abrir $path");
    }
    $workbook = xml_from_zip($zip, 'xl/workbook.xml');
    if ($workbook === null) {
        throw new RuntimeException("No se pudo leer xl/workbook.xml de $path");
    }
    $rels = rel_targets($zip, 'xl/_rels/workbook.xml.rels');
    $shared = shared_strings($zip);
    $styles = styles($zip);
    $sheets = [];
    foreach ($workbook->sheets->sheet as $sheet) {
        $attrs = $sheet->attributes();
        $relAttrs = $sheet->attributes('r', true);
        $name = (string)($attrs['name'] ?? 'Hoja');
        $rid = (string)($relAttrs['id'] ?? '');
        $target = $rels[$rid] ?? '';
        if (!$target) {
            continue;
        }
        $sheetXml = xml_from_zip($zip, $target);
        if ($sheetXml === null) {
            continue;
        }
        $cells = [];
        foreach ($sheetXml->sheetData->row as $row) {
            foreach ($row->c as $cell) {
                $cAttrs = $cell->attributes();
                $ref = (string)($cAttrs['r'] ?? '');
                if (!$ref) {
                    continue;
                }
                $type = (string)($cAttrs['t'] ?? '');
                $styleId = isset($cAttrs['s']) ? (int)$cAttrs['s'] : 0;
                $formula = isset($cell->f) ? trim((string)$cell->f) : '';
                $rawValue = isset($cell->v) ? (string)$cell->v : '';
                if ($type === 's' && $rawValue !== '') {
                    $value = $shared[(int)$rawValue] ?? $rawValue;
                } elseif ($type === 'inlineStr') {
                    $value = isset($cell->is->t) ? (string)$cell->is->t : '';
                } else {
                    $value = $rawValue;
                }
                $style = $styles[$styleId] ?? [];
                if ($formula === '' && $value === '' && !$style) {
                    continue;
                }
                $cells[$ref] = [
                    'v' => $value,
                    'f' => $formula,
                    't' => $type,
                    'style' => $style,
                ];
            }
        }
        $sheets[] = [
            'name' => $name,
            'cells' => $cells,
            'charts' => sheet_charts($zip, $target, $sheetXml),
        ];
    }
    $zip->close();
    return ['sheets' => $sheets];
}

function html_template(string $title, string $downloadHref, array $expected, int $xp): string
{
    $expectedJson = json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $titleHtml = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $downloadHtml = htmlspecialchars($downloadHref, ENT_QUOTES, 'UTF-8');

    return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Excel Quest - {$titleHtml}</title>
  <style>
    :root { --bg:#0f1117; --panel:#171b25; --card:rgba(255,255,255,.06); --border:rgba(255,255,255,.13); --green:#2ecc71; --excel:#217346; --blue:#4a9eff; --red:#e74c3c; --yellow:#f1c40f; --text:#e8eaf0; --muted:#98a2b3; }
    * { box-sizing:border-box; }
    body { margin:0; min-height:100vh; background:var(--bg); color:var(--text); font-family:Segoe UI,Tahoma,sans-serif; line-height:1.5; }
    header { position:sticky; top:0; z-index:10; display:flex; gap:14px; align-items:center; justify-content:space-between; padding:14px 22px; background:rgba(15,17,23,.96); border-bottom:1px solid var(--border); }
    .brand { display:flex; align-items:center; gap:10px; font-weight:900; color:var(--excel); }
    .stats { display:flex; gap:10px; flex-wrap:wrap; justify-content:flex-end; }
    .pill { border:1px solid var(--border); background:var(--card); border-radius:999px; padding:7px 12px; font-weight:800; font-size:13px; }
    main { width:min(980px,100%); margin:0 auto; padding:26px 18px 46px; }
    .grid { display:grid; grid-template-columns:1.1fr .9fr; gap:18px; align-items:start; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:20px; box-shadow:0 18px 40px rgba(0,0,0,.18); }
    h1,h2,h3,p { margin-top:0; }
    h1 { font-size:26px; margin-bottom:8px; }
    h2 { font-size:18px; margin-bottom:12px; }
    .muted { color:var(--muted); }
    .steps { display:grid; gap:10px; margin:16px 0; }
    .step { display:flex; gap:10px; align-items:flex-start; padding:12px; border:1px solid var(--border); border-radius:10px; background:rgba(255,255,255,.035); }
    .step b { color:var(--yellow); }
    .btn { appearance:none; border:0; border-radius:8px; padding:13px 16px; background:var(--excel); color:#fff; font-weight:900; cursor:pointer; text-decoration:none; display:inline-flex; justify-content:center; align-items:center; gap:8px; min-height:46px; }
    .btn:hover { filter:brightness(1.12); }
    .btn.secondary { background:var(--blue); }
    .btn.ghost { background:rgba(255,255,255,.08); border:1px solid var(--border); }
    .btn:disabled { opacity:.55; cursor:not-allowed; filter:none; }
    .actions { display:flex; flex-wrap:wrap; gap:10px; margin-top:16px; }
    input[type=file] { width:100%; padding:14px; border:1.5px dashed var(--border); border-radius:10px; background:#101520; color:var(--text); }
    .score { font-size:44px; font-weight:1000; color:var(--yellow); margin:8px 0 2px; }
    .bar { height:14px; border-radius:999px; background:rgba(255,255,255,.1); overflow:hidden; margin:14px 0; }
    .fill { height:100%; width:0%; background:linear-gradient(90deg,var(--excel),var(--green)); transition:width .5s ease; }
    .result { display:none; }
    .result.show { display:block; }
    .issues { margin-top:16px; display:grid; gap:8px; max-height:320px; overflow:auto; }
    .issue { border:1px solid var(--border); border-left:4px solid var(--red); border-radius:8px; padding:10px 12px; background:rgba(231,76,60,.08); font-size:13px; }
    .ok { border-left-color:var(--green); background:rgba(46,204,113,.08); }
    .small { font-size:13px; }
    @media (max-width:780px) { header { align-items:flex-start; flex-direction:column; } .grid { grid-template-columns:1fr; } .score { font-size:36px; } }
  </style>
</head>
<body>
  <header>
    <div class="brand"><span>📗</span><span>{$titleHtml}</span></div>
    <div class="stats">
      <div class="pill">👤 <span id="student-name">Alumno</span></div>
      <div class="pill">⭐ <span id="points">0</span> / {$xp}</div>
    </div>
  </header>

  <main>
    <div class="grid">
      <section class="card">
        <h1>Corrección de documento Excel</h1>
        <p class="muted">Descargá el archivo inicial, resolvelo en Excel y subí tu versión terminada para corregirla automáticamente.</p>
        <div class="steps">
          <div class="step"><b>1</b><span>Descargá el ejercicio y trabajá sobre ese archivo.</span></div>
          <div class="step"><b>2</b><span>Guardá tu respuesta como archivo <strong>.xlsx</strong>.</span></div>
          <div class="step"><b>3</b><span>Subilo acá y presioná <strong>Corregir archivo</strong>.</span></div>
        </div>
        <div class="actions">
          <a class="btn secondary" href="{$downloadHtml}" download>Descargar ejercicio</a>
          <button class="btn ghost" type="button" onclick="location.reload()">Reiniciar</button>
        </div>
      </section>

      <section class="card">
        <h2>Subir respuesta</h2>
        <input id="student-file" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
        <div class="actions">
          <button id="check-btn" class="btn" type="button" onclick="checkWorkbook()">Corregir archivo</button>
        </div>
        <p id="status" class="muted small" style="margin-top:12px;">Esperando archivo del alumno.</p>
      </section>
    </div>

    <section id="report" class="card result" style="margin-top:18px;">
      <h2 id="report-title">Resultado</h2>
      <div class="score"><span id="score-value">0</span> / {$xp}</div>
      <div class="bar"><div id="score-fill" class="fill"></div></div>
      <p id="summary" class="muted"></p>
      <div id="issues" class="issues"></div>
      <div class="actions">
        <button class="btn secondary" type="button" onclick="showCompletion()">Guardar progreso</button>
        <button class="btn ghost" type="button" onclick="window.volverAlMapa ? window.volverAlMapa() : history.back()">Volver al mapa</button>
      </div>
    </section>
  </main>

  <script>
    const EXPECTED = {$expectedJson};
    const XP_MAX = {$xp};
    const state = { name: window.EQ_ALUMNO_NOMBRE || 'Alumno', points: 0, pts: 0, total: 0 };
    window.state = state;
    document.getElementById('student-name').textContent = state.name;

    function setStatus(text) { document.getElementById('status').textContent = text; }
    function xmlText(node) { return node ? node.textContent || '' : ''; }
    function attrs(node) {
      const out = {};
      if (!node || !node.attributes) return out;
      for (const a of node.attributes) out[a.name] = a.value;
      return out;
    }
    function colRow(ref) {
      const m = String(ref).match(/^([A-Z]+)(\\d+)$/i);
      return m ? [m[1].toUpperCase(), parseInt(m[2], 10)] : ['', 0];
    }
    function escapeHtml(text) {
      return String(text).replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[ch]));
    }
    function normalizeValue(value) {
      const s = String(value ?? '').trim();
      if (s === '') return '';
      const n = Number(s.replace(',', '.'));
      if (Number.isFinite(n) && /^-?\\d+(?:[.,]\\d+)?$/.test(s)) return String(Math.round(n * 1000000) / 1000000);
      return s.toLowerCase().normalize('NFD').replace(/[\\u0300-\\u036f]/g, '');
    }
    function normalizeFormula(value) {
      return String(value || '').replace(/^=/, '').replace(/\\s+/g, '').toUpperCase();
    }
    function styleSignature(style) {
      if (!style) return '';
      const font = style.font || {};
      const fill = style.fill || {};
      const fontColor = font.color && !['theme:1', 'indexed:64', 'auto:1'].includes(font.color) ? font.color : '';
      const fillPattern = fill.pattern && !['none', 'gray125'].includes(fill.pattern) ? fill.pattern : '';
      const fillColor = fill.fg && !['indexed:64', 'auto:1'].includes(fill.fg) ? fill.fg : '';
      const numFmt = style.numFmtId && !['0', 'General'].includes(String(style.numFmtId)) ? style.numFmtId : '';
      return [
        font.bold ? 'b' : '',
        font.italic ? 'i' : '',
        font.underline ? 'u' : '',
        fontColor,
        fillPattern,
        fillColor,
        style.horizontal || '',
        style.vertical || '',
        style.wrapText ? 'wrap' : '',
        numFmt
      ].filter(Boolean).join('|');
    }

    async function inflateRaw(bytes) {
      if (typeof DecompressionStream !== 'function') throw new Error('Tu navegador no soporta DecompressionStream. Usá Chrome o Edge actualizado.');
      const stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
      return new Uint8Array(await new Response(stream).arrayBuffer());
    }
    function u16(b, o) { return b[o] | (b[o + 1] << 8); }
    function u32(b, o) { return (b[o] | (b[o + 1] << 8) | (b[o + 2] << 16) | (b[o + 3] << 24)) >>> 0; }
    async function unzipXlsx(file) {
      const bytes = new Uint8Array(await file.arrayBuffer());
      let eocd = -1;
      for (let i = bytes.length - 22; i >= 0; i--) {
        if (u32(bytes, i) === 0x06054b50) { eocd = i; break; }
      }
      if (eocd < 0) throw new Error('No se encontró el índice ZIP del archivo.');
      const entries = u16(bytes, eocd + 10);
      let ptr = u32(bytes, eocd + 16);
      const files = {};
      const decoder = new TextDecoder();
      for (let i = 0; i < entries; i++) {
        if (u32(bytes, ptr) !== 0x02014b50) break;
        const method = u16(bytes, ptr + 10);
        const compSize = u32(bytes, ptr + 20);
        const nameLen = u16(bytes, ptr + 28);
        const extraLen = u16(bytes, ptr + 30);
        const commentLen = u16(bytes, ptr + 32);
        const localOffset = u32(bytes, ptr + 42);
        const name = decoder.decode(bytes.slice(ptr + 46, ptr + 46 + nameLen));
        const localNameLen = u16(bytes, localOffset + 26);
        const localExtraLen = u16(bytes, localOffset + 28);
        const dataStart = localOffset + 30 + localNameLen + localExtraLen;
        const compressed = bytes.slice(dataStart, dataStart + compSize);
        files[name] = method === 0 ? compressed : await inflateRaw(compressed);
        ptr += 46 + nameLen + extraLen + commentLen;
      }
      return files;
    }
	    function parseXml(files, path) {
	      const bytes = files[path];
	      if (!bytes) return null;
	      return new DOMParser().parseFromString(new TextDecoder().decode(bytes), 'application/xml');
	    }
	    function normalizeZipPath(baseDir, target) {
	      target = String(target || '').replace(/\\/g, '/').replace(/^\\//, '');
	      const path = target.startsWith('xl/') ? target : String(baseDir || '').replace(/\\/$/, '') + '/' + target;
	      const parts = [];
	      path.split('/').forEach(part => {
	        if (!part || part === '.') return;
	        if (part === '..') parts.pop();
	        else parts.push(part);
	      });
	      return parts.join('/');
	    }
	    function relsPathForPart(partPath) {
	      const idx = partPath.lastIndexOf('/');
	      const dir = idx >= 0 ? partPath.slice(0, idx) : '';
	      const base = idx >= 0 ? partPath.slice(idx + 1) : partPath;
	      return (dir ? dir + '/' : '') + '_rels/' + base + '.rels';
	    }
	    function canonicalXml(files, path) {
	      const bytes = files[path];
	      if (!bytes) return '';
	      return new TextDecoder().decode(bytes).replace(/<\\?xml[^>]*\\?>/gi, '').trim().replace(/\\s+/g, ' ');
	    }
	    function byLocalName(root, localName) {
	      return [...root.getElementsByTagName('*')].filter(node => node.localName === localName);
	    }
	    function relTargets(files, path) {
	      const xml = parseXml(files, path);
	      const out = {};
	      if (!xml) return out;
      xml.querySelectorAll('Relationship').forEach(rel => {
        const id = rel.getAttribute('Id');
        let target = rel.getAttribute('Target') || '';
        if (id && target) {
          target = target.replace(/^\\//, '');
          out[id] = target.startsWith('xl/') ? target : 'xl/' + target;
        }
	      });
	      return out;
	    }
	    function relTargetsFromBase(files, path, baseDir) {
	      const xml = parseXml(files, path);
	      const out = {};
	      if (!xml) return out;
	      xml.querySelectorAll('Relationship').forEach(rel => {
	        const id = rel.getAttribute('Id');
	        const target = rel.getAttribute('Target') || '';
	        if (id && target) out[id] = normalizeZipPath(baseDir, target);
	      });
	      return out;
	    }
    function parseSharedStrings(files) {
      const xml = parseXml(files, 'xl/sharedStrings.xml');
      if (!xml) return [];
      return [...xml.querySelectorAll('si')].map(si => [...si.querySelectorAll('t')].map(t => t.textContent || '').join(''));
    }
    function parseStyles(files) {
      const xml = parseXml(files, 'xl/styles.xml');
      if (!xml) return [];
      const color = node => {
        if (!node) return '';
        for (const key of ['rgb','indexed','theme','auto']) {
          const value = node.getAttribute(key);
          if (value !== null) return key + ':' + String(value).toUpperCase();
        }
        return '';
      };
      const fonts = [...xml.querySelectorAll('fonts > font')].map(font => ({
        bold: !!font.querySelector('b'),
        italic: !!font.querySelector('i'),
        underline: !!font.querySelector('u'),
        color: color(font.querySelector('color'))
      }));
      const fills = [...xml.querySelectorAll('fills > fill')].map(fill => {
        const p = fill.querySelector('patternFill');
        return { pattern: p ? p.getAttribute('patternType') || '' : '', fg: p ? color(p.querySelector('fgColor')) : '' };
      });
      return [...xml.querySelectorAll('cellXfs > xf')].map(xf => {
        const align = xf.querySelector('alignment');
        return {
          font: fonts[parseInt(xf.getAttribute('fontId') || '0', 10)] || {},
          fill: fills[parseInt(xf.getAttribute('fillId') || '0', 10)] || {},
          numFmtId: xf.getAttribute('numFmtId') || '',
          horizontal: align ? align.getAttribute('horizontal') || '' : '',
          vertical: align ? align.getAttribute('vertical') || '' : '',
          wrapText: align ? align.getAttribute('wrapText') === '1' : false
        };
	      });
	    }
	    function sheetCharts(files, sheetPath, sheetXml) {
	      const rels = relTargetsFromBase(files, relsPathForPart(sheetPath), sheetPath.split('/').slice(0, -1).join('/'));
	      const charts = [];
	      byLocalName(sheetXml, 'drawing').forEach(drawing => {
	        const rid = drawing.getAttribute('r:id') || drawing.getAttribute('id') || '';
	        const drawingPath = rels[rid];
	        if (!drawingPath) return;
	        const drawingXml = parseXml(files, drawingPath);
	        if (!drawingXml) return;
	        const drawingRels = relTargetsFromBase(files, relsPathForPart(drawingPath), drawingPath.split('/').slice(0, -1).join('/'));
	        byLocalName(drawingXml, 'chart').forEach(chart => {
	          const chartRid = chart.getAttribute('r:id') || chart.getAttribute('id') || '';
	          const chartPath = drawingRels[chartRid];
	          const signature = chartPath ? canonicalXml(files, chartPath) : '';
	          if (signature) charts.push({ path: chartPath.split('/').pop(), signature });
	        });
	      });
	      return charts;
	    }
	    async function workbookSnapshot(file) {
      const files = await unzipXlsx(file);
      const workbook = parseXml(files, 'xl/workbook.xml');
      if (!workbook) throw new Error('No se pudo leer xl/workbook.xml.');
      const rels = relTargets(files, 'xl/_rels/workbook.xml.rels');
      const shared = parseSharedStrings(files);
      const styles = parseStyles(files);
      const sheets = [];
      for (const sheet of workbook.querySelectorAll('sheets > sheet')) {
        const name = sheet.getAttribute('name') || 'Hoja';
        const rid = sheet.getAttribute('r:id') || sheet.getAttribute('id');
        const target = rels[rid];
        if (!target) continue;
        const xml = parseXml(files, target);
        if (!xml) continue;
        const cells = {};
        xml.querySelectorAll('sheetData c').forEach(cell => {
          const ref = cell.getAttribute('r');
          if (!ref) return;
          const type = cell.getAttribute('t') || '';
          const styleId = parseInt(cell.getAttribute('s') || '0', 10);
          const formula = xmlText(cell.querySelector('f')).trim();
          const raw = xmlText(cell.querySelector('v'));
          let value = raw;
          if (type === 's' && raw !== '') value = shared[parseInt(raw, 10)] ?? raw;
          if (type === 'inlineStr') value = xmlText(cell.querySelector('is t'));
          cells[ref] = { v: value, f: formula, t: type, style: styles[styleId] || {} };
        });
	        sheets.push({ name, cells, charts: sheetCharts(files, target, xml) });
	      }
	      return { sheets };
	    }
    function compareWorkbooks(actual, expected) {
      let totalChecks = 0;
      let okChecks = 0;
      const issues = [];
      const actualBySheet = new Map(actual.sheets.map(s => [s.name, s]));
      for (const expectedSheet of expected.sheets) {
        const actualSheet = actualBySheet.get(expectedSheet.name);
        totalChecks++;
        if (actualSheet) okChecks++;
        else {
          issues.push({ text: 'Falta la hoja "' + expectedSheet.name + '".' });
          continue;
        }
	        for (const [ref, expCell] of Object.entries(expectedSheet.cells)) {
          const actCell = actualSheet.cells[ref];
          const expectedHasFormula = String(expCell.f || '') !== '';
          totalChecks += expectedHasFormula ? 2 : 1;
          if (!actCell) {
            issues.push({ text: expectedSheet.name + '!' + ref + ': falta la celda esperada.' });
            continue;
          }
          if (expectedHasFormula) {
            if (normalizeFormula(actCell.f) === normalizeFormula(expCell.f)) okChecks++;
            else issues.push({ text: expectedSheet.name + '!' + ref + ': fórmula esperada =' + expCell.f + ', encontrada =' + (actCell.f || '(sin fórmula)') + '.' });
            if (normalizeValue(actCell.v) === normalizeValue(expCell.v)) okChecks++;
            else issues.push({ text: expectedSheet.name + '!' + ref + ': resultado esperado "' + expCell.v + '", encontrado "' + actCell.v + '".' });
          } else if (normalizeValue(actCell.v) === normalizeValue(expCell.v)) {
            okChecks++;
          } else {
            issues.push({ text: expectedSheet.name + '!' + ref + ': valor esperado "' + expCell.v + '", encontrado "' + actCell.v + '".' });
          }
          const expStyle = styleSignature(expCell.style);
          if (expStyle) {
            totalChecks++;
            if (styleSignature(actCell.style) === expStyle) okChecks++;
            else issues.push({ text: expectedSheet.name + '!' + ref + ': el formato no coincide con el modelo.' });
	          }
	        }
	        const expectedCharts = Array.isArray(expectedSheet.charts) ? expectedSheet.charts : [];
	        const actualCharts = Array.isArray(actualSheet.charts) ? actualSheet.charts : [];
	        totalChecks += Math.max(expectedCharts.length, actualCharts.length);
	        if (expectedCharts.length !== actualCharts.length) {
	          issues.push({ text: expectedSheet.name + ': cantidad de gráficos esperada ' + expectedCharts.length + ', encontrada ' + actualCharts.length + '.' });
	        }
	        expectedCharts.forEach((expChart, idx) => {
	          const actualChart = actualCharts[idx];
	          if (actualChart && actualChart.signature === expChart.signature) {
	            okChecks++;
	          } else {
	            issues.push({ text: expectedSheet.name + ': el gráfico ' + (idx + 1) + ' no coincide con el modelo.' });
	          }
	        });
	      }
      const ratio = totalChecks ? okChecks / totalChecks : 0;
      return { totalChecks, okChecks, issues, points: Math.round(ratio * XP_MAX) };
    }
    async function checkWorkbook() {
      const input = document.getElementById('student-file');
      const btn = document.getElementById('check-btn');
      const file = input.files && input.files[0];
      if (!file) { setStatus('Seleccioná un archivo .xlsx para corregir.'); return; }
      btn.disabled = true;
      setStatus('Leyendo y comparando el archivo...');
      try {
        const actual = await workbookSnapshot(file);
        const result = compareWorkbooks(actual, EXPECTED);
        state.points = result.points;
        state.pts = result.points;
        state.total = result.points;
        document.getElementById('points').textContent = result.points;
        document.getElementById('score-value').textContent = result.points;
        document.getElementById('score-fill').style.width = Math.min(100, Math.round((result.points / XP_MAX) * 100)) + '%';
        document.getElementById('report').classList.add('show');
        const pct = Math.round((result.points / XP_MAX) * 100);
        document.getElementById('report-title').textContent = pct >= 90 ? 'Trabajo aprobado' : 'Corrección terminada';
        document.getElementById('summary').textContent = result.okChecks + ' de ' + result.totalChecks + ' criterios correctos. Puntaje: ' + pct + '%.';
        const issues = document.getElementById('issues');
        if (result.issues.length) {
          issues.innerHTML = result.issues.slice(0, 80).map(item => '<div class="issue">' + escapeHtml(item.text) + '</div>').join('');
          if (result.issues.length > 80) issues.innerHTML += '<div class="issue">Hay ' + (result.issues.length - 80) + ' diferencias más.</div>';
        } else {
          issues.innerHTML = '<div class="issue ok">El archivo coincide con el modelo esperado.</div>';
        }
        setStatus('Corrección lista.');
        document.getElementById('report').scrollIntoView({ behavior:'smooth', block:'start' });
      } catch (err) {
        setStatus(err && err.message ? err.message : 'No se pudo corregir el archivo.');
      } finally {
        btn.disabled = false;
      }
    }
    function showCompletion() {
      document.getElementById('report').classList.add('show');
    }
  </script>
</body>
</html>
HTML;
}

function generar_leccion_excel(string $title, string $original, string $model, ?string $output = null, int $xp = 200): array
{
    if (!is_file($original) || !is_readable($original)) {
        throw new RuntimeException("No se puede leer el archivo original: $original");
    }
    if (!is_file($model) || !is_readable($model)) {
        throw new RuntimeException("No se puede leer el archivo modelo: $model");
    }
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('La extensión PHP zip es obligatoria para leer archivos .xlsx.');
    }

    $root = dirname(__DIR__);
    $slug = slugify($title);
    $resourcesDir = $root . '/lecciones/recursos';
    if (!is_dir($resourcesDir) && !mkdir($resourcesDir, 0755, true)) {
        throw new RuntimeException('No se pudo crear lecciones/recursos.');
    }

    $originalName = $slug . '_ejercicio.xlsx';
    $originalDest = $resourcesDir . '/' . $originalName;
    if (file_exists($originalDest)) {
        $i = 2;
        while (file_exists($resourcesDir . '/' . $slug . '_' . $i . '_ejercicio.xlsx')) {
            $i++;
        }
        $originalName = $slug . '_' . $i . '_ejercicio.xlsx';
        $originalDest = $resourcesDir . '/' . $originalName;
    }
    if (!copy($original, $originalDest)) {
        throw new RuntimeException('No se pudo copiar el archivo original a lecciones/recursos.');
    }

    $expected = workbook_snapshot($model);
    $output = $output ?: 'lecciones/' . $slug . '.html';
    $outputPath = str_starts_with($output, '/') ? $output : $root . '/' . $output;
    if (file_exists($outputPath)) {
        $dir = dirname($outputPath);
        $base = pathinfo($outputPath, PATHINFO_FILENAME);
        $ext = pathinfo($outputPath, PATHINFO_EXTENSION) ?: 'html';
        $i = 2;
        while (file_exists($dir . '/' . $base . '_' . $i . '.' . $ext)) {
            $i++;
        }
        $outputPath = $dir . '/' . $base . '_' . $i . '.' . $ext;
    }
    $html = html_template($title, 'recursos/' . $originalName, $expected, max(10, min(500, $xp)));
    if (!is_dir(dirname($outputPath)) && !mkdir(dirname($outputPath), 0755, true)) {
        throw new RuntimeException('No se pudo crear la carpeta de salida.');
    }
    if (file_put_contents($outputPath, $html, LOCK_EX) === false) {
        throw new RuntimeException('No se pudo escribir el HTML de la lección.');
    }

    return [
        'html_path' => $outputPath,
        'html_file' => basename($outputPath),
        'exercise_path' => $originalDest,
        'exercise_file' => $originalName,
    ];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $title = arg_value($argv, 'titulo');
    $original = arg_value($argv, 'original');
    $model = arg_value($argv, 'modelo');
    $xp = (int)(arg_value($argv, 'xp', '200') ?? '200');
    if (!$title || !$original || !$model) {
        usage();
    }
    $result = generar_leccion_excel(
        $title,
        $original,
        $model,
        arg_value($argv, 'salida', null),
        $xp
    );

    echo "Lección generada: " . $result['html_path'] . PHP_EOL;
    echo "Ejercicio copiado: " . $result['exercise_path'] . PHP_EOL;
}
