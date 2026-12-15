// Ciudad 3D de Excel Quest — el mapa de lecciones recorrido en primera persona.
// La ciudad tiene un edificio por módulo (tema). Adentro de cada edificio hay un
// centro de informática: cada unidad es una sala y cada lección una computadora.
// Los estados (bloqueada / disponible / completa) vienen calculados desde el
// servidor (api/mundo.php), con la misma lógica que el mapa clásico.
// Los compañeros del curso se ven en vivo gracias a api/presencia.php.
import * as THREE from 'three';
import { RoundedBoxGeometry } from 'three/addons/RoundedBoxGeometry.js';
import { mergeGeometries } from 'three/addons/BufferGeometryUtils.js';

const contenedor = document.getElementById('centro3d');
const datosEl = document.getElementById('centro3d-datos');
if (contenedor && datosEl && !contenedor.dataset.listo) {
  contenedor.dataset.listo = '1';
  try {
    iniciar(contenedor, JSON.parse(datosEl.textContent || '{}'));
  } catch (e) {
    console.error('[Ciudad 3D]', e);
    document.dispatchEvent(new CustomEvent('eq:sin3d'));
  }
}

function iniciar(raiz, datos) {
  // ── Constantes y paleta «de película animada» ────────────
  const PALETA = ['#4fc3f7', '#ffb74d', '#81c784', '#ba68c8', '#f06292', '#4db6ac', '#ffd54f', '#7986cb'];
  const C = {
    piso: '#f3dcc0', pasillo: '#5fb7b0', pared: '#fff4e3', zocalo: '#ffcf9e', techo: '#fffaf2',
    rack: '#2f3d5c', rackFrente: '#3c4d73', escritorio: '#fdfdfd', pata: '#ff8a5b', monitor: '#eef1f6',
    cielo: '#cfeaff', pasto: '#8fd16f', calle: '#8796ad', vereda: '#f4e6cf', piedra: '#efe2cc',
  };
  const ALTO_OJOS = 1.6, RADIO = 0.33, VEL = 3.2, VEL_CORRER = 5.6;
  // Interior de los edificios
  const ANCHO_PASILLO = 6, ANCHO_SALA = 12, LARGO_SALA = 13, Z_LOBBY_FIN = -1, ANCHO_INT = ANCHO_PASILLO / 2 + ANCHO_SALA;
  // Ciudad
  const AV = 4, VEREDA = 3.2, EDIF_W = 14, EDIF_D = 12, PASO_Z = 22, Z_PLAZA = 9, Z_CIUDAD_INI = 22, Z_EDIF0 = -12, Z_ARCO = -1;
  const esTactil = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  let calidad = 'alta';
  try { calidad = localStorage.getItem('eq_c3d_calidad') || (esTactil ? 'baja' : 'alta'); } catch (e) { /* alta */ }

  const temas = Array.isArray(datos.temas) ? datos.temas : [];
  const CLAVE = 'eq_ciudad_estado';
  const tmpV = new THREE.Vector3();

  // ── Renderer y cámara (compartidos por todas las zonas) ──
  const renderer = new THREE.WebGLRenderer({ antialias: true, powerPreference: 'high-performance' });
  renderer.setPixelRatio(calidad === 'baja' ? 1 : Math.min(window.devicePixelRatio || 1, 1.5));
  renderer.outputColorSpace = THREE.SRGBColorSpace;
  renderer.toneMapping = THREE.ACESFilmicToneMapping;
  renderer.toneMappingExposure = 1.08;
  renderer.shadowMap.enabled = calidad !== 'baja';
  renderer.shadowMap.type = THREE.PCFShadowMap;
  renderer.domElement.className = 'c3d-canvas';
  renderer.domElement.setAttribute('aria-label', 'Ciudad de la informática en 3D');
  raiz.appendChild(renderer.domElement);
  const cargando = document.getElementById('c3d-cargando');
  if (cargando) cargando.remove();
  const camara = new THREE.PerspectiveCamera(70, 1, 0.05, 260);
  camara.rotation.order = 'YXZ';

  // ── Utilidades de geometría, materiales y texturas ───────
  const cacheGeo = new Map();
  const cacheMat = new Map();
  function geoCaja(w, h, d, r) {
    const k = [w, h, d, r].join('|');
    // Bordes redondeados livianos: 2 segmentos en piezas grandes, 1 en chicas, caja simple si el radio es mínimo.
    if (!cacheGeo.has(k)) cacheGeo.set(k, r >= 0.03 ? new RoundedBoxGeometry(w, h, d, r >= 0.1 ? 2 : 1, r) : new THREE.BoxGeometry(w, h, d));
    return cacheGeo.get(k);
  }
  function mat(color, opts = {}) {
    const k = color + JSON.stringify(opts);
    if (!cacheMat.has(k)) cacheMat.set(k, new THREE.MeshStandardMaterial(Object.assign({ color, roughness: 0.55, metalness: 0.05 }, opts)));
    return cacheMat.get(k);
  }
  // B: zona que se está construyendo (escena, colisiones y luces de servidores)
  let B = null;
  function caja(w, h, d, r, color, x, y, z, padre, opts) {
    const m = new THREE.Mesh(geoCaja(w, h, d, r), typeof color === 'string' ? mat(color, opts) : color);
    m.position.set(x, y, z);
    m.castShadow = true;
    m.receiveShadow = true;
    (padre || B.escena).add(m);
    return m;
  }
  function esfera(r, color, x, y, z, padre, opts, seg = 14) {
    const m = new THREE.Mesh(new THREE.SphereGeometry(r, seg, Math.round(seg * 0.7)), typeof color === 'string' ? mat(color, opts) : color);
    m.position.set(x, y, z); m.castShadow = true; m.receiveShadow = true;
    (padre || B.escena).add(m);
    return m;
  }
  function cilindro(r1, r2, h, color, x, y, z, padre, opts, seg = 16) {
    const m = new THREE.Mesh(new THREE.CylinderGeometry(r1, r2, h, seg), typeof color === 'string' ? mat(color, opts) : color);
    m.position.set(x, y, z); m.castShadow = true; m.receiveShadow = true;
    (padre || B.escena).add(m);
    return m;
  }
  function plano(w, d, material, x, y, z) {
    const m = new THREE.Mesh(new THREE.PlaneGeometry(w, d), material);
    m.rotation.x = -Math.PI / 2; m.position.set(x, y, z); m.receiveShadow = true;
    B.escena.add(m);
    return m;
  }
  function texturaCanvas(w, h, dibujar) {
    const cv = document.createElement('canvas');
    cv.width = w; cv.height = h;
    dibujar(cv.getContext('2d'), w, h);
    const t = new THREE.CanvasTexture(cv);
    t.colorSpace = THREE.SRGBColorSpace;
    t.anisotropy = 4;
    return t;
  }
  function redondeado(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y); ctx.arcTo(x + w, y, x + w, y + h, r); ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath();
  }
  function envolver(ctx, texto, anchoMax, maxLineas) {
    const palabras = String(texto).split(/\s+/);
    const lineas = [];
    let actual = '';
    palabras.forEach((p) => {
      const prueba = actual ? actual + ' ' + p : p;
      if (ctx.measureText(prueba).width > anchoMax && actual) { lineas.push(actual); actual = p; } else { actual = prueba; }
    });
    if (actual) lineas.push(actual);
    if (lineas.length > maxLineas) {
      // La última línea junta lo que sobra y se recorta letra por letra hasta que entre con «…»
      let ultima = lineas.slice(maxLineas - 1).join(' ');
      while (ultima.length > 1 && ctx.measureText(ultima + '…').width > anchoMax) ultima = ultima.slice(0, -1);
      lineas.length = maxLineas;
      lineas[maxLineas - 1] = ultima.trimEnd() + '…';
    }
    return lineas;
  }
  const FUENTE = '"Nunito","Segoe UI",system-ui,sans-serif';
  const EMOJI = '"Segoe UI Emoji","Apple Color Emoji","Noto Color Emoji",sans-serif';
  function colorValido(c, i) { return /^#[0-9a-f]{6}$/i.test(c || '') ? c : PALETA[i % PALETA.length]; }

  // Texturas compartidas
  const texPiso = texturaCanvas(256, 256, (ctx, w, h) => {
    ctx.fillStyle = C.piso; ctx.fillRect(0, 0, w, h);
    for (let i = 0; i < 4; i++) {
      ctx.fillStyle = i % 2 ? 'rgba(160,110,60,0.07)' : 'rgba(255,255,255,0.12)';
      ctx.fillRect(0, i * 64, w, 64);
      ctx.fillStyle = 'rgba(140,90,40,0.18)';
      ctx.fillRect(0, i * 64, w, 2);
      ctx.fillRect(((i * 97) % 200) + 20, i * 64, 2, 64);
    }
  });
  texPiso.wrapS = texPiso.wrapT = THREE.RepeatWrapping;
  const texVentanaCielo = texturaCanvas(512, 256, (ctx, w, h) => {
    const g = ctx.createLinearGradient(0, 0, 0, h);
    g.addColorStop(0, '#6ec6ff'); g.addColorStop(0.7, '#cfeaff'); g.addColorStop(1, '#fff3d6');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    ctx.fillStyle = 'rgba(255,255,255,0.9)';
    [[80, 70, 28], [120, 60, 36], [160, 74, 26], [330, 110, 30], [370, 96, 40], [410, 112, 28]].forEach(([x, y, r]) => { ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2); ctx.fill(); });
    ctx.fillStyle = '#9ccc65';
    ctx.beginPath(); ctx.ellipse(130, h + 30, 220, 80, 0, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = '#7cb342';
    ctx.beginPath(); ctx.ellipse(420, h + 40, 200, 90, 0, 0, Math.PI * 2); ctx.fill();
  });
  const texRack = texturaCanvas(128, 256, (ctx, w, h) => {
    ctx.fillStyle = C.rackFrente; ctx.fillRect(0, 0, w, h);
    for (let y = 10; y < h - 10; y += 22) {
      redondeado(ctx, 10, y, w - 20, 16, 4); ctx.fillStyle = '#26324c'; ctx.fill();
      ctx.fillStyle = 'rgba(255,255,255,0.08)';
      for (let x = 18; x < w - 40; x += 8) ctx.fillRect(x, y + 4, 4, 8);
    }
  });
  const texResplandor = texturaCanvas(128, 128, (ctx, w, h) => {
    const g = ctx.createRadialGradient(w / 2, h / 2, 0, w / 2, h / 2, w / 2);
    g.addColorStop(0, 'rgba(255,255,255,1)'); g.addColorStop(0.35, 'rgba(255,255,255,0.45)'); g.addColorStop(1, 'rgba(255,255,255,0)');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
  });
  const texSombra = texturaCanvas(64, 64, (ctx, w, h) => {
    const g = ctx.createRadialGradient(w / 2, h / 2, 0, w / 2, h / 2, w / 2);
    g.addColorStop(0, 'rgba(0,0,0,0.35)'); g.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
  });
  // Una ventana de edificio (la textura se repite por la fachada)
  function texVentanas(emisiva) {
    return texturaCanvas(128, 128, (ctx, w, h) => {
      ctx.fillStyle = emisiva ? '#000000' : '#ffffff'; ctx.fillRect(0, 0, w, h);
      redondeado(ctx, 22, 20, 84, 80, 16);
      ctx.fillStyle = emisiva ? '#ffffff' : '#d8f1ff'; ctx.fill();
      if (!emisiva) {
        ctx.fillStyle = 'rgba(255,255,255,0.8)';
        ctx.fillRect(30, 28, 18, 46);
        ctx.fillStyle = 'rgba(0,0,0,0.12)'; ctx.fillRect(22, 58, 84, 4); ctx.fillRect(62, 20, 4, 80);
      }
    });
  }
  const texFachada = texVentanas(false), texFachadaLuz = texVentanas(true);
  texFachada.wrapS = texFachada.wrapT = texFachadaLuz.wrapS = texFachadaLuz.wrapT = THREE.RepeatWrapping;
  const texCieloAbierto = texturaCanvas(64, 512, (ctx, w, h) => {
    const g = ctx.createLinearGradient(0, 0, 0, h);
    g.addColorStop(0, '#4aa8ff'); g.addColorStop(0.45, '#9fd6ff'); g.addColorStop(0.62, '#e3f4ff'); g.addColorStop(1, '#fff1d9');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
  });
  const texNube = texturaCanvas(256, 128, (ctx) => {
    ctx.fillStyle = '#ffffff';
    [[70, 80, 42], [120, 62, 52], [175, 78, 40], [100, 92, 36], [150, 94, 34]].forEach(([x, y, r]) => { ctx.beginPath(); ctx.arc(x, y, r, 0, Math.PI * 2); ctx.fill(); });
  });

  const matRack = mat(C.rack, { roughness: 0.45, metalness: 0.2 });
  const matFrente = new THREE.MeshStandardMaterial({ map: texRack, roughness: 0.5 });
  const matVentana = new THREE.MeshBasicMaterial({ map: texVentanaCielo, fog: false });
  const matLinea = new THREE.MeshBasicMaterial({ color: '#e0fffb' });
  const matLineaCalle = new THREE.MeshBasicMaterial({ color: '#fffbe9' });
  const matMarcador = new THREE.MeshStandardMaterial({ color: '#ffa726', emissive: '#ff9100', emissiveIntensity: 0.9, roughness: 0.3 });
  const matMarcadorOk = new THREE.MeshStandardMaterial({ color: '#69f0ae', emissive: '#00c853', emissiveIntensity: 0.7, roughness: 0.3 });
  const geoMarcador = new THREE.OctahedronGeometry(0.16, 0);
  const compartidosExtra = [matRack, matFrente, matVentana, matLinea, matLineaCalle];

  // ── Piezas reutilizables ─────────────────────────────────
  function solido(x1, z1, x2, z2, extra) {
    const s = Object.assign({ x1: Math.min(x1, x2), x2: Math.max(x1, x2), z1: Math.min(z1, z2), z2: Math.max(z1, z2), activo: true }, extra || {});
    B.solidos.push(s);
    return s;
  }
  function luces(escena, intensidadSol, alcance) {
    escena.add(new THREE.HemisphereLight('#e3f2ff', '#f4d2a8', 1.35));
    const sol = new THREE.DirectionalLight('#fff1d6', intensidadSol);
    sol.position.set(8, 18, 6);
    sol.castShadow = true;
    sol.shadow.mapSize.set(2048, 2048);
    Object.assign(sol.shadow.camera, { left: -alcance, right: alcance, top: alcance, bottom: -alcance, near: 1, far: 60 });
    sol.shadow.bias = -0.0006;
    sol.shadow.normalBias = 0.03;
    escena.add(sol, sol.target);
    return sol;
  }
  // Cartel con texto dibujado en canvas; se puede redibujar (contadores en vivo)
  function cartel(ancho, alto, dibujar, x, y, z, rotY, padre) {
    const cv = document.createElement('canvas');
    cv.width = Math.round(ancho * 220); cv.height = Math.round(alto * 220);
    const ctx = cv.getContext('2d');
    dibujar(ctx, cv.width, cv.height);
    const tex = new THREE.CanvasTexture(cv);
    tex.colorSpace = THREE.SRGBColorSpace; tex.anisotropy = 4;
    const g = new THREE.Group();
    caja(ancho + 0.16, alto + 0.16, 0.1, 0.06, '#ffffff', 0, 0, -0.06, g);
    const p = new THREE.Mesh(new THREE.PlaneGeometry(ancho, alto), new THREE.MeshBasicMaterial({ map: tex, toneMapped: false }));
    p.position.z = 0.002;
    g.add(p);
    g.position.set(x, y, z); g.rotation.y = rotY || 0;
    (padre || B.escena).add(g);
    g.redibujar = (fn) => { ctx.clearRect(0, 0, cv.width, cv.height); fn(ctx, cv.width, cv.height); tex.needsUpdate = true; };
    return g;
  }
  function ventana(x, z, rotY, ancho) {
    const g = new THREE.Group();
    g.add(new THREE.Mesh(new THREE.PlaneGeometry(ancho, 2.1), matVentana));
    caja(ancho + 0.2, 0.14, 0.14, 0.05, '#ffffff', 0, 1.1, 0.02, g);
    caja(ancho + 0.2, 0.14, 0.14, 0.05, '#ffffff', 0, -1.1, 0.02, g);
    caja(0.1, 2.1, 0.12, 0.04, '#ffffff', 0, 0, 0.02, g);
    g.position.set(x, 2.3, z); g.rotation.y = rotY;
    B.escena.add(g);
  }
  function planta(x, z, escala = 1) {
    const g = new THREE.Group();
    caja(0.6, 0.55, 0.6, 0.18, '#ff7043', 0, 0.28, 0, g);
    [[0, 0.95, 0, 0.42], [0.22, 1.25, 0.1, 0.32], [-0.2, 1.2, -0.12, 0.3], [0.05, 1.5, -0.05, 0.26]].forEach(([px, py, pz, r]) => esfera(r, '#66bb6a', px, py, pz, g, { roughness: 0.7 }));
    g.scale.setScalar(escala);
    g.position.set(x, 0, z);
    B.escena.add(g);
    solido(x - 0.4 * escala, z - 0.4 * escala, x + 0.4 * escala, z + 0.4 * escala);
  }
  function sillon(x, z, rotY, color) {
    const g = new THREE.Group();
    caja(2.0, 0.45, 0.9, 0.2, color, 0, 0.35, 0, g);
    caja(2.0, 0.7, 0.3, 0.15, color, 0, 0.75, -0.35, g);
    caja(0.3, 0.55, 0.9, 0.14, color, -0.95, 0.55, 0, g);
    caja(0.3, 0.55, 0.9, 0.14, color, 0.95, 0.55, 0, g);
    g.position.set(x, 0, z); g.rotation.y = rotY;
    B.escena.add(g);
    const horiz = Math.abs(Math.sin(rotY)) < 0.5;
    solido(x - (horiz ? 1.15 : 0.6), z - (horiz ? 0.6 : 1.15), x + (horiz ? 1.15 : 0.6), z + (horiz ? 0.6 : 1.15));
  }
  function rack(x, z, rotY) {
    const g = new THREE.Group();
    caja(0.95, 2.35, 1.0, 0.08, matRack, 0, 1.175, 0, g);
    const frente = new THREE.Mesh(new THREE.PlaneGeometry(0.8, 2.15), matFrente);
    frente.position.set(0, 1.2, 0.505); g.add(frente);
    caja(0.98, 0.08, 1.02, 0.03, '#ffb74d', 0, 2.37, 0, g, { emissive: '#ff9800', emissiveIntensity: 0.25 });
    g.position.set(x, 0, z); g.rotation.y = rotY;
    B.escena.add(g);
    g.updateMatrixWorld();
    for (let fila = 0; fila < 9; fila++) for (let col = 0; col < 2; col++) {
      B.posLeds.push(new THREE.Vector3(0.28 + col * 0.06, 0.32 + fila * 0.22, 0.52).applyMatrix4(g.matrixWorld));
    }
  }
  function arbol(x, z, escala = 1, color = '#6cc56a') {
    const g = new THREE.Group();
    cilindro(0.16, 0.22, 1.6, '#a1724e', 0, 0.8, 0, g, { roughness: 0.8 }, 10);
    esfera(1.05, color, 0, 2.3, 0, g, { roughness: 0.75 });
    esfera(0.75, color, 0.55, 2.0, 0.25, g, { roughness: 0.75 });
    esfera(0.7, color, -0.45, 2.75, -0.2, g, { roughness: 0.75 });
    g.scale.setScalar(escala);
    g.position.set(x, 0, z);
    B.escena.add(g);
    solido(x - 0.3 * escala, z - 0.3 * escala, x + 0.3 * escala, z + 0.3 * escala);
  }
  function farol(x, z) {
    const g = new THREE.Group();
    cilindro(0.07, 0.09, 3.4, '#5c6bc0', 0, 1.7, 0, g, {}, 10);
    caja(0.42, 0.18, 0.42, 0.06, '#5c6bc0', 0, 3.45, 0, g);
    esfera(0.2, '#fff8e1', 0, 3.25, 0, g, { emissive: '#ffe082', emissiveIntensity: 1.2 }, 12);
    g.position.set(x, 0, z);
    B.escena.add(g);
    solido(x - 0.15, z - 0.15, x + 0.15, z + 0.15);
  }
  function banco(x, z, rotY) {
    const g = new THREE.Group();
    caja(1.8, 0.12, 0.5, 0.05, '#ffb74d', 0, 0.48, 0, g);
    caja(1.8, 0.45, 0.1, 0.04, '#ffb74d', 0, 0.8, -0.22, g);
    caja(0.12, 0.45, 0.45, 0.04, '#5c6bc0', -0.75, 0.24, 0, g);
    caja(0.12, 0.45, 0.45, 0.04, '#5c6bc0', 0.75, 0.24, 0, g);
    g.position.set(x, 0, z); g.rotation.y = rotY;
    B.escena.add(g);
    const horiz = Math.abs(Math.sin(rotY)) < 0.5;
    solido(x - (horiz ? 1 : 0.35), z - (horiz ? 0.35 : 1), x + (horiz ? 1 : 0.35), z + (horiz ? 0.35 : 1));
  }

  // Puerta corrediza automática: marco (jambas + dintel), fondo que se ve al abrir
  // y dos hojas de vidrio que se corren hacia los costados. Local: +z mira hacia afuera.
  const texInteriorLuz = texturaCanvas(256, 256, (ctx, w, h) => {
    const g = ctx.createLinearGradient(0, 0, 0, h);
    g.addColorStop(0, '#fff3c4'); g.addColorStop(0.7, '#ffe0a3'); g.addColorStop(1, '#f3c98b');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    const r = ctx.createRadialGradient(w / 2, h * 0.35, 4, w / 2, h * 0.35, w * 0.6);
    r.addColorStop(0, 'rgba(255,255,255,0.9)'); r.addColorStop(1, 'rgba(255,255,255,0)');
    ctx.fillStyle = r; ctx.fillRect(0, 0, w, h);
    ctx.fillStyle = 'rgba(120,80,40,0.25)'; ctx.fillRect(0, h * 0.8, w, 3);
    ctx.fillStyle = '#66bb6a'; ctx.beginPath(); ctx.arc(w * 0.18, h * 0.66, 22, 0, Math.PI * 2); ctx.fill();
    ctx.fillStyle = '#ff7043'; ctx.fillRect(w * 0.13, h * 0.7, 26, 30);
  });
  function puertaCorrediza(g, colorMarco, colorVidrio, emisivo, fondoMat) {
    const ANCHO = 2.6, ALTO = 3.0;
    caja(0.45, ALTO + 0.6, 0.6, 0.12, colorMarco, -(ANCHO / 2 + 0.22), (ALTO + 0.6) / 2, 0.12, g);
    caja(0.45, ALTO + 0.6, 0.6, 0.12, colorMarco, ANCHO / 2 + 0.22, (ALTO + 0.6) / 2, 0.12, g);
    caja(ANCHO + 0.9, 0.6, 0.6, 0.12, colorMarco, 0, ALTO + 0.3, 0.12, g);
    const fondo = new THREE.Mesh(new THREE.PlaneGeometry(ANCHO, ALTO), fondoMat);
    fondo.position.set(0, ALTO / 2, 0.2);
    g.add(fondo);
    const matHoja = new THREE.MeshStandardMaterial({ color: colorVidrio, emissive: emisivo, emissiveIntensity: 0.35, transparent: true, opacity: 0.78, roughness: 0.1 });
    const hojas = [-1, 1].map((lado) => {
      const h = new THREE.Group();
      const vidrio = new THREE.Mesh(geoCaja(ANCHO / 2 - 0.02, ALTO - 0.05, 0.07, 0.02), matHoja);
      h.add(vidrio);
      const borde = new THREE.Mesh(geoCaja(0.07, ALTO - 0.05, 0.1, 0.02), mat('#ffffff'));
      borde.position.x = -lado * (ANCHO / 4 - 0.04);
      h.add(borde);
      h.position.set(lado * ANCHO / 4, ALTO / 2, 0.3);
      g.add(h);
      return h;
    });
    return { hojas, base: ANCHO / 4, recorrido: ANCHO / 2 - 0.1, abierto: 0 };
  }
  function moverPuerta(pc, objetivo, dt) {
    pc.abierto += (objetivo - pc.abierto) * Math.min(1, dt * 5);
    pc.hojas[0].position.x = -(pc.base + pc.abierto * pc.recorrido);
    pc.hojas[1].position.x = pc.base + pc.abierto * pc.recorrido;
  }

  // Fusiona lo que no se mueve (mismo material compartido) en pocas mallas: menos llamadas de dibujo.
  function fusionar(escena, animados) {
    const compartidos = new Set(cacheMat.values());
    compartidosExtra.forEach((m) => compartidos.add(m));
    const porMaterial = new Map();
    escena.updateMatrixWorld(true);
    escena.traverse((o) => {
      if (!o.isMesh || o.isInstancedMesh || !compartidos.has(o.material)) return;
      for (let p = o; p; p = p.parent) if (animados.has(p)) return;
      if (!porMaterial.has(o.material)) porMaterial.set(o.material, []);
      porMaterial.get(o.material).push(o);
    });
    porMaterial.forEach((mallas, material) => {
      if (mallas.length < 2) return;
      const geos = mallas.map((m) => {
        const g = m.geometry.clone();
        g.applyMatrix4(m.matrixWorld);
        Object.keys(g.attributes).forEach((a) => { if (!['position', 'normal', 'uv'].includes(a)) g.deleteAttribute(a); });
        return g;
      });
      [geos.filter((g) => g.index), geos.filter((g) => !g.index)].forEach((grupo) => {
        if (!grupo.length) return;
        const unida = mergeGeometries(grupo, false);
        grupo.forEach((g) => g.dispose());
        if (!unida) return;
        const malla = new THREE.Mesh(unida, material);
        malla.castShadow = true; malla.receiveShadow = true;
        escena.add(malla);
      });
      mallas.forEach((m) => m.removeFromParent());
    });
  }
  function crearLeds(posLeds) {
    if (!posLeds.length) return null;
    const leds = new THREE.InstancedMesh(new THREE.BoxGeometry(0.03, 0.03, 0.03), new THREE.MeshBasicMaterial({ toneMapped: false }), posLeds.length);
    const m4 = new THREE.Matrix4();
    posLeds.forEach((p, i) => { m4.makeTranslation(p.x, p.y, p.z); leds.setMatrixAt(i, m4); leds.setColorAt(i, COLORES_LED[i % COLORES_LED.length]); });
    leds.frustumCulled = false;
    B.escena.add(leds);
    return leds;
  }
  const COLORES_LED = ['#69f0ae', '#40c4ff', '#ffd740', '#69f0ae', '#69f0ae'].map((c) => new THREE.Color(c));
  const LED_APAGADO = new THREE.Color('#1b2436');

  // ═════════════════════════════════════════════════════════
  //  ZONA: interior de un edificio (centro de informática)
  // ═════════════════════════════════════════════════════════
  function dibujarPantalla(lec, ctx, w, h) {
    const est = lec.estado;
    const g = ctx.createLinearGradient(0, 0, w, h);
    if (est === 'completa') { g.addColorStop(0, '#2e7d32'); g.addColorStop(1, '#66bb6a'); }
    else if (est === 'disponible') { g.addColorStop(0, '#1565c0'); g.addColorStop(1, '#26c6da'); }
    else { g.addColorStop(0, '#37474f'); g.addColorStop(1, '#1c262b'); }
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.font = `${h * 0.25}px ${EMOJI}`;
    ctx.fillText(est === 'bloqueada' ? '🔒' : (lec.icono || '💻'), w / 2, h * 0.24);
    ctx.fillStyle = est === 'bloqueada' ? 'rgba(255,255,255,0.6)' : '#ffffff';
    ctx.font = `800 ${h * 0.11}px ${FUENTE}`;
    envolver(ctx, lec.titulo, w * 0.88, 2).forEach((l, i, arr) => ctx.fillText(l, w / 2, h * (arr.length === 1 ? 0.56 : 0.5 + i * 0.13)));
    ctx.font = `700 ${h * 0.085}px ${FUENTE}`;
    const pie = est === 'completa' ? '★'.repeat(lec.estrellas || 1) + '☆'.repeat(3 - (lec.estrellas || 1)) + '  ·  ' + lec.pts + ' pts'
      : est === 'disponible' ? '▶  ¡Te espera!  ·  ' + lec.xp + ' XP' : 'Bloqueada';
    redondeado(ctx, w * 0.12, h * 0.78, w * 0.76, h * 0.14, h * 0.07);
    ctx.fillStyle = 'rgba(0,0,0,0.25)'; ctx.fill();
    ctx.fillStyle = est === 'completa' ? '#fff59d' : '#ffffff';
    ctx.fillText(pie, w / 2, h * 0.855);
  }

  function crearCentro(tema) {
    const escena = new THREE.Scene();
    escena.background = new THREE.Color(C.cielo);
    escena.fog = new THREE.Fog(C.cielo, 22, 70);
    B = { escena, solidos: [], posLeds: [] };
    const sol = luces(escena, 1.9, 16);
    const puntos = [];
    const animados = new Set();
    const unidades = Array.isArray(tema.unidades) ? tema.unidades : [];
    const nSalas = Math.max(1, unidades.length);
    const filas = Math.ceil(nSalas / 2);
    const zFin = Z_LOBBY_FIN - filas * LARGO_SALA - 3;
    const zIni = 12;
    const largoTotal = zIni - zFin;
    const centroZ = (zIni + zFin) / 2;

    // Piso, techo y paredes
    const tp = texPiso.clone(); tp.needsUpdate = true; tp.repeat.set(ANCHO_INT / 2, largoTotal / 4);
    plano(ANCHO_INT * 2, largoTotal, new THREE.MeshStandardMaterial({ map: tp, roughness: 0.75 }), 0, 0, centroZ);
    plano(ANCHO_PASILLO - 1.2, zIni - zFin - 6, mat(C.pasillo, { roughness: 0.95 }), 0, 0.01, (Z_LOBBY_FIN + 2 + zFin) / 2 - 1);
    for (let z = Z_LOBBY_FIN; z > zFin + 2; z -= 2.4) plano(0.16, 1.1, matLinea, 0, 0.02, z);
    const techo = new THREE.Mesh(new THREE.PlaneGeometry(ANCHO_INT * 2, largoTotal), mat(C.techo, { side: THREE.DoubleSide, emissive: '#fff1dc', emissiveIntensity: 0.55 }));
    techo.rotation.x = Math.PI / 2; techo.position.set(0, 4.4, centroZ);
    escena.add(techo);
    for (let z = zIni - 3; z > zFin + 1; z -= 4) {
      for (const x of [-9, 0, 9]) caja(2.2, 0.08, 0.9, 0.04, '#ffffff', x, 4.36, z, null, { emissive: '#fff6e0', emissiveIntensity: 1.2 }).castShadow = false;
    }
    function pared(x1, z1, x2, z2, alto = 4.4) {
      const largo = Math.hypot(x2 - x1, z2 - z1);
      const m = caja(largo, alto, 0.3, 0, C.pared, (x1 + x2) / 2, alto / 2, (z1 + z2) / 2);
      m.rotation.y = -Math.atan2(z2 - z1, x2 - x1);
      caja(largo, 0.3, 0.36, 0, C.zocalo, (x1 + x2) / 2, 0.15, (z1 + z2) / 2).rotation.y = m.rotation.y;
      solido(x1 - 0.2, z1 - 0.2, x2 + 0.2, z2 + 0.2);
    }
    pared(-ANCHO_INT, zIni, ANCHO_INT, zIni);
    pared(-ANCHO_INT, zFin, ANCHO_INT, zFin);
    pared(-ANCHO_INT, zFin, -ANCHO_INT, zIni);
    pared(ANCHO_INT, zFin, ANCHO_INT, zIni);
    ventana(0, zFin + 0.17, 0, 5);
    ventana(-8, zIni - 0.17, Math.PI, 5);
    ventana(8, zIni - 0.17, Math.PI, 5);

    // Recepción
    cartel(6.4, 1.3, (ctx, w, h) => {
      const g = ctx.createLinearGradient(0, 0, w, 0);
      g.addColorStop(0, '#1e88e5'); g.addColorStop(1, '#00bfa5');
      ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
      ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.font = `900 ${h * 0.3}px ${FUENTE}`;
      ctx.fillText('Centro de Informática', w / 2, h * 0.36);
      ctx.font = `700 ${h * 0.2}px ${FUENTE}`;
      ctx.fillText(envolver(ctx, (tema.icono ? tema.icono + ' ' : '') + tema.titulo, w * 0.9, 1)[0], w / 2, h * 0.74);
    }, 0, 3.45, Z_LOBBY_FIN + 0.6, 0);
    caja(4.2, 1.05, 1.0, 0.25, '#ff8a5b', -7.5, 0.53, 6.5);
    caja(4.4, 0.08, 1.2, 0.04, '#ffffff', -7.5, 1.08, 6.5);
    solido(-9.8, 5.8, -5.2, 7.2);
    cartel(2.2, 0.55, (ctx, w, h) => {
      ctx.fillStyle = '#fff3e0'; ctx.fillRect(0, 0, w, h);
      ctx.fillStyle = '#e65100'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.font = `800 ${h * 0.42}px ${FUENTE}`; ctx.fillText('Recepción', w / 2, h / 2);
    }, -7.5, 2.4, 7.4, 0);
    // Holograma giratorio (hoja de cálculo)
    const holo = new THREE.Group();
    caja(1.3, 0.5, 1.3, 0.2, '#ffffff', 0, 0.25, 0, holo);
    caja(1.1, 0.12, 1.1, 0.05, '#80deea', 0, 0.56, 0, holo, { emissive: '#4dd0e1', emissiveIntensity: 0.8 });
    const cuboHolo = new THREE.Group();
    const matHolo = new THREE.MeshStandardMaterial({ color: '#69f0ae', emissive: '#00e676', emissiveIntensity: 0.7, transparent: true, opacity: 0.85, roughness: 0.3 });
    for (let i = 0; i < 3; i++) for (let j = 0; j < 3; j++) {
      const celda = new THREE.Mesh(geoCaja(0.26, 0.26, 0.05, 0.03), matHolo);
      celda.position.set((i - 1) * 0.3, (j - 1) * 0.3, 0);
      cuboHolo.add(celda);
    }
    cuboHolo.position.y = 1.55;
    holo.add(cuboHolo);
    const brilloHolo = new THREE.Sprite(new THREE.SpriteMaterial({ map: texResplandor, color: '#69f0ae', transparent: true, opacity: 0.55, depthWrite: false, blending: THREE.AdditiveBlending }));
    brilloHolo.scale.set(2.2, 2.2, 1); brilloHolo.position.y = 1.55; holo.add(brilloHolo);
    holo.position.set(7.5, 0, 6.5);
    escena.add(holo);
    animados.add(holo);
    solido(6.7, 5.7, 8.3, 7.3);
    planta(-14, 11, 1.2); planta(14, 11, 1.2); planta(-4, 0.2); planta(4, 0.2);
    sillon(12.8, 2.6, -Math.PI / 2, '#7e57c2');
    sillon(-12.8, 2.6, Math.PI / 2, '#26a69a');

    // Tablero de pendientes del edificio (en la recepción, mirando a quien entra)
    {
      const filas = [];
      unidades.forEach((u) => (u.lecciones || []).forEach((l) => {
        if (l.estado === 'disponible') filas.push({ icono: l.icono || '💻', titulo: l.titulo, detalle: 'Sala: ' + u.titulo, n: 0 });
      }));
      tableroPendientes(puntos, -3.9, 3.0, 0.65, 3.4, 2.3, '📋 Pendientes en este edificio', filas,
        '🎉 ¡Ya hiciste todo lo disponible acá! Volvé a la ciudad por la puerta verde.');
    }
    // Puerta de salida a la ciudad (pared de la recepción)
    const puerta = new THREE.Group();
    const corrediza = puertaCorrediza(puerta, '#66bb6a', '#b3e5fc', '#81d4fa', matVentana);
    corrediza.hojas.forEach((h) => animados.add(h));
    cartel(2.8, 0.6, (ctx, w, h) => {
      ctx.fillStyle = '#2e7d32'; ctx.fillRect(0, 0, w, h);
      ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.font = `900 ${h * 0.42}px ${FUENTE}`; ctx.fillText('🏙️ Salida a la ciudad', w / 2, h / 2);
    }, 0, 4.0, 0.45, 0, puerta);
    puerta.position.set(0, 0, zIni - 0.15); puerta.rotation.y = Math.PI;
    escena.add(puerta);
    const salida = {
      tipo: 'salida', titulo: 'Salida a la ciudad', estado: 'puerta',
      uso: new THREE.Vector3(0, 0, zIni - 1.6), frente: new THREE.Vector3(0, 0, -1), area: null, entrada: null, alcance: 2.0,
      accion: () => irA('ciudad', { desdeTema: tema.id }),
      // Se abre sola al acercarse; se sale cruzando el umbral
      corrediza, centro: new THREE.Vector2(0, zIni - 0.15),
      cruzando: (pos) => Math.abs(pos.x) < 1.15 && pos.z > zIni - 0.8,
    };
    puntos.push(salida);

    // Salas (unidades) y computadoras (lecciones)
    const salas = [];
    function computadora(lec, unidad, x, z, rotY, colorSala, area, entrada) {
      const g = new THREE.Group();
      caja(1.7, 0.08, 0.85, 0.04, C.escritorio, 0, 0.78, 0, g);
      caja(0.08, 0.74, 0.75, 0.03, C.pata, -0.78, 0.37, 0, g);
      caja(0.08, 0.74, 0.75, 0.03, C.pata, 0.78, 0.37, 0, g);
      caja(1.5, 0.3, 0.04, 0.02, C.pata, 0, 0.58, -0.36, g);
      caja(1.0, 0.7, 0.14, 0.07, C.monitor, 0, 1.3, -0.18, g, { roughness: 0.35 });
      caja(0.12, 0.3, 0.08, 0.03, C.monitor, 0, 0.95, -0.24, g);
      caja(0.42, 0.04, 0.26, 0.02, C.monitor, 0, 0.83, -0.22, g);
      const tex = texturaCanvas(512, 330, (ctx, w, h) => dibujarPantalla(lec, ctx, w, h));
      const pantalla = new THREE.Mesh(new THREE.PlaneGeometry(0.88, 0.57), new THREE.MeshBasicMaterial({ map: tex, toneMapped: false }));
      pantalla.position.set(0, 1.31, -0.105);
      g.add(pantalla);
      caja(0.62, 0.035, 0.2, 0.015, '#cfd8dc', 0, 0.84, 0.12, g);
      caja(0.08, 0.035, 0.12, 0.03, '#cfd8dc', 0.45, 0.84, 0.14, g);
      cilindro(0.05, 0.045, 0.11, colorSala, -0.62, 0.88, -0.05, g);
      const silla = new THREE.Group();
      caja(0.55, 0.1, 0.55, 0.05, colorSala, 0, 0.5, 0, silla);
      caja(0.55, 0.6, 0.1, 0.05, colorSala, 0, 0.85, -0.25, silla);
      cilindro(0.035, 0.035, 0.42, '#90a4ae', 0, 0.24, 0, silla);
      caja(0.5, 0.05, 0.5, 0.025, '#607d8b', 0, 0.03, 0, silla);
      silla.position.set(1.15, 0, 0.35); silla.rotation.y = -0.9;
      g.add(silla);
      let marcador = null, resplandor = null;
      if (lec.estado !== 'bloqueada') {
        marcador = new THREE.Mesh(geoMarcador, lec.estado === 'completa' ? matMarcadorOk : matMarcador);
        marcador.position.set(0, 2.05, -0.18);
        marcador.scale.setScalar(lec.estado === 'completa' ? 0.7 : 1);
        g.add(marcador);
        animados.add(marcador);
        resplandor = new THREE.Sprite(new THREE.SpriteMaterial({ map: texResplandor, color: lec.estado === 'completa' ? '#69f0ae' : '#4fc3f7', transparent: true, opacity: lec.estado === 'completa' ? 0.25 : 0.55, depthWrite: false, blending: THREE.AdditiveBlending }));
        resplandor.scale.set(1.8, 1.4, 1); resplandor.position.set(0, 1.31, -0.05);
        g.add(resplandor);
      } else {
        const led = new THREE.Mesh(new THREE.SphereGeometry(0.025, 10, 8), new THREE.MeshBasicMaterial({ color: '#ff5252' }));
        led.position.set(0.42, 1.0, -0.1); g.add(led);
      }
      g.position.set(x, 0, z); g.rotation.y = rotY;
      escena.add(g);
      const giro = Math.abs(Math.sin(rotY)) > 0.5;
      const mx = giro ? 0.48 : 0.9, mz = giro ? 0.9 : 0.48;
      solido(x - mx, z - mz, x + mx, z + mz);
      const frente = new THREE.Vector3(Math.sin(rotY), 0, Math.cos(rotY));
      puntos.push({
        tipo: 'pc', lec, unidad, titulo: lec.titulo, estado: lec.estado, grupo: g, marcador, resplandor,
        fase: Math.random() * 6, uso: new THREE.Vector3(x, 0, z).addScaledVector(frente, 1.05), frente, area, entrada, alcance: 1.6,
        accion: () => abrirLeccion(lec),
      });
    }

    unidades.forEach((u, i) => {
      const lado = i % 2 === 0 ? -1 : 1;
      const fila = Math.floor(i / 2);
      const zA = Z_LOBBY_FIN - fila * LARGO_SALA;
      const zB = zA - LARGO_SALA;
      const xIn = lado * (ANCHO_PASILLO / 2);
      const xOut = lado * ANCHO_INT;
      const color = PALETA[i % PALETA.length];
      const zc = (zA + zB) / 2;
      const alf = plano(ANCHO_SALA - 1.6, LARGO_SALA - 3.4, mat(color, { roughness: 0.95 }).clone(), (xIn + xOut) / 2, 0.012, zc);
      alf.material.color.lerp(new THREE.Color('#ffffff'), 0.45);
      for (const zr of [zA - 0.55, zB + 0.55]) {
        for (let k = 0; k < 10; k++) {
          const xr = xOut - lado * (0.8 + k * 1.0);
          if (Math.abs(xr) < ANCHO_PASILLO / 2 + 0.9) break;
          rack(xr, zr, zr === zA - 0.55 ? Math.PI : 0);
        }
        solido(Math.min(xOut, xIn + lado * 0.9), zr - 0.55, Math.max(xOut, xIn + lado * 0.9), zr + 0.55);
      }
      ventana(xOut - lado * 0.17, zc, lado < 0 ? Math.PI / 2 : -Math.PI / 2, 6);

      const lecs = u.lecciones || [];
      const hechas = lecs.filter((l) => l.estado === 'completa').length;
      const estadoTxt = { bloqueada: '🔒 Bloqueada', inactiva: '⏸ Inactiva', cerrada: '⏳ Cerrada', completa: '✅ Completa', activa: hechas + ' de ' + lecs.length + ' listas' }[u.estado] || '';
      cartel(4.6, 1.15, (ctx, w, h) => {
        ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, w, h);
        ctx.fillStyle = color; ctx.fillRect(0, 0, h * 1.1, h);
        ctx.textBaseline = 'middle'; ctx.textAlign = 'center';
        ctx.font = `${h * 0.55}px ${EMOJI}`; ctx.fillText(u.icono || '📦', h * 0.55, h * 0.53);
        ctx.textAlign = 'left'; ctx.fillStyle = '#263238';
        ctx.font = `900 ${h * 0.28}px ${FUENTE}`;
        envolver(ctx, u.titulo, w - h * 1.3, 1).forEach((l) => ctx.fillText(l, h * 1.25, h * 0.36));
        ctx.font = `800 ${h * 0.22}px ${FUENTE}`;
        ctx.fillStyle = u.estado === 'completa' ? '#2e7d32' : (u.estado === 'activa' ? '#1565c0' : '#c62828');
        ctx.fillText(estadoTxt, h * 1.25, h * 0.72);
      }, xIn + lado * 0.1, 3.35, zc, lado < 0 ? Math.PI / 2 : -Math.PI / 2);

      const n = lecs.length;
      const cols = Math.min(3, Math.max(1, Math.ceil(n / 3)));
      const porCol = Math.ceil(n / cols);
      const rotY = lado < 0 ? Math.PI / 2 : -Math.PI / 2;
      const area = 'sala' + i;
      const entrada = new THREE.Vector2(xIn + lado * 1.2, zc);
      lecs.forEach((lec, j) => {
        const col = Math.floor(j / porCol), pos = j % porCol;
        const x = xIn + lado * (2.6 + col * 3.1);
        const paso = Math.min(3.0, (LARGO_SALA - 3.4) / Math.max(1, porCol));
        // Orden de lectura de izquierda a derecha mirando las pantallas desde el pasillo
        const z = lado < 0 ? zA - 1.9 - paso / 2 - pos * paso : zB + 1.9 + paso / 2 + pos * paso;
        computadora(lec, u, x, z, rotY, color, area, entrada);
      });

      let barrera = null;
      if (u.estado === 'bloqueada' || u.estado === 'inactiva' || u.estado === 'cerrada') {
        const campo = new THREE.Mesh(new THREE.PlaneGeometry(LARGO_SALA - 1.1, 3.2), new THREE.MeshBasicMaterial({ color: '#ff5252', transparent: true, opacity: 0.22, side: THREE.DoubleSide, depthWrite: false }));
        campo.position.set(xIn + lado * 0.15, 1.6, zc); campo.rotation.y = Math.PI / 2;
        escena.add(campo);
        for (const zz of [zA - 0.55, zB + 0.55]) caja(0.25, 3.3, 0.25, 0.1, '#ff8a80', xIn + lado * 0.15, 1.65, zz, null, { emissive: '#ff1744', emissiveIntensity: 0.5 });
        barrera = solido(xIn - 0.12 + lado * 0.15, zB, xIn + 0.12 + lado * 0.15, zA);
        barrera.mensaje = '🔒 La sala «' + u.titulo + '» está ' + ({ bloqueada: 'bloqueada: terminá primero la unidad anterior.', inactiva: 'inactiva en tu curso.', cerrada: 'cerrada por tu docente.' }[u.estado]);
        barrera.campo = campo;
      }
      salas.push({ u, lado, zA, zB, xIn, xOut, color, barrera });
    });
    for (let k = 0; k < 4; k++) { rack(-ANCHO_PASILLO / 2 - 1 - k, zFin + 0.8, 0); rack(ANCHO_PASILLO / 2 + 1 + k, zFin + 0.8, 0); }
    solido(-ANCHO_PASILLO / 2 - 4.6, zFin, -ANCHO_PASILLO / 2 - 0.4, zFin + 1.35);
    solido(ANCHO_PASILLO / 2 + 0.4, zFin, ANCHO_PASILLO / 2 + 4.6, zFin + 1.35);
    for (let k = 0; k < 3; k++) { rack(-ANCHO_INT + 0.8, 9 - k * 1.05, Math.PI / 2); rack(ANCHO_INT - 0.8, 9 - k * 1.05, -Math.PI / 2); }
    solido(-ANCHO_INT, 6.4, -ANCHO_INT + 1.4, 9.6); solido(ANCHO_INT - 1.4, 6.4, ANCHO_INT, 9.6);
    if (!unidades.length) {
      cartel(4.6, 1.0, (ctx, w, h) => {
        ctx.fillStyle = '#fff8e1'; ctx.fillRect(0, 0, w, h);
        ctx.fillStyle = '#5d4037'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.font = `800 ${h * 0.24}px ${FUENTE}`;
        ctx.fillText('Todavía no hay actividades en este módulo', w / 2, h / 2);
      }, 0, 2.2, Z_LOBBY_FIN - 4, 0);
    }
    const leds = crearLeds(B.posLeds);
    fusionar(escena, animados);

    const pcs = puntos.filter((p) => p.tipo === 'pc');
    return {
      id: 't' + tema.id, tema, titulo: (tema.icono || '🏢') + ' ' + tema.titulo, escena, solidos: B.solidos, puntos, sol, leds,
      pasillo: ANCHO_PASILLO / 2, escalaMapa: 2.2,
      inicio: { x: 0, z: 8, yaw: 0 },
      mapa: [{ x1: -ANCHO_PASILLO / 2, z1: zIni, x2: ANCHO_PASILLO / 2, z2: zFin, color: '#9fd8d3' }]
        .concat(salas.map((s) => ({ x1: Math.min(s.xIn, s.xOut), z1: s.zA, x2: Math.max(s.xIn, s.xOut), z2: s.zB, color: s.barrera ? 'rgba(239,83,80,0.35)' : s.color + '88', etiqueta: (s.barrera ? '🔒' : (s.u.icono || '📦')) + ' ' + s.u.titulo }))),
      area(pos) {
        if (Math.abs(pos.x) <= ANCHO_PASILLO / 2) return null;
        const s = salas.find((sa) => pos.z <= sa.zA && pos.z >= sa.zB && Math.sign(pos.x) === sa.lado);
        return s ? 'sala' + salas.indexOf(s) : null;
      },
      objetivo() { return pcs.find((p) => p.estado === 'disponible') || salida; },
      sinPendientes() { return !pcs.some((p) => p.estado === 'disponible'); },
      animar(t) {
        cuboHolo.rotation.y = t * 0.6;
        cuboHolo.position.y = 1.55 + Math.sin(t * 1.6) * 0.06;
        for (const pc of pcs) {
          if (pc.marcador) { pc.marcador.position.y = 2.05 + Math.sin(t * 2.2 + pc.fase) * 0.09; pc.marcador.rotation.y = t * 1.5 + pc.fase; }
          if (pc.resplandor && pc.estado === 'disponible') pc.resplandor.material.opacity = 0.4 + Math.sin(t * 3 + pc.fase) * 0.18;
        }
        for (const s of salas) if (s.barrera) s.barrera.campo.material.opacity = 0.18 + Math.sin(t * 2.5) * 0.06;
      },
    };
  }

  // ═════════════════════════════════════════════════════════
  //  ZONA: la ciudad (un edificio por módulo)
  // ═════════════════════════════════════════════════════════
  function dibujarCartelEdificio(tema, color, adentro) {
    return (ctx, w, h) => {
      ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, w, h);
      ctx.fillStyle = color; ctx.fillRect(0, 0, h * 0.95, h);
      ctx.textBaseline = 'middle'; ctx.textAlign = 'center';
      ctx.font = `${h * 0.5}px ${EMOJI}`; ctx.fillText(tema.abierto ? (tema.icono || '🏢') : '🔒', h * 0.48, h * 0.52);
      ctx.textAlign = 'left'; ctx.fillStyle = '#263238';
      ctx.font = `900 ${h * 0.21}px ${FUENTE}`;
      const lineas = envolver(ctx, tema.titulo, w - h * 1.15, 2);
      lineas.forEach((l, i) => ctx.fillText(l, h * 1.08, h * (lineas.length === 1 ? 0.3 : 0.22 + i * 0.22)));
      // Barra de progreso
      const bx = h * 1.08, by = h * 0.62, bw = w - h * 1.08 - h * 0.12, bh = h * 0.12;
      redondeado(ctx, bx, by, bw, bh, bh / 2); ctx.fillStyle = '#e0e0e0'; ctx.fill();
      const pct = tema.total ? tema.hechas / tema.total : 0;
      if (pct > 0) { redondeado(ctx, bx, by, Math.max(bh, bw * pct), bh, bh / 2); ctx.fillStyle = '#43a047'; ctx.fill(); }
      ctx.font = `800 ${h * 0.14}px ${FUENTE}`;
      ctx.fillStyle = '#37474f';
      const txt = (tema.abierto ? '✅ ' + tema.hechas + '/' + tema.total : '🔒 Cerrado') + (adentro ? '    👥 ' + adentro + ' adentro' : '');
      ctx.fillText(txt, bx, h * 0.87);
    };
  }

  const AVATARES = ['', '🦊', '🐼', '🦁', '🐸', '🐧', '🦄', '🐺', '🤖', '👾', '🎮'];
  function dibujarRanking(ctx, w, h, datosRank) {
    const g = ctx.createLinearGradient(0, 0, 0, h);
    g.addColorStop(0, '#283593'); g.addColorStop(1, '#4527a0');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    ctx.textBaseline = 'middle';
    ctx.fillStyle = '#ffd54f'; ctx.textAlign = 'center';
    ctx.font = `900 ${h * 0.085}px ${FUENTE}`;
    ctx.fillText('🏆 Ranking del curso', w / 2, h * 0.08);
    if (!datosRank) {
      ctx.fillStyle = 'rgba(255,255,255,0.75)'; ctx.font = `800 ${h * 0.05}px ${FUENTE}`;
      ctx.fillText('Cargando…', w / 2, h * 0.5);
      return;
    }
    const top = (datosRank.top5 || []).map((a, i) => [a, i + 1]);
    const yoId = datos.alumnoId;
    if (datosRank.yo && !top.some(([a]) => a.id == yoId)) top.push(null, [datosRank.yo, datosRank.yo.posicion]);
    if (!top.length) {
      ctx.fillStyle = 'rgba(255,255,255,0.75)'; ctx.font = `800 ${h * 0.05}px ${FUENTE}`;
      ctx.fillText('Todavía no hay puntajes', w / 2, h * 0.5);
      return;
    }
    const y0 = h * 0.17, alto = (h * 0.76) / Math.max(5, top.length);
    top.forEach((fila, i) => {
      const y = y0 + i * alto;
      if (!fila) { ctx.fillStyle = 'rgba(255,255,255,0.5)'; ctx.textAlign = 'center'; ctx.font = `900 ${alto * 0.4}px ${FUENTE}`; ctx.fillText('• • •', w / 2, y + alto / 2); return; }
      const [a, pos] = fila;
      const yo = a.id == yoId;
      redondeado(ctx, w * 0.04, y + alto * 0.08, w * 0.92, alto * 0.84, alto * 0.25);
      ctx.fillStyle = yo ? 'rgba(255,213,79,0.32)' : 'rgba(255,255,255,0.1)'; ctx.fill();
      if (yo) { ctx.lineWidth = 4; ctx.strokeStyle = '#ffd54f'; ctx.stroke(); }
      const cy = y + alto / 2;
      ctx.textAlign = 'center';
      ctx.font = `${alto * 0.5}px ${EMOJI}`;
      ctx.fillStyle = '#fff';
      ctx.fillText(pos === 1 ? '🥇' : pos === 2 ? '🥈' : pos === 3 ? '🥉' : '', w * 0.1, cy);
      if (pos > 3) { ctx.font = `900 ${alto * 0.36}px ${FUENTE}`; ctx.fillText('#' + pos, w * 0.1, cy); }
      ctx.font = `${alto * 0.5}px ${EMOJI}`;
      ctx.fillText(a.avatar_custom || AVATARES[a.avatar] || '🦊', w * 0.2, cy);
      ctx.textAlign = 'left'; ctx.font = `900 ${alto * 0.34}px ${FUENTE}`;
      ctx.fillText(envolver(ctx, String(a.nombre || '') + (yo ? ' (vos)' : ''), w * 0.42, 1)[0] || '', w * 0.27, cy);
      ctx.textAlign = 'right'; ctx.fillStyle = '#ffd54f';
      ctx.fillText('⭐ ' + Number(a.xp || 0).toLocaleString('es'), w * 0.93, cy);
    });
  }
  let ultimaCargaRanking = 0;
  async function cargarRanking(tablero) {
    ultimaCargaRanking = performance.now();
    tableroRanking = tablero;
    tablero.recargar = () => { if (performance.now() - ultimaCargaRanking > 60000) cargarRanking(tablero); };
    try {
      const r = await fetch('api/get_ranking.php?tipo=curso', { credentials: 'same-origin' });
      if (!r.ok) return;
      const d = await r.json();
      if (d && !d.error) tablero.redibujar((ctx, w, h) => dibujarRanking(ctx, w, h, d));
    } catch (e) { /* queda «Cargando…» y se reintenta al minuto */ }
  }
  let tableroRanking = null;
  function dibujarVitrina(ctx, w, h, logros, cols, filas) {
    const g = ctx.createLinearGradient(0, 0, 0, h);
    g.addColorStop(0, '#ede7f6'); g.addColorStop(1, '#d1c4e9');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    if (!logros.length) {
      ctx.fillStyle = '#5e35b1'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.font = `800 ${h * 0.07}px ${FUENTE}`; ctx.fillText('Todavía no hay logros configurados', w / 2, h / 2);
      return;
    }
    const cw = w / cols, ch = h / filas;
    logros.slice(0, cols * filas).forEach((l, i) => {
      const cx = (i % cols) * cw + cw / 2, cy = Math.floor(i / cols) * ch;
      ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      if (l.obtenido) {
        const r = ctx.createRadialGradient(cx, cy + ch * 0.36, 4, cx, cy + ch * 0.36, ch * 0.36);
        r.addColorStop(0, 'rgba(255,236,179,0.95)'); r.addColorStop(1, 'rgba(255,236,179,0)');
        ctx.fillStyle = r; ctx.fillRect(cx - cw / 2, cy, cw, ch);
      }
      ctx.globalAlpha = l.obtenido ? 1 : 0.28;
      ctx.font = `${ch * 0.38}px ${EMOJI}`;
      ctx.fillStyle = '#000';
      ctx.fillText(l.obtenido ? (l.icono || '🏅') : '🔒', cx, cy + ch * 0.36);
      ctx.globalAlpha = 1;
      ctx.fillStyle = l.obtenido ? '#311b92' : 'rgba(69,39,160,0.5)';
      ctx.font = `900 ${Math.min(ch * 0.13, 40)}px ${FUENTE}`;
      envolver(ctx, l.obtenido ? l.nombre : '???', cw * 0.92, 2).forEach((t, k, arr) => ctx.fillText(t, cx, cy + ch * (arr.length > 1 ? 0.66 + k * 0.14 : 0.7)));
    });
  }

  // Tablero «tareas pendientes»: filas {icono, titulo, detalle, n}
  function dibujarPendientes(ctx, w, h, titulo, filas, vacio) {
    const g = ctx.createLinearGradient(0, 0, 0, h);
    g.addColorStop(0, '#fff8e1'); g.addColorStop(1, '#ffe0b2');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    ctx.fillStyle = '#ff9100'; ctx.fillRect(0, 0, w, h * 0.17);
    ctx.textBaseline = 'middle'; ctx.textAlign = 'center'; ctx.fillStyle = '#ffffff';
    ctx.font = `900 ${h * 0.085}px ${FUENTE}`;
    ctx.fillText(titulo, w / 2, h * 0.09);
    if (!filas.length) {
      ctx.fillStyle = '#5d4037';
      ctx.font = `900 ${h * 0.075}px ${FUENTE}`;
      envolver(ctx, vacio, w * 0.85, 2).forEach((l, i, arr) => ctx.fillText(l, w / 2, h * (0.55 + (i - (arr.length - 1) / 2) * 0.1)));
      return;
    }
    const max = 4, visibles = filas.slice(0, max);
    const y0 = h * 0.2, alto = (h * 0.74) / max;
    visibles.forEach((f, i) => {
      const y = y0 + i * alto, cy = y + alto / 2;
      redondeado(ctx, w * 0.03, y + alto * 0.07, w * 0.94, alto * 0.86, alto * 0.2);
      ctx.fillStyle = i === 0 ? 'rgba(255,145,0,0.22)' : 'rgba(255,255,255,0.75)'; ctx.fill();
      if (i === 0) { ctx.lineWidth = 4; ctx.strokeStyle = '#ff9100'; ctx.stroke(); }
      ctx.textAlign = 'center'; ctx.fillStyle = '#000';
      ctx.font = `${alto * 0.5}px ${EMOJI}`;
      ctx.fillText(f.icono || '📌', w * 0.1, cy);
      ctx.textAlign = 'left'; ctx.fillStyle = '#3e2723';
      const anchoTxt = f.n ? w * 0.6 : w * 0.78;
      ctx.font = `900 ${alto * 0.36}px ${FUENTE}`;
      ctx.fillText(envolver(ctx, f.titulo, anchoTxt, 1)[0] || '', w * 0.18, cy - alto * 0.16);
      ctx.fillStyle = '#795548'; ctx.font = `800 ${alto * 0.26}px ${FUENTE}`;
      ctx.fillText(envolver(ctx, f.detalle || '', anchoTxt, 1)[0] || '', w * 0.18, cy + alto * 0.2);
      if (f.n) {
        ctx.textAlign = 'center';
        redondeado(ctx, w * 0.8, cy - alto * 0.26, w * 0.15, alto * 0.52, alto * 0.26);
        ctx.fillStyle = '#ff9100'; ctx.fill();
        ctx.fillStyle = '#fff'; ctx.font = `900 ${alto * 0.3}px ${FUENTE}`;
        ctx.fillText(String(f.n), w * 0.875, cy + 1);
      }
    });
    if (filas.length > max) {
      ctx.textAlign = 'right'; ctx.fillStyle = '#795548'; ctx.font = `800 ${h * 0.045}px ${FUENTE}`;
      ctx.fillText('+' + (filas.length - max) + ' más', w * 0.96, h * 0.965);
    }
  }
  function tableroPendientes(puntos, x, z, rotY, ancho, alto, titulo, filas, vacio) {
    const g = new THREE.Group();
    const yCentro = 1.1 + alto / 2;
    for (const px of [-(ancho / 2 + 0.05), ancho / 2 + 0.05]) caja(0.2, yCentro + alto / 2 + 0.2, 0.2, 0.08, '#8d6e63', px, (yCentro + alto / 2 + 0.2) / 2, -0.08, g);
    caja(ancho + 0.7, 0.28, 0.6, 0.12, '#ff7043', 0, yCentro + alto / 2 + 0.3, 0, g);
    cartel(ancho, alto, (ctx, w, h) => dibujarPendientes(ctx, w, h, titulo, filas, vacio), 0, yCentro, 0.05, 0, g);
    g.position.set(x, 0, z); g.rotation.y = rotY;
    B.escena.add(g);
    // Colisión: tres bloques chicos a lo largo del tablero (está en diagonal)
    const ux = Math.cos(rotY), uz = -Math.sin(rotY);
    for (const f of [-0.5, 0, 0.5]) {
      const cx = x + ux * ancho * f, cz = z + uz * ancho * f;
      solido(cx - 0.45, cz - 0.45, cx + 0.45, cz + 0.45);
    }
    const frente = new THREE.Vector3(Math.sin(rotY), 0, Math.cos(rotY));
    puntos.push({
      tipo: 'info', icono: '📋', titulo, verbo: filas.length ? 'que Bit te lleve a la próxima tarea' : 'ver tu progreso', estado: 'info',
      uso: new THREE.Vector3(x, 0, z).addScaledVector(frente, 2.2), frente, area: null, alcance: 2.6,
      accion: () => pedirPista(),
    });
  }

  function crearCiudad() {
    const escena = new THREE.Scene();
    escena.background = new THREE.Color('#bfe3ff');
    escena.fog = new THREE.Fog('#d9efff', 45, 140);
    B = { escena, solidos: [], posLeds: [] };
    const sol = luces(escena, 2.2, 24);
    const puntos = [];
    const animados = new Set();
    // Un lote más que los módulos: ahí va el parque de juegos
    const filas = Math.max(1, Math.ceil((temas.length + 1) / 2));
    const zFin = Z_EDIF0 - (filas - 1) * PASO_Z - EDIF_D / 2 - 12;
    const xBorde = AV + VEREDA + EDIF_W + 5;
    const largo = Z_CIUDAD_INI - zFin;
    const zMedio = (Z_CIUDAD_INI + zFin) / 2;

    // Cielo con degradé y nubes que pasean
    const cielo = new THREE.Mesh(new THREE.SphereGeometry(180, 32, 16), new THREE.MeshBasicMaterial({ map: texCieloAbierto, side: THREE.BackSide, fog: false, depthWrite: false }));
    escena.add(cielo);
    const nubes = [];
    for (let i = 0; i < 12; i++) {
      const n = new THREE.Sprite(new THREE.SpriteMaterial({ map: texNube, transparent: true, opacity: 0.95, fog: false, depthWrite: false }));
      const s = 14 + (i * 7) % 12;
      n.scale.set(s, s / 2, 1);
      n.position.set(-90 + (i * 47) % 180, 38 + (i * 13) % 18, zMedio - 80 + (i * 61) % 160);
      escena.add(n); nubes.push(n);
    }
    // Colinas lejanas
    [[-70, -30, 34, '#9ccc65'], [60, zFin - 20, 40, '#8bc34a'], [-40, zFin - 50, 46, '#aed581'], [80, 40, 30, '#9ccc65'], [-90, 60, 38, '#8bc34a']].forEach(([x, z, r, c]) => {
      const m = new THREE.Mesh(new THREE.SphereGeometry(r, 24, 12), mat(c, { roughness: 0.9 }));
      m.position.set(x, -r * 0.55, z); m.receiveShadow = true; escena.add(m);
    });

    // Suelo: pasto, avenida, veredas y plaza
    plano(400, 400, mat(C.pasto, { roughness: 0.95 }), 0, -0.02, zMedio);
    plano(AV * 2, Z_PLAZA - 4 - zFin, mat(C.calle, { roughness: 0.9 }), 0, 0.0, (Z_PLAZA - 4 + zFin) / 2);
    for (let z = Z_PLAZA - 6; z > zFin + 2; z -= 3) plano(0.22, 1.4, matLineaCalle, 0, 0.02, z);
    for (const lado of [-1, 1]) {
      plano(VEREDA, Z_PLAZA - 4 - zFin, mat(C.vereda, { roughness: 0.85 }), lado * (AV + VEREDA / 2), 0.01, (Z_PLAZA - 4 + zFin) / 2);
      caja(0.18, 0.14, Z_PLAZA - 4 - zFin, 0.05, '#ffffff', lado * AV, 0.07, (Z_PLAZA - 4 + zFin) / 2);
    }
    const plaza = new THREE.Mesh(new THREE.CircleGeometry(11, 48), mat(C.piedra, { roughness: 0.85 }));
    plaza.rotation.x = -Math.PI / 2; plaza.position.set(0, 0.012, Z_PLAZA); plaza.receiveShadow = true; escena.add(plaza);
    const anillo = new THREE.Mesh(new THREE.RingGeometry(10.4, 11, 48), mat('#ffcc80', { roughness: 0.8 }));
    anillo.rotation.x = -Math.PI / 2; anillo.position.set(0, 0.02, Z_PLAZA); escena.add(anillo);
    plano(4, Z_CIUDAD_INI - Z_PLAZA - 9, mat(C.piedra, { roughness: 0.85 }), 0, 0.011, (Z_CIUDAD_INI + Z_PLAZA + 9) / 2);

    // Fuente animada en el centro de la plaza
    cilindro(3.0, 3.2, 0.6, '#ffffff', 0, 0.3, Z_PLAZA, null, { roughness: 0.4 }, 40);
    const agua = cilindro(2.7, 2.7, 0.1, '#4fc3f7', 0, 0.58, Z_PLAZA, null, { roughness: 0.15, emissive: '#29b6f6', emissiveIntensity: 0.25 }, 40);
    cilindro(0.5, 0.7, 1.6, '#ffffff', 0, 1.1, Z_PLAZA, null, { roughness: 0.4 }, 20);
    cilindro(1.2, 1.0, 0.25, '#ffffff', 0, 1.95, Z_PLAZA, null, { roughness: 0.4 }, 28);
    const chorro = new THREE.Group();
    const matAgua = new THREE.MeshStandardMaterial({ color: '#b3e5fc', emissive: '#4fc3f7', emissiveIntensity: 0.5, transparent: true, opacity: 0.8, roughness: 0.1 });
    for (let i = 0; i < 6; i++) {
      const gota = new THREE.Mesh(new THREE.SphereGeometry(0.16, 10, 8), matAgua);
      gota.userData.fase = i / 6;
      chorro.add(gota);
    }
    chorro.position.set(0, 2.1, Z_PLAZA);
    escena.add(chorro);
    animados.add(chorro); animados.add(agua);
    solido(-3.1, Z_PLAZA - 3.1, 3.1, Z_PLAZA + 3.1);
    // Bancos, canteros y faroles de la plaza
    banco(0, Z_PLAZA + 6.5, Math.PI);
    [[-7.5, Z_PLAZA - 6], [7.5, Z_PLAZA - 6], [-7.5, Z_PLAZA + 6], [7.5, Z_PLAZA + 6]].forEach(([x, z]) => farol(x, z));
    [[-9, Z_PLAZA + 9, '#f06292'], [9, Z_PLAZA + 9, '#ffb74d']].forEach(([x, z, c]) => {
      caja(2.2, 0.45, 2.2, 0.2, '#ffffff', x, 0.22, z);
      for (let k = 0; k < 5; k++) esfera(0.32, c, x - 0.6 + (k % 3) * 0.6, 0.62, z - 0.4 + Math.floor(k / 3) * 0.8, null, { roughness: 0.6 }, 10);
      solido(x - 1.1, z - 1.1, x + 1.1, z + 1.1);
    });

    // ── Tablero de tareas pendientes (a la izquierda de la entrada, mirando a quien llega) ──
    {
      const filas = [];
      temas.forEach((t) => {
        if (!t.abierto) return;
        const pend = [];
        (t.unidades || []).forEach((u) => (u.lecciones || []).forEach((l) => { if (l.estado === 'disponible') pend.push(l); }));
        if (pend.length) filas.push({ icono: t.icono || '🏢', titulo: t.titulo, detalle: 'Seguí con: ' + pend[0].titulo, n: pend.length });
      });
      const hechas = temas.reduce((a, t) => a + (t.hechas || 0), 0), total = temas.reduce((a, t) => a + (t.total || 0), 0);
      tableroPendientes(puntos, -4.9, Z_PLAZA + 5.4, 0.55, 4.4, 2.9, '📋 Tus tareas pendientes', filas,
        total ? '🎉 ¡No tenés tareas pendientes! Llevás ' + hechas + ' de ' + total + ' actividades.' : 'Todavía no hay actividades en tu curso.');
    }
    // ── Cartel del ranking (lado oeste de la plaza, mirando a la fuente) ──
    const X_RANK = -10, X_VITRINA = 10;
    {
      const g = new THREE.Group();
      for (const x of [-2.75, 2.75]) caja(0.3, 5.2, 0.3, 0.1, '#5c6bc0', x, 2.6, -0.1, g);
      caja(6.2, 0.35, 0.8, 0.15, '#ffb300', 0, 5.35, 0, g);
      caja(5.9, 0.3, 0.5, 0.1, '#5c6bc0', 0, 0.9, -0.05, g);
      g.position.set(X_RANK, 0, Z_PLAZA); g.rotation.y = Math.PI / 2;
      escena.add(g);
      const tablero = cartel(5.2, 3.6, (ctx, w, h) => dibujarRanking(ctx, w, h, null), 0, 3.05, 0.12, 0, g);
      solido(X_RANK - 0.4, Z_PLAZA - 3.1, X_RANK + 0.4, Z_PLAZA + 3.1);
      const frente = new THREE.Vector3(1, 0, 0);
      puntos.push({
        tipo: 'info', icono: '🏆', titulo: '🏆 Ranking del curso', verbo: 'ver el ranking completo (curso, promoción y colegio)', estado: 'info',
        uso: new THREE.Vector3(X_RANK, 0, Z_PLAZA).addScaledVector(frente, 2.4), frente, area: null, alcance: 2.8,
        accion: () => { if (document.pointerLockElement) document.exitPointerLock(); if (window.showPanel) window.showPanel('ranking'); },
      });
      cargarRanking(tablero);
    }
    // ── Vitrina personal de logros (lado este, frente al ranking) ──
    let trofeo = null;
    {
      const logros = Array.isArray(datos.logros) ? datos.logros : [];
      const obtenidos = logros.filter((l) => l.obtenido).length;
      const g = new THREE.Group();
      caja(5.0, 0.9, 1.2, 0.2, '#ffffff', 0, 0.45, 0, g);
      caja(5.0, 0.25, 1.2, 0.1, '#7e57c2', 0, 3.75, 0, g);
      for (const x of [-2.4, 2.4]) caja(0.2, 2.9, 1.2, 0.08, '#ffffff', x, 2.3, 0, g);
      // Fondo con las insignias (canvas) y estantes de vidrio alineados a las filas
      const cols = logros.length > 12 ? 5 : 4;
      const filas = Math.max(1, Math.min(3, Math.ceil(logros.length / cols)));
      const fondo = texturaCanvas(1024, 600, (ctx, w, h) => dibujarVitrina(ctx, w, h, logros, cols, filas));
      const plano = new THREE.Mesh(new THREE.PlaneGeometry(4.6, 2.7), new THREE.MeshBasicMaterial({ map: fondo, toneMapped: false }));
      plano.position.set(0, 2.3, -0.45);
      g.add(plano);
      for (let f = 1; f <= filas; f++) {
        const yEst = 0.95 + (2.7 / filas) * (filas - f) + 0.04;
        caja(4.6, 0.05, 0.9, 0.02, '#e1f5fe', 0, yEst, -0.05, g, { transparent: true, opacity: 0.7 });
      }
      const vidrio = new THREE.Mesh(new THREE.PlaneGeometry(4.6, 2.85), new THREE.MeshStandardMaterial({ color: '#e0f7ff', transparent: true, opacity: 0.1, roughness: 0.05, metalness: 0.1, depthWrite: false }));
      vidrio.position.set(0, 2.3, 0.58);
      g.add(vidrio);
      const brillo = new THREE.Mesh(new THREE.PlaneGeometry(0.35, 2.6), new THREE.MeshBasicMaterial({ color: '#ffffff', transparent: true, opacity: 0.22, depthWrite: false }));
      brillo.position.set(-1.4, 2.35, 0.59); brillo.rotation.z = 0.3;
      g.add(brillo);
      cartel(4.2, 0.75, (ctx, w, h) => {
        const gr = ctx.createLinearGradient(0, 0, w, 0);
        gr.addColorStop(0, '#7e57c2'); gr.addColorStop(1, '#ec407a');
        ctx.fillStyle = gr; ctx.fillRect(0, 0, w, h);
        ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.font = `900 ${h * 0.42}px ${FUENTE}`;
        ctx.fillText('🎖️ Mi vitrina · ' + obtenidos + '/' + logros.length + ' logros', w / 2, h * 0.53);
      }, 0, 4.4, 0.1, 0, g);
      // Trofeo dorado que gira arriba si ya tiene algún logro
      if (obtenidos > 0) {
        trofeo = new THREE.Group();
        const oro = { color: '#ffca28', metalness: 0.55, roughness: 0.25, emissive: '#ff8f00', emissiveIntensity: 0.25 };
        cilindro(0.32, 0.42, 0.12, '#ffca28', 0, 0, 0, trofeo, oro, 20);
        cilindro(0.06, 0.06, 0.4, '#ffca28', 0, 0.25, 0, trofeo, oro, 10);
        cilindro(0.42, 0.15, 0.55, '#ffca28', 0, 0.72, 0, trofeo, oro, 22);
        for (const x of [-0.45, 0.45]) {
          const asa = new THREE.Mesh(new THREE.TorusGeometry(0.15, 0.04, 8, 16), mat('#ffca28', oro));
          asa.position.set(x, 0.75, 0); asa.rotation.y = Math.PI / 2; trofeo.add(asa);
        }
        trofeo.position.set(0, 4.95, 0);
        g.add(trofeo);
        animados.add(trofeo);
      }
      g.position.set(X_VITRINA, 0, Z_PLAZA); g.rotation.y = -Math.PI / 2;
      escena.add(g);
      animados.add(vidrio); animados.add(brillo);
      solido(X_VITRINA - 0.7, Z_PLAZA - 2.6, X_VITRINA + 0.7, Z_PLAZA + 2.6);
      const frente = new THREE.Vector3(-1, 0, 0);
      puntos.push({
        tipo: 'info', icono: '🎖️', titulo: '🎖️ Mi vitrina de logros', verbo: 'ver el detalle de tus logros', estado: 'info',
        uso: new THREE.Vector3(X_VITRINA, 0, Z_PLAZA).addScaledVector(frente, 2.6), frente, area: null, alcance: 2.8,
        accion: () => { if (window.abrirLogros) window.abrirLogros(); },
      });
    }

    // Arco de bienvenida sobre la avenida
    for (const lado of [-1, 1]) {
      caja(0.9, 6.2, 0.9, 0.3, '#ff8a5b', lado * (AV + 0.9), 3.1, Z_ARCO);
      solido(lado * (AV + 0.9) - 0.5, Z_ARCO - 0.5, lado * (AV + 0.9) + 0.5, Z_ARCO + 0.5);
    }
    caja((AV + 0.9) * 2 + 1.2, 0.8, 1.0, 0.3, '#ff8a5b', 0, 6.4, Z_ARCO);
    cartel(7.2, 1.2, (ctx, w, h) => {
      const g = ctx.createLinearGradient(0, 0, w, 0);
      g.addColorStop(0, '#1e88e5'); g.addColorStop(1, '#00bfa5');
      ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
      ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.font = `900 ${h * 0.42}px ${FUENTE}`; ctx.fillText('🏙️ Ciudad de la Informática', w / 2, h * 0.52);
    }, 0, 5.2, Z_ARCO + 0.6, 0);

    // Edificios: uno por módulo, a los dos lados de la avenida
    const edificios = [];
    const matInterior = new THREE.MeshBasicMaterial({ map: texInteriorLuz });
    temas.forEach((tema, i) => {
      const lado = i % 2 === 0 ? -1 : 1;
      const fila = Math.floor(i / 2);
      const zc = Z_EDIF0 - fila * PASO_Z;
      const xCerca = lado * (AV + VEREDA);
      const xLejos = lado * (AV + VEREDA + EDIF_W);
      const xc = (xCerca + xLejos) / 2;
      const color = new THREE.Color(colorValido(tema.color, i)).lerp(new THREE.Color('#ffffff'), 0.28);
      const alto = 9 + ((i * 3) % 5) * 1.3;
      const fachada = texFachada.clone(), luz = texFachadaLuz.clone();
      fachada.needsUpdate = luz.needsUpdate = true;
      fachada.repeat.set(Math.round(EDIF_W / 2.4), Math.round(alto / 2.6));
      luz.repeat.copy(fachada.repeat);
      const cuerpo = new THREE.Mesh(new RoundedBoxGeometry(EDIF_W, alto, EDIF_D, 2, 0.7), new THREE.MeshStandardMaterial({ color, map: fachada, emissive: '#ffe9b0', emissiveMap: luz, emissiveIntensity: 0.22, roughness: 0.6 }));
      cuerpo.position.set(xc, alto / 2, zc); cuerpo.castShadow = cuerpo.receiveShadow = true;
      escena.add(cuerpo);
      // Planta baja lisa (para la puerta), techo y detalles de azotea
      caja(EDIF_W + 0.3, 3.0, EDIF_D + 0.3, 0.4, '#fff4e3', xc, 1.5, zc);
      caja(EDIF_W + 0.5, 0.5, EDIF_D + 0.5, 0.22, '#fff4e3', xc, alto + 0.2, zc);
      caja(2.4, 1.2, 2.4, 0.3, '#b0bec5', xc + lado * 2.5, alto + 1.0, zc - 2.5);
      cilindro(0.9, 0.9, 1.8, '#90caf9', xc - lado * 3, alto + 1.3, zc + 2.5, null, {}, 18);
      cilindro(0.05, 0.05, 2.6, '#78909c', xc, alto + 1.7, zc, null, {}, 8);
      esfera(0.16, '#ff5252', xc, alto + 3.05, zc, null, { emissive: '#ff1744', emissiveIntensity: 1 }, 10);
      solido(Math.min(xCerca, xLejos), zc - EDIF_D / 2 - 0.15, Math.max(xCerca, xLejos), zc + EDIF_D / 2 + 0.15);

      // Puerta, toldo y escalón mirando a la avenida
      const rotY = lado < 0 ? Math.PI / 2 : -Math.PI / 2;
      const puerta = new THREE.Group();
      const corrediza = puertaCorrediza(puerta, tema.abierto ? '#ff8a5b' : '#b0bec5', tema.abierto ? '#b3e5fc' : '#ffcdd2', tema.abierto ? '#81d4fa' : '#ef9a9a', matInterior);
      corrediza.hojas.forEach((h) => animados.add(h));
      caja(4.8, 0.25, 1.8, 0.12, '#' + color.clone().multiplyScalar(0.8).getHexString(), 0, 3.95, 0.8, puerta);
      caja(4.0, 0.18, 1.2, 0.06, '#eeeeee', 0, 0.09, 0.7, puerta);
      const letrero = cartel(6.6, 1.7, dibujarCartelEdificio(tema, '#' + color.getHexString(), 0), 0, 5.9, 0.3, 0, puerta);
      puerta.position.set(xCerca, 0, zc); puerta.rotation.y = rotY;
      escena.add(puerta);
      const frente = new THREE.Vector3(-lado, 0, 0);
      const pendientes = tema.unidades ? tema.unidades.some((u) => (u.lecciones || []).some((l) => l.estado === 'disponible')) : false;
      const estado = !tema.abierto ? 'bloqueada' : (pendientes ? 'disponible' : (tema.total && tema.hechas >= tema.total ? 'completa' : 'puerta'));
      let marcador = null;
      if (estado === 'disponible' || estado === 'completa') {
        marcador = new THREE.Mesh(geoMarcador, estado === 'completa' ? matMarcadorOk : matMarcador);
        marcador.scale.setScalar(estado === 'completa' ? 3 : 4.2);
        marcador.position.set(xCerca - lado * 0.4, 8.2, zc);
        escena.add(marcador);
        animados.add(marcador);
      }
      const uso = new THREE.Vector3(xCerca - lado * 1.6, 0, zc);
      const p = {
        tipo: 'puerta', tema, titulo: tema.titulo, estado, marcador, fase: i * 1.3, frente, area: null, alcance: 2.4,
        uso, entrada: new THREE.Vector2(uso.x, uso.z), letrero, color: '#' + color.getHexString(), adentro: 0,
        accion: () => irA('t' + tema.id),
        corrediza, centro: new THREE.Vector2(xCerca, zc),
        cruzando: (pos) => Math.abs(pos.z - zc) < 1.15 && Math.abs(pos.x - xCerca) < 0.8,
      };
      puntos.push(p);
      edificios.push({ x1: Math.min(xCerca, xLejos), z1: zc + EDIF_D / 2, x2: Math.max(xCerca, xLejos), z2: zc - EDIF_D / 2, color: p.color + 'cc', etiqueta: (tema.abierto ? (tema.icono || '🏢') : '🔒') + ' ' + tema.titulo });

      // Árboles y faroles entre edificios (sin tapar las puertas)
      arbol(lado * (AV + VEREDA + EDIF_W / 2), zc + EDIF_D / 2 + 4.5, 1.1, i % 2 ? '#7cc576' : '#66bb6a');
    });

    // ── Parque de juegos (en el lote que sigue a los edificios) ──
    const parque = (() => {
      const i = temas.length;
      const lado = i % 2 === 0 ? -1 : 1;
      const zc = Z_EDIF0 - Math.floor(i / 2) * PASO_Z;
      const xCerca = lado * (AV + VEREDA), xLejos = lado * (AV + VEREDA + EDIF_W);
      const xc = (xCerca + xLejos) / 2;
      const W = (u, v) => [xCerca + lado * u, zc + v];       // u: hacia adentro del lote; v: a lo largo de la avenida
      const juegosDatos = Array.isArray(datos.parque) ? datos.parque : [];
      const datoJuego = (id, nombre) => Object.assign({ id, nombre, url: '' }, juegosDatos.find((j) => j && j.id === id) || {});

      // Piso: pasto con zonas de arena y goma de colores
      plano(EDIF_W - 0.6, EDIF_D - 0.6, mat('#9ccc65', { roughness: 0.95 }), xc, 0.008, zc);
      [[9.5, -3, 2.6, '#ffe0b2'], [9.5, 3.2, 2.4, '#ffccbc'], [4.6, -3.4, 2.2, '#b3e5fc'], [4.6, 3.4, 2.3, '#e1bee7']].forEach(([u, v, r, c]) => {
        const [x, z] = W(u, v);
        const m = new THREE.Mesh(new THREE.CircleGeometry(r, 32), mat(c, { roughness: 0.9 }));
        m.rotation.x = -Math.PI / 2; m.position.set(x, 0.014, z); m.receiveShadow = true; escena.add(m);
      });
      // Cerco bajo con entrada mirando a la avenida
      const cercoSeg = (u1, v1, u2, v2) => {
        const [x1, z1] = W(u1, v1), [x2, z2] = W(u2, v2);
        const largo = Math.hypot(x2 - x1, z2 - z1);
        const rot = -Math.atan2(z2 - z1, x2 - x1);
        caja(largo, 0.75, 0.16, 0.06, '#ffffff', (x1 + x2) / 2, 0.38, (z1 + z2) / 2).rotation.y = rot;
        solido(Math.min(x1, x2) - 0.15, Math.min(z1, z2) - 0.15, Math.max(x1, x2) + 0.15, Math.max(z1, z2) + 0.15);
      };
      const VM = EDIF_D / 2 - 0.2;
      cercoSeg(0.2, -VM, 0.2, -1.9); cercoSeg(0.2, 1.9, 0.2, VM);
      cercoSeg(0.2, -VM, EDIF_W - 0.2, -VM); cercoSeg(0.2, VM, EDIF_W - 0.2, VM);
      cercoSeg(EDIF_W - 0.2, -VM, EDIF_W - 0.2, VM);
      // Arco de entrada con cartel
      for (const v of [-2.1, 2.1]) { const [x, z] = W(0.2, v); cilindro(0.14, 0.16, 3.6, '#ff7043', x, 1.8, z, null, {}, 12); solido(x - 0.2, z - 0.2, x + 0.2, z + 0.2); }
      {
        const [x, z] = W(0.2, 0);
        cartel(4.2, 0.9, (ctx, w, h) => {
          const g = ctx.createLinearGradient(0, 0, w, 0);
          g.addColorStop(0, '#66bb6a'); g.addColorStop(1, '#26c6da');
          ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
          ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
          ctx.font = `900 ${h * 0.46}px ${FUENTE}`; ctx.fillText('🛝 Parque de juegos', w / 2, h * 0.54);
        }, x, 3.4, z, lado < 0 ? Math.PI / 2 : -Math.PI / 2);
      }

      const anim = [];
      const juegos = [];
      const centro = new THREE.Vector3(...(() => { const [x, z] = W(7, 0); return [x, 0, z]; })());
      function agregarJuego(dato, u, v, radio) {
        const [x, z] = W(u, v);
        const pos = new THREE.Vector3(x, 0, z);
        const frente = centro.clone().sub(pos).setY(0).normalize();
        juegos.push({
          tipo: 'juego', titulo: dato.nombre, url: dato.url || '', estado: 'juego',
          uso: pos.clone().addScaledVector(frente, radio + 0.9), frente, area: null, alcance: 2.0,
          accion: () => {
            if (dato.url) {
              if (document.pointerLockElement) document.exitPointerLock();
              window.open(dato.url, '_blank', 'noopener');
            } else mostrarToast('🛝 «' + dato.nombre + '»: muy pronto va a haber una actividad para jugar acá.');
          },
        });
        solido(x - radio, z - radio, x + radio, z + radio);
      }

      // Columpios: estructura y dos asientos que se hamacan
      {
        const [u, v] = [9.5, -3];
        for (const dv of [-2.1, 2.1]) for (const du of [-0.9, 0.9]) {
          const [x, z] = W(u + du, v + dv);
          const pata = cilindro(0.07, 0.07, 2.9, '#5c6bc0', x, 1.4, z, null, {}, 10);
          pata.rotation.x = 0; pata.rotation.z = -Math.sign(du) * lado * 0.3;
          pata.position.x = W(u + du * 0.55, 0)[0];
        }
        const [xb, zb] = W(u, v);
        const viga = cilindro(0.09, 0.09, 4.6, '#ff7043', xb, 2.75, zb, null, {}, 12);
        viga.rotation.x = Math.PI / 2;
        for (const dv of [-0.9, 0.9]) {
          const piv = new THREE.Group();
          piv.position.set(xb, 2.7, zb + dv);
          for (const dz of [-0.28, 0.28]) { const c = cilindro(0.015, 0.015, 1.95, '#cfd8dc', 0, -0.98, dz, piv, {}, 6); c.castShadow = false; }
          caja(0.5, 0.08, 0.7, 0.04, dv < 0 ? '#ffca28' : '#ec407a', 0, -1.98, 0, piv);
          escena.add(piv); animados.add(piv);
          anim.push((t) => { piv.rotation.z = Math.sin(t * 1.8 + dv) * 0.45; });
        }
        agregarJuego(datoJuego('columpios', 'Columpios'), u, v, 1.4);
      }
      // Tobogán: escalera, plataforma y bajada
      {
        const [u, v] = [9.6, 3.2];
        const [x, z] = W(u + 0.9, v);
        for (const dv of [-0.45, 0.45]) for (const du of [-0.45, 0.45]) { const [px, pz] = W(u + 0.9 + du, v + dv); cilindro(0.06, 0.06, 2.2, '#ffffff', px, 1.1, pz, null, {}, 8); }
        caja(1.1, 0.12, 1.1, 0.05, '#ffca28', x, 2.0, z);
        caja(0.9, 0.5, 0.06, 0.03, '#42a5f5', x, 2.3, z - 0.55); caja(0.9, 0.5, 0.06, 0.03, '#42a5f5', x, 2.3, z + 0.55);
        for (let k = 0; k < 5; k++) { const [lx, lz] = W(u + 1.6, v); caja(0.08, 0.06, 0.8, 0.02, '#ff7043', lx, 0.35 + k * 0.38, lz); }
        const ang = 0.55, L = 3.6, dir = -lado;
        const bajada = caja(L, 0.1, 0.85, 0.05, '#66bb6a', x + dir * (0.55 + Math.cos(ang) * L / 2), 2.0 - Math.sin(ang) * L / 2, z);
        bajada.rotation.z = dir > 0 ? -ang : ang;
        for (const dz of [-0.45, 0.45]) {
          const b = caja(L, 0.22, 0.06, 0.03, '#43a047', bajada.position.x, bajada.position.y + 0.12, z + dz);
          b.rotation.z = bajada.rotation.z;
        }
        agregarJuego(datoJuego('tobogan', 'Tobogán'), u - 0.6, v, 1.7);
      }
      // Subibaja
      {
        const [u, v] = [4.6, -3.4];
        const [x, z] = W(u, v);
        caja(0.4, 0.5, 0.5, 0.1, '#5c6bc0', x, 0.25, z);
        const tabla = new THREE.Group();
        tabla.position.set(x, 0.55, z);
        caja(3.6, 0.1, 0.4, 0.05, '#ff7043', 0, 0, 0, tabla);
        for (const s of [-1.5, 1.5]) { caja(0.4, 0.08, 0.45, 0.04, '#ffca28', s, 0.08, 0, tabla); cilindro(0.03, 0.03, 0.4, '#90a4ae', s + 0.2 * Math.sign(-s), 0.25, 0, tabla, {}, 6); }
        escena.add(tabla); animados.add(tabla);
        anim.push((t) => { tabla.rotation.z = Math.sin(t * 1.4) * 0.22; });
        agregarJuego(datoJuego('subibaja', 'Subibaja'), u, v, 1.3);
      }
      // Calesita que gira
      {
        const [u, v] = [4.6, 3.4];
        const [x, z] = W(u, v);
        const gira = new THREE.Group();
        gira.position.set(x, 0, z);
        cilindro(1.5, 1.5, 0.16, '#ffffff', 0, 0.32, 0, gira, {}, 28);
        ['#ef5350', '#ffca28', '#66bb6a', '#42a5f5'].forEach((c, k) => {
          const a = k * Math.PI / 2;
          const cuna = caja(1.3, 0.04, 0.5, 0.02, c, Math.cos(a) * 0.75, 0.42, Math.sin(a) * 0.75, gira);
          cuna.rotation.y = -a;
          const barra = cilindro(0.03, 0.03, 0.75, '#90a4ae', Math.cos(a) * 1.2, 0.78, Math.sin(a) * 1.2, gira, {}, 6);
          barra.castShadow = false;
        });
        cilindro(0.08, 0.08, 1.3, '#ff7043', 0, 0.9, 0, gira, {}, 10);
        esfera(0.16, '#ffca28', 0, 1.6, 0, gira, {}, 10);
        escena.add(gira); animados.add(gira);
        anim.push((t) => { gira.rotation.y = t * 0.8; });
        agregarJuego(datoJuego('calesita', 'Calesita'), u, v, 1.6);
      }
      // Bancos y árboles para que sea un parque
      { const [x, z] = W(12.6, 0); banco(x, z, lado < 0 ? Math.PI / 2 : -Math.PI / 2); }
      { const [x, z] = W(12.4, -5); arbol(x, z, 0.9, '#7cc576'); }
      { const [x, z] = W(12.4, 5); arbol(x, z, 0.9, '#66bb6a'); }
      juegos.forEach((j) => puntos.push(j));
      edificios.push({ x1: Math.min(xCerca, xLejos), z1: zc + EDIF_D / 2, x2: Math.max(xCerca, xLejos), z2: zc - EDIF_D / 2, color: 'rgba(102,187,106,0.75)', etiqueta: '🛝 Parque de juegos' });
      return { lado, zc, anim, entrada: juegos[0] };
    })();
    for (let z = Z_ARCO - 4; z > zFin + 4; z -= 7) {
      for (const lado of [-1, 1]) {
        const cercaDePuerta = puntos.some((p) => p.tipo === 'puerta' && Math.abs(p.uso.z - z) < 3.5 && Math.sign(p.uso.x) === lado)
          || (parque.lado === lado && Math.abs(parque.zc - z) < 3.5);
        if (cercaDePuerta) continue;
        if (Math.round(z) % 2 === 0) farol(lado * (AV + 0.6), z); else arbol(lado * (AV + VEREDA - 0.9), z, 0.85);
      }
    }
    if (!temas.length) {
      cartel(5, 1.0, (ctx, w, h) => {
        ctx.fillStyle = '#fff8e1'; ctx.fillRect(0, 0, w, h);
        ctx.fillStyle = '#5d4037'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        ctx.font = `800 ${h * 0.26}px ${FUENTE}`; ctx.fillText('Todavía no hay módulos en tu curso', w / 2, h / 2);
      }, 0, 2.4, Z_EDIF0, 0);
    }

    // Borde de la ciudad: cerco blanco con arbustos
    function cerco(x1, z1, x2, z2) {
      const largoC = Math.hypot(x2 - x1, z2 - z1);
      const rot = -Math.atan2(z2 - z1, x2 - x1);
      caja(largoC, 0.9, 0.5, 0.2, '#7cb342', (x1 + x2) / 2, 0.45, (z1 + z2) / 2).rotation.y = rot;
      caja(largoC, 0.12, 0.12, 0.04, '#ffffff', (x1 + x2) / 2, 1.05, (z1 + z2) / 2).rotation.y = rot;
      solido(x1 - 0.3, z1 - 0.3, x2 + 0.3, z2 + 0.3);
    }
    cerco(-xBorde, Z_CIUDAD_INI, xBorde, Z_CIUDAD_INI);
    cerco(-xBorde, zFin, xBorde, zFin);
    cerco(-xBorde, zFin, -xBorde, Z_CIUDAD_INI);
    cerco(xBorde, zFin, xBorde, Z_CIUDAD_INI);
    for (let z = zFin + 4; z < Z_CIUDAD_INI - 2; z += 9) { arbol(-xBorde + 1.8, z, 1.3, '#5fb760'); arbol(xBorde - 1.8, z + 4, 1.3, '#5fb760'); }
    for (let x = -xBorde + 4; x < xBorde - 3; x += 8) if (Math.abs(x) > 4) arbol(x, zFin + 2, 1.2, '#66bb6a');

    fusionar(escena, animados);
    const puertas = puntos.filter((p) => p.tipo === 'puerta');
    return {
      id: 'ciudad', titulo: '🏙️ Ciudad de la Informática', escena, solidos: B.solidos, puntos, sol, leds: null,
      pasillo: AV, escalaMapa: 1.3,
      inicio: { x: 0, z: Z_CIUDAD_INI - 3, yaw: 0.32 },   // mirando un poco a la izquierda: se ven el tablero de tareas y la fuente
      mapa: [
        { x1: -AV, z1: Z_PLAZA - 4, x2: AV, z2: zFin, color: '#b0bccc' },
        { x1: -2, z1: Z_CIUDAD_INI, x2: 2, z2: Z_PLAZA, color: '#eadcc4' },
        { x1: -11, z1: Z_PLAZA + 11, x2: 11, z2: Z_PLAZA - 11, color: '#eadcc4', redondo: true },
      ].concat(edificios),
      area() { return null; },
      objetivo() { return puertas.find((p) => p.estado === 'disponible') || null; },
      sinPendientes() { return !puertas.some((p) => p.estado === 'disponible'); },
      animar(t) {
        for (const p of puertas) if (p.marcador) { p.marcador.position.y = 8.2 + Math.sin(t * 1.8 + p.fase) * 0.3; p.marcador.rotation.y = t * 1.2 + p.fase; }
        chorro.children.forEach((g) => {
          const f = (t * 0.7 + g.userData.fase) % 1;
          const ang = g.userData.fase * Math.PI * 2;
          g.position.set(Math.cos(ang) * f * 1.6, Math.sin(f * Math.PI) * 1.3, Math.sin(ang) * f * 1.6);
          g.scale.setScalar(1 - f * 0.5);
        });
        agua.scale.set(1 + Math.sin(t * 2) * 0.01, 1, 1 + Math.cos(t * 2) * 0.01);
        for (const n of nubes) { n.position.x += 0.012; if (n.position.x > 110) n.position.x = -110; }
        for (const f of parque.anim) f(t);
        if (trofeo) { trofeo.rotation.y = t * 0.9; trofeo.position.y = 4.95 + Math.sin(t * 2) * 0.06; }
      },
      actualizarAdentro(zonas) {
        for (const p of puertas) {
          const n = zonas['t' + p.tema.id] || 0;
          if (n !== p.adentro) { p.adentro = n; p.letrero.redibujar(dibujarCartelEdificio(p.tema, p.color, n)); }
        }
      },
    };
  }

  // ═════════════════════════════════════════════════════════
  //  Personajes: Bit (guía) y los compañeros del curso
  // ═════════════════════════════════════════════════════════
  const bit = new THREE.Group();
  {
    const cuerpo = new THREE.Mesh(new THREE.SphereGeometry(0.3, 32, 24), mat('#ffffff', { roughness: 0.25 }));
    cuerpo.scale.set(1, 1.08, 0.95); cuerpo.castShadow = true; bit.add(cuerpo);
    const visor = new THREE.Mesh(geoCaja(0.36, 0.2, 0.1, 0.07), mat('#18233b', { roughness: 0.2 }));
    visor.position.set(0, 0.05, 0.25); bit.add(visor);
  }
  const matOjo = new THREE.MeshStandardMaterial({ color: '#80deea', emissive: '#18ffff', emissiveIntensity: 1.6 });
  const ojos = [-0.08, 0.08].map((x) => { const o = new THREE.Mesh(new THREE.CapsuleGeometry(0.028, 0.05, 4, 10), matOjo); o.position.set(x, 0.05, 0.31); bit.add(o); return o; });
  const antena = new THREE.Mesh(new THREE.CylinderGeometry(0.012, 0.012, 0.18), mat('#90a4ae'));
  antena.position.y = 0.38; bit.add(antena);
  const bolaAntena = new THREE.Mesh(new THREE.SphereGeometry(0.05, 16, 12), new THREE.MeshStandardMaterial({ color: '#ff9800', emissive: '#ff6d00', emissiveIntensity: 1.2 }));
  bolaAntena.position.y = 0.49; bit.add(bolaAntena);
  [-0.31, 0.31].forEach((x) => { const b = new THREE.Mesh(new THREE.SphereGeometry(0.07, 16, 12), mat('#4fc3f7', { roughness: 0.3 })); b.position.set(x, -0.04, 0.02); b.castShadow = true; bit.add(b); });
  const sombraBit = new THREE.Mesh(new THREE.PlaneGeometry(0.8, 0.8), new THREE.MeshBasicMaterial({ map: texSombra, transparent: true, depthWrite: false }));
  sombraBit.rotation.x = -Math.PI / 2;

  // Migas de luz para la pista
  const MAX_MIGAS = 120;
  const migas = new THREE.InstancedMesh(new THREE.CircleGeometry(0.15, 18), new THREE.MeshBasicMaterial({ color: '#ffab40', transparent: true, opacity: 0.9, toneMapped: false }), MAX_MIGAS);
  migas.count = 0; migas.renderOrder = 2; migas.frustumCulled = false;

  // Compañeros: cuerpo redondeado de color + cara con su emoji + marcador de logros (sin nombre)
  const grupoCompas = new THREE.Group();
  const compas = new Map();
  const geoCuerpo = new THREE.CapsuleGeometry(0.3, 0.5, 6, 16);
  const geoBrazo = new THREE.CapsuleGeometry(0.08, 0.32, 4, 8);
  const geoPie = new THREE.SphereGeometry(0.13, 12, 8);
  const texCara = (emoji) => texturaCanvas(128, 128, (ctx, w, h) => {
    const g = ctx.createRadialGradient(w * 0.42, h * 0.38, 4, w / 2, h / 2, w / 2);
    g.addColorStop(0, '#ffffff'); g.addColorStop(1, '#e3f2fd');
    ctx.fillStyle = g; ctx.beginPath(); ctx.arc(w / 2, h / 2, w / 2 - 2, 0, Math.PI * 2); ctx.fill();
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.font = `${h * 0.66}px ${EMOJI}`; ctx.fillText(emoji || '🙂', w / 2, h * 0.54);
  });
  function dibujarLogros(ctx, w, h, hechas, xp) {
    ctx.clearRect(0, 0, w, h);
    redondeado(ctx, 4, 4, w - 8, h - 8, (h - 8) / 2);
    ctx.fillStyle = 'rgba(38,50,56,0.88)'; ctx.fill();
    ctx.lineWidth = 4; ctx.strokeStyle = 'rgba(255,255,255,0.9)'; ctx.stroke();
    ctx.fillStyle = '#ffffff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.font = `900 ${h * 0.46}px ${FUENTE}`;
    ctx.fillText('✅ ' + hechas + '   ⭐ ' + xp, w / 2, h * 0.54);
  }
  function colorDe(k) { let h = 0; for (const c of k) h = (h * 31 + c.charCodeAt(0)) | 0; return PALETA[Math.abs(h) % PALETA.length]; }
  function crearCompa(d) {
    const g = new THREE.Group();
    const color = colorDe(d.k);
    const matCuerpo = mat(color, { roughness: 0.45 });
    const cuerpo = new THREE.Mesh(geoCuerpo, matCuerpo); cuerpo.position.y = 0.72; cuerpo.castShadow = true; g.add(cuerpo);
    const panza = new THREE.Mesh(new THREE.SphereGeometry(0.2, 14, 10), mat('#ffffff', { roughness: 0.5 }));
    panza.scale.set(1, 1.1, 0.5); panza.position.set(0, 0.66, 0.2); g.add(panza);
    const brazos = [-1, 1].map((s) => { const b = new THREE.Mesh(geoBrazo, matCuerpo); b.position.set(s * 0.36, 0.8, 0); b.rotation.z = s * 0.25; b.castShadow = true; g.add(b); return b; });
    const pies = [-1, 1].map((s) => { const p = new THREE.Mesh(geoPie, mat('#37474f')); p.scale.set(1, 0.6, 1.4); p.position.set(s * 0.14, 0.08, 0.04); p.castShadow = true; g.add(p); return p; });
    const cara = new THREE.Sprite(new THREE.SpriteMaterial({ map: texCara(d.avatar) }));
    cara.scale.set(0.72, 0.72, 1); cara.position.y = 1.5; g.add(cara);
    const cv = document.createElement('canvas'); cv.width = 320; cv.height = 96;
    const ctx = cv.getContext('2d');
    dibujarLogros(ctx, cv.width, cv.height, d.hechas, d.xp);
    const tex = new THREE.CanvasTexture(cv); tex.colorSpace = THREE.SRGBColorSpace;
    const logros = new THREE.Sprite(new THREE.SpriteMaterial({ map: tex, transparent: true }));
    logros.scale.set(1.6, 0.48, 1); logros.position.y = 2.25; logros.renderOrder = 5; g.add(logros);
    const sombra = new THREE.Mesh(new THREE.PlaneGeometry(0.9, 0.9), sombraBit.material);
    sombra.rotation.x = -Math.PI / 2; sombra.position.y = 0.015; g.add(sombra);
    g.position.set(d.x, 0, d.z);
    grupoCompas.add(g);
    return { g, brazos, pies, cara, ctx, cv, tex, hechas: d.hechas, xp: d.xp, avatar: d.avatar, destino: new THREE.Vector3(d.x, 0, d.z), yaw: d.yaw, fase: Math.random() * 6, mov: 0 };
  }
  function actualizarCompas(lista) {
    const vistos = new Set();
    for (const d of lista) {
      if (!d || typeof d.k !== 'string') continue;
      vistos.add(d.k);
      let c = compas.get(d.k);
      if (!c) { c = crearCompa(d); compas.set(d.k, c); }
      c.destino.set(d.x, 0, d.z); c.yaw = d.yaw;
      if (c.hechas !== d.hechas || c.xp !== d.xp) {
        c.hechas = d.hechas; c.xp = d.xp;
        dibujarLogros(c.ctx, c.cv.width, c.cv.height, d.hechas, d.xp);
        c.tex.needsUpdate = true;
      }
      if (c.avatar !== d.avatar) { c.avatar = d.avatar; c.cara.material.map.dispose(); c.cara.material.map = texCara(d.avatar); }
    }
    for (const [k, c] of compas) if (!vistos.has(k)) { quitarCompa(c); compas.delete(k); }
  }
  function quitarCompa(c) {
    c.g.removeFromParent();
    c.cara.material.map.dispose(); c.cara.material.dispose();
    c.tex.dispose();
  }
  function animarCompas(t, dt) {
    for (const c of compas.values()) {
      const dx = c.destino.x - c.g.position.x, dz = c.destino.z - c.g.position.z;
      const dist = Math.hypot(dx, dz);
      if (dist > 8) {
        c.g.position.x = c.destino.x; c.g.position.z = c.destino.z;   // salto grande: aparece directo
      } else {
        c.g.position.x += dx * Math.min(1, dt * 4);
        c.g.position.z += dz * Math.min(1, dt * 4);
      }
      c.mov += ((dist > 0.05 ? 1 : 0) - c.mov) * Math.min(1, dt * 6);
      // El yaw es el de la cámara de ese alumno: su cuerpo mira hacia donde mira él
      let dy = (c.yaw + Math.PI) - c.g.rotation.y;
      dy = Math.atan2(Math.sin(dy), Math.cos(dy));
      c.g.rotation.y += dy * Math.min(1, dt * 6);
      const paso = Math.sin(t * 9 + c.fase) * c.mov;
      c.brazos[0].rotation.x = paso * 0.7; c.brazos[1].rotation.x = -paso * 0.7;
      c.pies[0].position.z = 0.04 + paso * 0.12; c.pies[1].position.z = 0.04 - paso * 0.12;
      c.g.position.y = Math.abs(Math.sin(t * 9 + c.fase)) * 0.05 * c.mov;
      c.cara.position.y = 1.5 + Math.sin(t * 2 + c.fase) * 0.02;
    }
  }

  // ═════════════════════════════════════════════════════════
  //  HUD (todo con textContent: los títulos vienen de la base)
  // ═════════════════════════════════════════════════════════
  function nodo(tag, cls, texto) { const n = document.createElement(tag); if (cls) n.className = cls; if (texto != null) n.textContent = texto; return n; }
  const hud = nodo('div', 'c3d-hud');
  const lugar = nodo('div', 'c3d-lugar');
  const lugarTxt = nodo('div', 'c3d-lugar-txt');
  const misLogros = nodo('div', 'c3d-mislogros');
  lugar.append(lugarTxt, misLogros);
  const mira = nodo('div', 'c3d-mira');
  const aviso = nodo('div', 'c3d-aviso');
  const avisoTitulo = nodo('div', 'c3d-aviso-titulo');
  const avisoSub = nodo('div', 'c3d-aviso-sub');
  aviso.append(avisoTitulo, avisoSub);
  const toast = nodo('div', 'c3d-toast');
  const minimapa = document.createElement('canvas');
  minimapa.className = 'c3d-minimapa'; minimapa.width = 340; minimapa.height = 340;
  minimapa.title = 'Tocá el mapa para agrandarlo';
  let mapaGrande = false;
  minimapa.addEventListener('click', (e) => { e.stopPropagation(); mapaGrande = !mapaGrande; minimapa.classList.toggle('grande', mapaGrande); hud.classList.toggle('mapa-grande', mapaGrande); });
  minimapa.addEventListener('touchstart', (e) => e.stopPropagation(), { passive: true });
  const botones = nodo('div', 'c3d-botones');
  const btnPista = nodo('button', 'c3d-btn', esTactil ? '🤖 Ayuda' : '🤖 Ayuda (H)');
  btnPista.title = 'Pedile ayuda a Bit';
  const btnPantalla = nodo('button', 'c3d-btn', '⛶');
  btnPista.type = btnPantalla.type = 'button';
  btnPantalla.title = 'Pantalla completa'; btnPantalla.setAttribute('aria-label', 'Pantalla completa');
  botones.append(btnPista, btnPantalla);
  const clic = nodo('div', 'c3d-clic', '🖱️ Hacé clic en la ciudad para jugar');
  const fundido = nodo('div', 'c3d-fundido');
  // Globo de Bit con preguntas: se abre con clic en Bit, la tecla H o el botón «Ayuda»
  const bitMenu = nodo('div', 'c3d-bit');
  const bitTexto = nodo('div', 'c3d-bit-texto');
  const bitOpciones = nodo('div', 'c3d-bit-opciones');
  const bitCerrar = nodo('button', 'c3d-bit-cerrar', '✕');
  bitCerrar.type = 'button'; bitCerrar.setAttribute('aria-label', 'Cerrar la ayuda');
  bitMenu.append(bitCerrar, nodo('div', 'c3d-bit-cara', '🤖'), bitTexto, bitOpciones);
  bitMenu.setAttribute('role', 'dialog'); bitMenu.setAttribute('aria-label', 'Ayuda de Bit');
  hud.append(lugar, mira, aviso, toast, minimapa, botones, clic, bitMenu);
  raiz.append(hud, fundido);
  const joy = nodo('div', 'c3d-joy'); const perilla = nodo('div', 'c3d-perilla'); joy.appendChild(perilla);
  const btnUsar = nodo('button', 'c3d-usar', 'Usar');
  btnUsar.type = 'button';
  if (esTactil) { raiz.append(joy, btnUsar); raiz.classList.add('c3d-tactil'); }
  function pintarMisLogros(hechas, xp) { misLogros.textContent = '✅ ' + hechas + '  ·  ⭐ ' + xp; }
  pintarMisLogros(datos.alumno ? datos.alumno.hechas || 0 : 0, datos.alumno ? datos.alumno.xp || 0 : 0);

  let toastHasta = 0, ultimoToast = '';
  function mostrarToast(txt, seg = 3.5) {
    if (txt === ultimoToast && performance.now() < toastHasta) return;
    ultimoToast = txt;
    toast.textContent = txt; toast.classList.add('on');
    toastHasta = performance.now() + seg * 1000;
  }

  // ═════════════════════════════════════════════════════════
  //  Zonas y jugador
  // ═════════════════════════════════════════════════════════
  const zonas = new Map();
  function zonaPorId(id) {
    if (zonas.has(id)) return zonas.get(id);
    let z = null;
    if (id === 'ciudad') z = crearCiudad();
    else {
      const tema = temas.find((t) => 't' + t.id === id);
      if (tema) z = crearCentro(tema);
    }
    if (z) zonas.set(id, z);
    return z;
  }
  const jugador = { x: 0, z: 0, yaw: 0, pitch: -0.05 };
  let Z = null, saliendo = false, cambiando = false, pistaHasta = 0, cercano = null, destinoPista = null;
  const destinoActual = () => destinoPista || Z.objetivo();
  const bitPos = new THREE.Vector3();

  function guardarEstado() {
    try { sessionStorage.setItem(CLAVE, JSON.stringify({ zona: Z.id, x: jugador.x, z: jugador.z, yaw: jugador.yaw, pitch: jugador.pitch })); } catch (e) { /* ok */ }
  }
  function entrarZona(z, pos) {
    Z = z;
    Object.assign(jugador, pos);
    Z.escena.add(bit, sombraBit, migas, grupoCompas);
    for (const c of compas.values()) quitarCompa(c);
    compas.clear();
    migas.count = 0; pistaHasta = 0; destinoPista = null; cerrarBit();
    bitPos.set(jugador.x + 1.5, 2.05, jugador.z - 2.6);
    resolverColisiones(jugador);
    lugarTxt.textContent = Z.titulo;
    clic.textContent = Z.id === 'ciudad' ? '🖱️ Hacé clic en la ciudad para jugar' : '🖱️ Hacé clic para seguir jugando';
    guardarEstado();
    enviarPresencia(true);
  }
  function irA(id, opciones = {}) {
    if (cambiando) return;
    const destino = zonaPorId(id);
    if (!destino) return;
    cambiando = true;
    fundido.classList.add('on');
    setTimeout(() => {
      let pos = destino.inicio;
      if (id === 'ciudad' && opciones.desdeTema != null) {
        const p = destino.puntos.find((q) => q.tema && q.tema.id === opciones.desdeTema);
        if (p) pos = { x: p.uso.x + p.frente.x * 0.6, z: p.uso.z + p.frente.z * 0.6, yaw: Math.atan2(-p.frente.x, -p.frente.z) };
      }
      entrarZona(destino, Object.assign({ pitch: -0.05 }, pos));
      if (id !== 'ciudad') mostrarToast('🤖 Bit: ¡Bienvenido a ' + destino.tema.titulo + '! Las computadoras con rombo naranja te esperan.', 4.5);
      setTimeout(() => { fundido.classList.remove('on'); cambiando = false; }, 60);
    }, 280);
  }
  function abrirLeccion(lec) {
    if (saliendo) return;
    saliendo = true;
    guardarEstado();
    if (document.pointerLockElement) document.exitPointerLock();
    raiz.classList.add('c3d-saliendo');
    mostrarToast('💻 Entrando a «' + lec.titulo + '»…', 5);
    setTimeout(() => { window.location.href = 'leccion.php?id=' + encodeURIComponent(lec.id); }, 450);
  }

  // Camino por el pasillo/avenida hasta un punto (para las migas de la pista)
  function camino(desde, p) {
    const pts = [new THREE.Vector2(desde.x, desde.z)];
    const mismaArea = p.area && Z.area(desde) === p.area;
    if (!mismaArea) {
      if (Math.abs(desde.x) > Z.pasillo + 0.2) pts.push(new THREE.Vector2(0, desde.z));
      if (p.entrada) pts.push(new THREE.Vector2(0, p.entrada.y), p.entrada.clone());
      else pts.push(new THREE.Vector2(0, p.uso.z));
    }
    pts.push(new THREE.Vector2(p.uso.x, p.uso.z));
    return pts;
  }
  const m4 = new THREE.Matrix4();
  const qMiga = new THREE.Quaternion().setFromEuler(new THREE.Euler(-Math.PI / 2, 0, 0));
  const vMiga = new THREE.Vector3(), sMiga = new THREE.Vector3();
  function actualizarMigas(t) {
    const p = destinoActual();
    if (!p || performance.now() > pistaHasta) { migas.count = 0; return; }
    const pts = camino(jugador, p);
    let n = 0;
    for (let i = 0; i < pts.length - 1 && n < MAX_MIGAS; i++) {
      const a = pts[i], b = pts[i + 1];
      const largo = a.distanceTo(b);
      for (let d = (i === 0 ? 1.0 : 0); d < largo && n < MAX_MIGAS; d += 0.8) {
        const f = d / largo;
        const s = 0.8 + 0.35 * Math.sin(t * 6 - (n * 0.5));
        m4.compose(vMiga.set(a.x + (b.x - a.x) * f, 0.035, a.y + (b.y - a.y) * f), qMiga, sMiga.set(s, s, s));
        migas.setMatrixAt(n++, m4);
      }
    }
    migas.count = n;
    migas.instanceMatrix.needsUpdate = true;
  }
  function pedirPista(destino) {
    destinoPista = destino || null;
    const p = destinoActual();
    if (!p) {
      mostrarToast(Z.id === 'ciudad' && temas.length ? '🤖 Bit: ¡Completaste todo lo que está abierto! 🎉 Volvé cuando tu docente abra algo nuevo.' : '🤖 Bit: Por ahora no hay actividades disponibles.');
      return;
    }
    pistaHasta = performance.now() + 12000;
    const msg = destino ? '¡Seguí las luces naranjas! Te llevo a «' + p.titulo.replace(/^[^\p{L}\d]+\s*/u, '') + '».'
      : p.tipo === 'salida' ? '¡Ya hiciste todo acá! Te llevo a la salida.'
      : p.tipo === 'puerta' ? '¡Seguí las luces naranjas! Te llevo al edificio «' + p.titulo + '».'
      : '¡Seguí las luces naranjas! Te llevo a «' + p.titulo + '».';
    mostrarToast('🤖 Bit: ' + msg, 4.5);
  }

  // ── Bit: ayudante que responde preguntas ──
  let bitAbierto = false;
  function pendientesCiudad() {
    const lista = [];
    temas.forEach((t) => {
      if (!t.abierto) return;
      (t.unidades || []).forEach((u) => (u.lecciones || []).forEach((l) => { if (l.estado === 'disponible') lista.push({ t, u, l }); }));
    });
    return lista;
  }
  function queHago() {
    if (Z.id === 'ciudad') {
      const pend = pendientesCiudad();
      if (!pend.length) return temas.length ? '¡Completaste todo lo que está abierto! 🎉 Cuando tu docente abra algo nuevo, va a aparecer en el tablero de la plaza.' : 'Todavía no hay módulos en tu curso.';
      const p = pend[0];
      return 'Tenés ' + pend.length + (pend.length === 1 ? ' tarea pendiente' : ' tareas pendientes') + '. La próxima está en el edificio «' + p.t.titulo + '»: «' + p.l.titulo + '». Las ves todas en el tablero 📋 de la plaza.';
    }
    const pc = Z.puntos.find((q) => q.tipo === 'pc' && q.estado === 'disponible');
    if (!pc) return '¡Ya hiciste todo lo disponible en este edificio! 🎉 Salí por la puerta verde para volver a la ciudad.';
    const n = Z.puntos.filter((q) => q.tipo === 'pc' && q.estado === 'disponible').length;
    return 'Te ' + (n === 1 ? 'falta 1 actividad' : 'faltan ' + n + ' actividades') + ' acá. La próxima es «' + pc.titulo + '», en la sala «' + pc.unidad.titulo + '». Buscá la computadora azul con el rombo naranja.';
  }
  function comoSeJuega() {
    return (esTactil
      ? 'Mové el joystick de la izquierda para caminar y deslizá el dedo a la derecha para mirar. '
      : 'Caminá con W A S D o las flechas, mirá con el mouse y corré con Shift. ')
      + 'Las puertas se abren solas cuando te acercás: entrá caminando. En las computadoras, ' + (esTactil ? 'tocá «Usar»' : 'presioná E') + ' para empezar la actividad. Tocá el minimapa para agrandarlo.';
  }
  function opcionesBit() {
    const ops = [
      ['🎯 ¿Qué tengo que hacer?', () => decirBit(queHago())],
      ['🧭 Llevame a la próxima tarea', () => { cerrarBit(); pedirPista(); }],
    ];
    if (Z.id === 'ciudad') {
      const punto = (ic) => Z.puntos.find((q) => q.icono === ic);
      ops.push(['🏆 Llevame al ranking', () => { cerrarBit(); pedirPista(punto('🏆')); }]);
      ops.push(['🎖️ Llevame a mi vitrina', () => { cerrarBit(); pedirPista(punto('🎖️')); }]);
      const juego = Z.puntos.find((q) => q.tipo === 'juego');
      if (juego) ops.push(['🛝 Llevame al parque de juegos', () => { cerrarBit(); pedirPista(juego); }]);
    } else {
      ops.push(['🏙️ ¿Cómo vuelvo a la ciudad?', () => { cerrarBit(); pedirPista(Z.puntos.find((q) => q.tipo === 'salida')); }]);
    }
    ops.push(['🎮 ¿Cómo se juega?', () => decirBit(comoSeJuega())]);
    return ops;
  }
  function decirBit(texto) { bitTexto.textContent = texto; }
  function abrirBit() {
    if (document.pointerLockElement) document.exitPointerLock();
    bitOpciones.replaceChildren(...opcionesBit().map(([txt, fn], i) => {
      const b = nodo('button', 'c3d-bit-op', (esTactil ? '' : (i + 1) + '. ') + txt);
      b.type = 'button';
      b.addEventListener('click', (e) => { e.stopPropagation(); fn(); });
      return b;
    }));
    decirBit('¡Hola! Soy Bit, tu ayudante. ¿En qué te ayudo?');
    bitMenu.classList.add('on');
    bitAbierto = true;
  }
  function cerrarBit() { bitMenu.classList.remove('on'); bitAbierto = false; }
  bitCerrar.addEventListener('click', (e) => { e.stopPropagation(); cerrarBit(); });
  bitMenu.addEventListener('touchstart', (e) => e.stopPropagation(), { passive: true });
  bitMenu.addEventListener('mousedown', (e) => e.stopPropagation());
  // Clic (o toque) sobre Bit en la escena
  const rayo = new THREE.Raycaster();
  const v2 = new THREE.Vector2();
  function tocaBit(clientX, clientY) {
    const r = lienzo.getBoundingClientRect();
    if (bloqueoPuntero) v2.set(0, 0);
    else v2.set(((clientX - r.left) / r.width) * 2 - 1, -((clientY - r.top) / r.height) * 2 + 1);
    rayo.setFromCamera(v2, camara);
    return rayo.intersectObject(bit, true).length > 0;
  }

  // Movimiento y colisiones
  function resolverColisiones(p) {
    if (!Z) return;
    for (let it = 0; it < 3; it++) {
      for (const s of Z.solidos) {
        if (!s.activo) continue;
        const cx = Math.max(s.x1, Math.min(p.x, s.x2));
        const cz = Math.max(s.z1, Math.min(p.z, s.z2));
        const dx = p.x - cx, dz = p.z - cz;
        const d2 = dx * dx + dz * dz;
        if (d2 < RADIO * RADIO) {
          if (s.mensaje) mostrarToast(s.mensaje);
          if (d2 > 1e-8) {
            const d = Math.sqrt(d2), emp = (RADIO - d) / d;
            p.x += dx * emp; p.z += dz * emp;
          } else {
            const izq = p.x - s.x1, der = s.x2 - p.x, atr = p.z - s.z1, del = s.z2 - p.z;
            const min = Math.min(izq, der, atr, del);
            if (min === izq) p.x = s.x1 - RADIO; else if (min === der) p.x = s.x2 + RADIO;
            else if (min === atr) p.z = s.z1 - RADIO; else p.z = s.z2 + RADIO;
          }
        }
      }
    }
  }

  function usar() {
    if (!cercano || saliendo || cambiando || cercano.corrediza) return;
    if (cercano.estado === 'bloqueada') {
      mostrarToast(cercano.tipo === 'puerta' ? '🔒 El módulo «' + cercano.titulo + '» todavía no está abierto para tu curso.' : '🔒 Esta computadora está bloqueada: terminá antes la actividad anterior de la sala.');
      return;
    }
    cercano.accion();
  }

  // ═════════════════════════════════════════════════════════
  //  Presencia: latido cada 2,5 s con la posición; respuesta con los compañeros
  // ═════════════════════════════════════════════════════════
  let ultimoLatido = 0, enviando = false;
  async function enviarPresencia(forzar) {
    if (!Z || enviando || !datos.csrf) return;
    if (!forzar && performance.now() - ultimoLatido < 2500) return;
    ultimoLatido = performance.now();
    enviando = true;
    const zonaEnviada = Z.id;
    try {
      const r = await fetch('api/presencia.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': datos.csrf },
        body: JSON.stringify({ zona: zonaEnviada, x: +jugador.x.toFixed(2), z: +jugador.z.toFixed(2), yaw: +jugador.yaw.toFixed(2) }),
      });
      if (!r.ok) return;
      const res = await r.json();
      if (!Z || Z.id !== zonaEnviada) return;      // cambió de zona mientras tanto
      actualizarCompas(Array.isArray(res.otros) ? res.otros : []);
      if (res.yo) pintarMisLogros(res.yo.hechas, res.yo.xp);
      if (Z.actualizarAdentro && res.zonas) Z.actualizarAdentro(res.zonas);
    } catch (e) { /* sin conexión: se reintenta en el próximo latido */ }
    finally { enviando = false; }
  }

  // ═════════════════════════════════════════════════════════
  //  Entrada: teclado, mouse, táctil
  // ═════════════════════════════════════════════════════════
  const teclas = {};
  const mov = { x: 0, z: 0 };
  const lienzo = renderer.domElement;
  let bloqueoPuntero = false;
  function panelVisible() { const p = document.getElementById('panel-centro'); return !!(p && p.classList.contains('active')); }
  function activo() { return bloqueoPuntero || document.activeElement === raiz || esTactil; }
  window.addEventListener('keydown', (e) => {
    if (!panelVisible() || !activo() || (e.target.closest && e.target.closest('input,textarea,select'))) return;
    teclas[e.code] = true;
    if (['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Space'].includes(e.code)) e.preventDefault();
    if (e.code === 'KeyE' || e.code === 'Enter') usar();
    if (e.code === 'KeyH') { if (bitAbierto) cerrarBit(); else abrirBit(); }
    if (bitAbierto && /^Digit[1-9]$/.test(e.code)) { const b = bitOpciones.children[+e.code.slice(5) - 1]; if (b) b.click(); }
    if (bitAbierto && e.code === 'Escape') cerrarBit();
  });
  window.addEventListener('keyup', (e) => { teclas[e.code] = false; });
  window.addEventListener('blur', () => { Object.keys(teclas).forEach((k) => { teclas[k] = false; }); });
  raiz.addEventListener('blur', () => { if (!bloqueoPuntero) Object.keys(teclas).forEach((k) => { teclas[k] = false; }); });
  function girar(dx, dy, sens) {
    jugador.yaw -= dx * sens;
    jugador.pitch = Math.max(-1.2, Math.min(1.2, jugador.pitch - dy * sens));
  }
  document.addEventListener('pointerlockchange', () => { bloqueoPuntero = document.pointerLockElement === lienzo; });
  document.addEventListener('mousemove', (e) => { if (bloqueoPuntero) girar(e.movementX, e.movementY, 0.0022); });
  let arrastre = null;
  lienzo.addEventListener('mousedown', (e) => { if (!bloqueoPuntero && !esTactil) arrastre = { x: e.clientX, y: e.clientY }; });
  window.addEventListener('mouseup', () => { arrastre = null; });
  window.addEventListener('mousemove', (e) => {
    if (!arrastre) return;
    girar(e.clientX - arrastre.x, e.clientY - arrastre.y, 0.004);
    arrastre = { x: e.clientX, y: e.clientY };
  });
  lienzo.addEventListener('click', (e) => {
    raiz.focus({ preventScroll: true });
    if (tocaBit(e.clientX, e.clientY)) { abrirBit(); return; }
    if (!bloqueoPuntero && !esTactil && lienzo.requestPointerLock) {
      try { const r = lienzo.requestPointerLock(); if (r && r.catch) r.catch(() => {}); } catch (e) { /* se mira arrastrando */ }
    }
    if (!sessionStorage.getItem('eq_ciudad_hola')) {
      try { sessionStorage.setItem('eq_ciudad_hola', '1'); } catch (e) { /* ok */ }
      mostrarToast('🤖 Bit: ¡Hola! Soy Bit. Cada edificio es un módulo: entrá al que tiene el rombo naranja. En la plaza están el ranking y tu vitrina de logros. Si necesitás ayuda, hacé clic en mí o tocá «Ayuda».', 7);
    }
  });
  const toques = {};
  raiz.addEventListener('touchstart', (e) => {
    for (const t of e.changedTouches) {
      if (t.target.closest('.c3d-btn,.c3d-usar,.c3d-bit,.c3d-minimapa')) continue;
      const r = raiz.getBoundingClientRect();
      const izquierda = t.clientX - r.left < r.width * 0.45;
      toques[t.identifier] = { tipo: izquierda ? 'joy' : 'mirar', x0: t.clientX, y0: t.clientY, x: t.clientX, y: t.clientY, t0: performance.now() };
      if (izquierda) { joy.style.left = (t.clientX - r.left - 60) + 'px'; joy.style.top = (t.clientY - r.top - 60) + 'px'; joy.classList.add('on'); }
    }
    if (!e.target.closest('.c3d-btn,.c3d-usar,.c3d-bit,.c3d-minimapa')) e.preventDefault();
  }, { passive: false });
  raiz.addEventListener('touchmove', (e) => {
    for (const t of e.changedTouches) {
      const q = toques[t.identifier];
      if (!q) continue;
      if (q.tipo === 'mirar') { girar(t.clientX - q.x, t.clientY - q.y, 0.006); q.x = t.clientX; q.y = t.clientY; }
      else {
        let dx = t.clientX - q.x0, dy = t.clientY - q.y0;
        const d = Math.hypot(dx, dy), max = 50;
        if (d > max) { dx *= max / d; dy *= max / d; }
        perilla.style.transform = `translate(${dx}px, ${dy}px)`;
        mov.x = dx / max; mov.z = dy / max;
      }
    }
    e.preventDefault();
  }, { passive: false });
  function finToque(e) {
    for (const t of e.changedTouches) {
      const q = toques[t.identifier];
      if (q && q.tipo === 'joy') { mov.x = mov.z = 0; perilla.style.transform = ''; joy.classList.remove('on'); }
      if (q && q.tipo === 'mirar' && performance.now() - q.t0 < 350 && Math.hypot(t.clientX - q.x0, t.clientY - q.y0) < 10 && tocaBit(t.clientX, t.clientY)) abrirBit();
      delete toques[t.identifier];
    }
  }
  raiz.addEventListener('touchend', finToque);
  raiz.addEventListener('touchcancel', finToque);
  btnUsar.addEventListener('click', usar);
  btnPista.addEventListener('click', (e) => { e.stopPropagation(); if (bitAbierto) cerrarBit(); else abrirBit(); });
  btnPantalla.addEventListener('click', (e) => {
    e.stopPropagation();
    if (document.fullscreenElement) document.exitFullscreen();
    else if (raiz.requestFullscreen) raiz.requestFullscreen().catch(() => {});
  });

  // ═════════════════════════════════════════════════════════
  //  Bucle principal
  // ═════════════════════════════════════════════════════════
  const reloj = { previo: performance.now(), elapsedTime: 0, getDelta() { const a = performance.now(); const d = (a - this.previo) / 1000; this.previo = a; this.elapsedTime += d; return d; } };
  let bucle = null, acumLed = 0, acumMigas = 0, bamboleo = 0;
  let medCuadros = 0, medTiempo = 0, medido = false;
  const v = new THREE.Vector3();

  function medirRendimiento(dtReal) {
    if (medido) return;
    medCuadros++;
    if (medCuadros <= 20) return;          // calentamiento: los primeros cuadros siempre van lentos
    medTiempo += dtReal;
    if (medTiempo < 4) return;
    medido = true;
    const fps = (medCuadros - 20) / medTiempo;
    if (fps < 24 && calidad !== 'baja') {
      calidad = 'baja';
      renderer.shadowMap.enabled = false;
      renderer.setPixelRatio(1);
      zonas.forEach((z) => z.escena.traverse((o) => { if (o.material) o.material.needsUpdate = true; }));
      ajustar();
      try { localStorage.setItem('eq_c3d_calidad', 'baja'); } catch (e) { /* ok */ }
    }
  }

  function paso() {
    bucle = null;
    if (!panelVisible() || document.hidden || !Z) return;
    const dtReal = reloj.getDelta();
    const dt = Math.min(0.1, dtReal);
    const t = reloj.elapsedTime;
    medirRendimiento(dtReal);

    let fx = mov.x, fz = mov.z;
    if (activo() && !cambiando) {
      if (teclas.KeyW || teclas.ArrowUp) fz -= 1;
      if (teclas.KeyS || teclas.ArrowDown) fz += 1;
      if (teclas.KeyA || teclas.ArrowLeft) fx -= 1;
      if (teclas.KeyD || teclas.ArrowRight) fx += 1;
    }
    const largo = Math.hypot(fx, fz);
    if (largo > 0.05 && !cambiando) {
      if (largo > 1) { fx /= largo; fz /= largo; }
      const vel = (teclas.ShiftLeft || teclas.ShiftRight) ? VEL_CORRER : VEL;
      const s = Math.sin(jugador.yaw), c = Math.cos(jugador.yaw);
      // En sub-pasos cortos para no atravesar paredes finas en PCs lentas
      const pasos = Math.max(1, Math.ceil(vel * dt / 0.15));
      for (let k = 0; k < pasos; k++) {
        jugador.x += (fx * c + fz * s) * vel * dt / pasos;
        jugador.z += (-fx * s + fz * c) * vel * dt / pasos;
        resolverColisiones(jugador);
      }
      bamboleo += dt * vel * 2.4;
    }
    camara.position.set(jugador.x, ALTO_OJOS + Math.sin(bamboleo) * 0.035, jugador.z);
    camara.rotation.set(jugador.pitch, jugador.yaw, 0);
    Z.sol.position.set(jugador.x + 8, 18, jugador.z + 6);
    Z.sol.target.position.set(jugador.x, 0, jugador.z);

    Z.animar(t, dt);
    animarCompas(t, dt);
    acumLed += dt;
    if (Z.leds && acumLed > 0.12) {
      acumLed = 0;
      const n = Z.leds.count;
      for (let k = 0; k < 40; k++) {
        const i = Math.floor(Math.random() * n);
        Z.leds.setColorAt(i, Math.random() < 0.3 ? LED_APAGADO : COLORES_LED[i % COLORES_LED.length]);
      }
      Z.leds.instanceColor.needsUpdate = true;
    }

    // Bit acompaña al jugador o vuela hasta el objetivo si se pidió pista
    if (destinoPista && performance.now() > pistaHasta) destinoPista = null;
    const obj = destinoActual();
    const conPista = obj && performance.now() < pistaHasta;
    if (conPista) v.set(obj.uso.x, obj.tipo === 'puerta' ? 3.2 : 2.2, obj.uso.z).addScaledVector(obj.frente, -0.9);
    else v.set(jugador.x - Math.sin(jugador.yaw) * 2.6 + Math.cos(jugador.yaw) * 1.5, 2.05, jugador.z - Math.cos(jugador.yaw) * 2.6 - Math.sin(jugador.yaw) * 1.5);
    bitPos.lerp(v, Math.min(1, dt * (conPista ? 1.4 : 2.2)));
    bit.position.set(bitPos.x, bitPos.y + Math.sin(t * 2.6) * 0.07, bitPos.z);
    bit.lookAt(camara.position.x, bit.position.y, camara.position.z);
    const parpadeo = (t % 3.2) < 0.12 ? 0.15 : 1;
    ojos.forEach((o) => { o.scale.y = parpadeo; });
    bolaAntena.material.emissiveIntensity = 0.8 + Math.sin(t * 5) * 0.5;
    sombraBit.position.set(bit.position.x, 0.02, bit.position.z);
    acumMigas += dt;
    if (acumMigas > 0.05) { acumMigas = 0; actualizarMigas(t); }

    // Puertas automáticas: se abren al acercarse y se entra (o sale) cruzando el umbral
    for (const p of Z.puntos) {
      if (!p.corrediza) continue;
      const d = Math.hypot(jugador.x - p.centro.x, jugador.z - p.centro.y);
      const bloqueada = p.estado === 'bloqueada';
      moverPuerta(p.corrediza, !bloqueada && d < 4.2 && !cambiando ? 1 : 0, dt);
      if (bloqueada && d < 1.4) mostrarToast('🔒 El módulo «' + p.titulo + '» todavía no está abierto para tu curso.');
      if (!bloqueada && !cambiando && !saliendo && p.corrediza.abierto > 0.6 && p.cruzando(jugador)) p.accion();
    }

    // Punto cercano (computadora o puerta)
    cercano = null;
    let mejor = Infinity;
    for (const p of Z.puntos) {
      const d = Math.hypot(jugador.x - p.uso.x, jugador.z - p.uso.z);
      if (d < p.alcance && d < mejor) { mejor = d; cercano = p; }
    }
    if (cercano) {
      const p = cercano;
      const accion = esTactil ? 'Tocá «Usar» para ' : 'Presioná E para ';
      if (p.tipo === 'pc') {
        avisoTitulo.textContent = (p.estado === 'bloqueada' ? '🔒 ' : '💻 ') + p.titulo;
        avisoSub.textContent = p.estado === 'bloqueada' ? 'Bloqueada: terminá antes la actividad anterior'
          : accion + (p.estado === 'completa' ? 'volver a jugar (mejor: ' + p.lec.pts + ' pts)' : 'empezar · ' + p.lec.xp + ' XP');
      } else if (p.tipo === 'puerta') {
        avisoTitulo.textContent = (p.estado === 'bloqueada' ? '🔒 ' : '🏢 ') + p.titulo;
        avisoSub.textContent = p.estado === 'bloqueada' ? 'Este módulo todavía no está abierto para tu curso'
          : 'Caminá hacia la puerta para entrar · ✅ ' + p.tema.hechas + '/' + p.tema.total + (p.adentro ? ' · 👥 ' + p.adentro + ' adentro' : '');
      } else if (p.tipo === 'juego') {
        avisoTitulo.textContent = '🛝 ' + p.titulo;
        avisoSub.textContent = p.url ? accion + 'jugar' : 'Próximamente: acá va a haber una actividad para jugar';
      } else if (p.tipo === 'info') {
        avisoTitulo.textContent = p.titulo;
        avisoSub.textContent = accion + p.verbo;
      } else {
        avisoTitulo.textContent = '🏙️ ' + p.titulo;
        avisoSub.textContent = 'Caminá hacia la puerta para volver a la ciudad';
      }
      aviso.className = 'c3d-aviso on ' + (p.estado === 'puerta' || p.estado === 'info' || p.estado === 'juego' ? 'disponible' : p.estado);
      btnUsar.classList.toggle('on', p.estado !== 'bloqueada' && !p.corrediza && !(p.tipo === 'juego' && !p.url));
    } else {
      aviso.className = 'c3d-aviso';
      btnUsar.classList.remove('on');
    }

    if (performance.now() > toastHasta) toast.classList.remove('on');
    clic.classList.toggle('on', !activo() && !cambiando);
    dibujarMinimapa(obj);
    enviarPresencia(false);
    if (Z.id === 'ciudad' && tableroRanking && tableroRanking.recargar) tableroRanking.recargar();

    renderer.render(Z.escena, camara);
    bucle = requestAnimationFrame(paso);
  }
  // Arranca el bucle si estaba detenido (el delta se reinicia para no «saltar» tras una pausa)
  function iniciarBucle() { if (!bucle) { reloj.getDelta(); bucle = requestAnimationFrame(paso); } }

  // Minimapa
  const mctx = minimapa.getContext('2d');
  function dibujarMinimapa(obj) {
    // Se dibuja en un espacio de 170×170 escalado al tamaño real del lienzo (nitidez)
    const w = 170, h = 170, esc = Z.escalaMapa * 2.2 * (mapaGrande ? 0.55 : 1);
    const aMapa = (x, z) => [w / 2 + (x - jugador.x) * esc, h / 2 + (z - jugador.z) * esc];
    mctx.setTransform(minimapa.width / w, 0, 0, minimapa.height / h, 0, 0);
    mctx.clearRect(0, 0, w, h);
    mctx.save();
    mctx.beginPath(); mctx.arc(w / 2, h / 2, w / 2 - 2, 0, Math.PI * 2); mctx.clip();
    mctx.fillStyle = Z.id === 'ciudad' ? 'rgba(190,230,170,0.95)' : 'rgba(255,248,235,0.92)'; mctx.fillRect(0, 0, w, h);
    for (const r of Z.mapa) {
      const [a1, b1] = aMapa(r.x1, r.z1), [a2, b2] = aMapa(r.x2, r.z2);
      mctx.fillStyle = r.color;
      if (r.redondo) { mctx.beginPath(); mctx.ellipse((a1 + a2) / 2, (b1 + b2) / 2, Math.abs(a2 - a1) / 2, Math.abs(b2 - b1) / 2, 0, 0, Math.PI * 2); mctx.fill(); }
      else mctx.fillRect(Math.min(a1, a2), Math.min(b1, b2), Math.abs(a2 - a1), Math.abs(b2 - b1));
    }
    // Nombres de los módulos (edificios) o de las unidades (salas)
    mctx.textAlign = 'center'; mctx.textBaseline = 'middle'; mctx.lineJoin = 'round';
    mctx.font = `900 ${mapaGrande ? 7.5 : 9}px ${FUENTE}`;
    for (const r of Z.mapa) {
      if (!r.etiqueta) continue;
      const [a1, b1] = aMapa(r.x1, r.z1), [a2, b2] = aMapa(r.x2, r.z2);
      const cx = (a1 + a2) / 2, cy = (b1 + b2) / 2;
      if (cx < -40 || cx > w + 40 || cy < -20 || cy > h + 20) continue;
      const lineas = envolver(mctx, r.etiqueta, Math.max(80, Math.abs(a2 - a1) + 16), 2);
      const alto = mapaGrande ? 8.5 : 10;
      lineas.forEach((l, i) => {
        const y = cy + (i - (lineas.length - 1) / 2) * alto;
        mctx.lineWidth = 3; mctx.strokeStyle = 'rgba(255,255,255,0.95)'; mctx.strokeText(l, cx, y);
        mctx.fillStyle = '#263238'; mctx.fillText(l, cx, y);
      });
    }
    for (const p of Z.puntos) {
      const [x, z] = aMapa(p.uso.x, p.uso.z);
      if (p.icono) { mctx.font = `${mapaGrande ? 9 : 11}px ${EMOJI}`; mctx.fillStyle = '#000'; mctx.fillText(p.icono, x, z); continue; }
      mctx.fillStyle = p.estado === 'completa' ? '#2e7d32' : p.estado === 'disponible' ? '#ff9100' : p.estado === 'puerta' ? '#1565c0' : p.estado === 'info' ? '#8e24aa' : p.estado === 'juego' ? '#00897b' : '#78909c';
      mctx.beginPath(); mctx.arc(x, z, p === obj ? 5 : 3.2, 0, Math.PI * 2); mctx.fill();
    }
    mctx.fillStyle = '#ab47bc';
    for (const c of compas.values()) { const [x, z] = aMapa(c.g.position.x, c.g.position.z); mctx.beginPath(); mctx.arc(x, z, 3, 0, Math.PI * 2); mctx.fill(); }
    mctx.translate(w / 2, h / 2); mctx.rotate(-jugador.yaw);
    mctx.fillStyle = '#1565c0';
    mctx.beginPath(); mctx.moveTo(0, -8); mctx.lineTo(6, 6); mctx.lineTo(0, 3); mctx.lineTo(-6, 6); mctx.closePath(); mctx.fill();
    mctx.restore();
    mctx.strokeStyle = 'rgba(255,255,255,0.9)'; mctx.lineWidth = 3;
    mctx.beginPath(); mctx.arc(w / 2, h / 2, w / 2 - 2, 0, Math.PI * 2); mctx.stroke();
  }

  // Tamaño y visibilidad
  function ajustar() {
    const w = raiz.clientWidth || 800, h = raiz.clientHeight || 500;
    renderer.setSize(w, h, false);
    lienzo.style.width = '100%'; lienzo.style.height = '100%';
    camara.aspect = w / h; camara.updateProjectionMatrix();
  }
  new ResizeObserver(ajustar).observe(raiz);
  ajustar();
  document.addEventListener('eq:panel', (e) => {
    if (e.detail === 'centro') { ajustar(); iniciarBucle(); }
    else if (document.pointerLockElement === lienzo) document.exitPointerLock();
  });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) iniciarBucle(); });
  window.addEventListener('pageshow', () => { saliendo = false; raiz.classList.remove('c3d-saliendo'); });

  // ── Arranque: retomar donde estaba (al volver de una lección) o empezar en la ciudad ──
  let estado = null;
  try { estado = JSON.parse(sessionStorage.getItem(CLAVE) || 'null'); } catch (e) { /* sin estado */ }
  const zonaInicial = (estado && Number.isFinite(estado.x) && zonaPorId(estado.zona)) || zonaPorId('ciudad');
  entrarZona(zonaInicial, (estado && zonaInicial.id === estado.zona)
    ? { x: estado.x, z: estado.z, yaw: estado.yaw || 0, pitch: estado.pitch || -0.05 }
    : Object.assign({ pitch: -0.05 }, zonaInicial.inicio));
  iniciarBucle();
  window.__ciudad3d = { jugador, usar, pedirPista, irA, renderer, camara, bit, get zona() { return Z; }, get calidad() { return calidad; }, compas };
}
