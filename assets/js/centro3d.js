// Centro de Informática 3D — vista en primera persona del mapa de lecciones.
// Cada unidad del tema es una sala; cada lección, una computadora. Los estados
// (bloqueada / disponible / completa) los calcula index.php con la misma lógica del mapa.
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
    console.error('[Centro 3D]', e);
    const c = document.getElementById('c3d-cargando');
    if (c) c.textContent = 'No se pudo abrir el centro 3D en este equipo. Usá el mapa clásico.';
  }
}

function iniciar(raiz, datos) {
  // ── Paleta «de película animada»: colores cálidos, saturados y suaves ──
  const PALETA = ['#4fc3f7', '#ffb74d', '#81c784', '#ba68c8', '#f06292', '#4db6ac', '#ffd54f', '#7986cb'];
  const C = {
    piso: '#f3dcc0', pasillo: '#5fb7b0', pared: '#fff4e3', zocalo: '#ffcf9e', techo: '#fffaf2',
    rack: '#2f3d5c', rackFrente: '#3c4d73', escritorio: '#fdfdfd', pata: '#ff8a5b', monitor: '#eef1f6',
    cielo: '#cfeaff',
  };
  const ALTO_OJOS = 1.6, RADIO = 0.33, VEL = 3.0, VEL_CORRER = 5.2;
  const ANCHO_PASILLO = 6, ANCHO_SALA = 12, LARGO_SALA = 13, Z_LOBBY_FIN = -1, ANCHO_EDIF = ANCHO_PASILLO / 2 + ANCHO_SALA;
  const esTactil = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  // Calidad: «alta» con sombras; «baja» sin sombras y con menos píxeles (PCs lentas).
  let calidad = 'alta';
  try { calidad = localStorage.getItem('eq_c3d_calidad') || (esTactil ? 'baja' : 'alta'); } catch (e) { /* alta */ }

  const unidades = Array.isArray(datos.unidades) ? datos.unidades : [];
  const temaId = datos.tema ? datos.tema.id : 0;
  const claveSesion = 'eq_centro_' + temaId;

  // ── Renderer, escena, cámara ──────────────────────────────
  const renderer = new THREE.WebGLRenderer({ antialias: true, powerPreference: 'high-performance' });
  renderer.setPixelRatio(calidad === 'baja' ? 1 : Math.min(window.devicePixelRatio || 1, 1.5));
  renderer.outputColorSpace = THREE.SRGBColorSpace;
  renderer.toneMapping = THREE.ACESFilmicToneMapping;
  renderer.toneMappingExposure = 1.08;
  renderer.shadowMap.enabled = calidad !== 'baja';
  renderer.shadowMap.type = THREE.PCFShadowMap;
  renderer.domElement.className = 'c3d-canvas';
  renderer.domElement.setAttribute('aria-label', 'Centro de informática en 3D');
  raiz.appendChild(renderer.domElement);
  const cargando = document.getElementById('c3d-cargando');
  if (cargando) cargando.remove();

  const escena = new THREE.Scene();
  escena.background = new THREE.Color(C.cielo);
  escena.fog = new THREE.Fog(C.cielo, 22, 70);
  const camara = new THREE.PerspectiveCamera(70, 1, 0.05, 200);
  camara.rotation.order = 'YXZ';

  escena.add(new THREE.HemisphereLight('#e3f2ff', '#f4d2a8', 1.35));
  const sol = new THREE.DirectionalLight('#fff1d6', 1.9);
  sol.position.set(8, 18, 6);
  sol.castShadow = true;
  sol.shadow.mapSize.set(2048, 2048);
  Object.assign(sol.shadow.camera, { left: -16, right: 16, top: 16, bottom: -16, near: 1, far: 50 });
  sol.shadow.bias = -0.0006;
  sol.shadow.normalBias = 0.03;
  escena.add(sol, sol.target);

  // ── Utilidades de geometría y texturas ───────────────────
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
  function caja(w, h, d, r, color, x, y, z, padre, opts) {
    const m = new THREE.Mesh(geoCaja(w, h, d, r), typeof color === 'string' ? mat(color, opts) : color);
    m.position.set(x, y, z);
    m.castShadow = true;
    m.receiveShadow = true;
    (padre || escena).add(m);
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
    if (lineas.length > maxLineas) { lineas.length = maxLineas; lineas[maxLineas - 1] = lineas[maxLineas - 1].replace(/\s*\S*$/, '') + '…'; }
    return lineas;
  }
  const FUENTE = '"Nunito","Segoe UI",system-ui,sans-serif';
  const EMOJI = '"Segoe UI Emoji","Apple Color Emoji","Noto Color Emoji",sans-serif';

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
  const texCielo = texturaCanvas(512, 256, (ctx, w, h) => {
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

  // ── Colisiones (cajas alineadas a los ejes en el plano XZ) ─
  const solidos = [];
  function solido(x1, z1, x2, z2, extra) {
    const s = Object.assign({ x1: Math.min(x1, x2), x2: Math.max(x1, x2), z1: Math.min(z1, z2), z2: Math.max(z1, z2), activo: true }, extra || {});
    solidos.push(s);
    return s;
  }

  // ── Disposición: recepción + pasillo + salas a los lados ──
  const nSalas = Math.max(1, unidades.length);
  const filas = Math.ceil(nSalas / 2);
  const zFin = Z_LOBBY_FIN - filas * LARGO_SALA - 3;
  const zIni = 12;
  const largoTotal = zIni - zFin;
  const centroZ = (zIni + zFin) / 2;

  // Piso, techo y paredes exteriores
  const piso = new THREE.Mesh(new THREE.PlaneGeometry(ANCHO_EDIF * 2, largoTotal), new THREE.MeshStandardMaterial({ map: texPiso, roughness: 0.75 }));
  texPiso.repeat.set(ANCHO_EDIF / 2, largoTotal / 4);
  piso.rotation.x = -Math.PI / 2; piso.position.set(0, 0, centroZ); piso.receiveShadow = true;
  escena.add(piso);
  const alfombra = new THREE.Mesh(new THREE.PlaneGeometry(ANCHO_PASILLO - 1.2, zIni - zFin - 6), mat(C.pasillo, { roughness: 0.95 }));
  alfombra.rotation.x = -Math.PI / 2; alfombra.position.set(0, 0.01, (Z_LOBBY_FIN + 2 + zFin) / 2 - 1); alfombra.receiveShadow = true;
  escena.add(alfombra);
  const matLinea = new THREE.MeshBasicMaterial({ color: '#e0fffb' });
  for (let z = Z_LOBBY_FIN; z > zFin + 2; z -= 2.4) {
    const linea = new THREE.Mesh(new THREE.PlaneGeometry(0.16, 1.1), matLinea);
    linea.rotation.x = -Math.PI / 2; linea.position.set(0, 0.02, z); escena.add(linea);
  }
  const techo = new THREE.Mesh(new THREE.PlaneGeometry(ANCHO_EDIF * 2, largoTotal), mat(C.techo, { side: THREE.DoubleSide, emissive: '#fff1dc', emissiveIntensity: 0.55 }));
  techo.rotation.x = Math.PI / 2; techo.position.set(0, 4.4, centroZ);
  escena.add(techo);
  for (let z = zIni - 3; z > zFin + 1; z -= 4) {
    for (const x of [-9, 0, 9]) {
      const panel = caja(2.2, 0.08, 0.9, 0.04, '#ffffff', x, 4.36, z, null, { emissive: '#fff6e0', emissiveIntensity: 1.2 });
      panel.castShadow = false;
    }
  }
  // Paredes exteriores con ventanales al cielo
  function pared(x1, z1, x2, z2, alto = 4.4) {
    const largo = Math.hypot(x2 - x1, z2 - z1);
    const m = caja(largo, alto, 0.3, 0, C.pared, (x1 + x2) / 2, alto / 2, (z1 + z2) / 2);
    m.rotation.y = -Math.atan2(z2 - z1, x2 - x1);
    caja(largo, 0.3, 0.36, 0, C.zocalo, (x1 + x2) / 2, 0.15, (z1 + z2) / 2).rotation.y = m.rotation.y;
    solido(x1 - 0.2, z1 - 0.2, x2 + 0.2, z2 + 0.2);
    return m;
  }
  pared(-ANCHO_EDIF, zIni, ANCHO_EDIF, zIni);
  pared(-ANCHO_EDIF, zFin, ANCHO_EDIF, zFin);
  pared(-ANCHO_EDIF, zFin, -ANCHO_EDIF, zIni);
  pared(ANCHO_EDIF, zFin, ANCHO_EDIF, zIni);
  const matVentana = new THREE.MeshBasicMaterial({ map: texCielo, fog: false });
  function ventana(x, z, rotY, ancho) {
    const g = new THREE.Group();
    const vidrio = new THREE.Mesh(new THREE.PlaneGeometry(ancho, 2.1), matVentana);
    g.add(vidrio);
    caja(ancho + 0.2, 0.14, 0.14, 0.05, '#ffffff', 0, 1.1, 0.02, g);
    caja(ancho + 0.2, 0.14, 0.14, 0.05, '#ffffff', 0, -1.1, 0.02, g);
    caja(0.1, 2.1, 0.12, 0.04, '#ffffff', 0, 0, 0.02, g);
    g.position.set(x, 2.3, z); g.rotation.y = rotY;
    escena.add(g);
  }
  ventana(0, zFin + 0.17, 0, 5);
  ventana(-8, zIni - 0.17, Math.PI, 5);
  ventana(8, zIni - 0.17, Math.PI, 5);

  // ── Carteles con texto (texturas de canvas) ──────────────
  function cartel(ancho, alto, dibujar, x, y, z, rotY, padre) {
    const tex = texturaCanvas(Math.round(ancho * 220), Math.round(alto * 220), dibujar);
    const g = new THREE.Group();
    caja(ancho + 0.16, alto + 0.16, 0.1, 0.06, '#ffffff', 0, 0, -0.06, g);
    const plano = new THREE.Mesh(new THREE.PlaneGeometry(ancho, alto), new THREE.MeshBasicMaterial({ map: tex, toneMapped: false }));
    plano.position.z = 0.002;
    g.add(plano);
    g.position.set(x, y, z); g.rotation.y = rotY || 0;
    (padre || escena).add(g);
    return g;
  }

  // ── Recepción ─────────────────────────────────────────────
  const tituloTema = datos.tema ? datos.tema.titulo : 'Lecciones';
  cartel(6.4, 1.3, (ctx, w, h) => {
    const g = ctx.createLinearGradient(0, 0, w, 0);
    g.addColorStop(0, '#1e88e5'); g.addColorStop(1, '#00bfa5');
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    ctx.fillStyle = '#fff'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.font = `900 ${h * 0.3}px ${FUENTE}`;
    ctx.fillText('Centro de Informática', w / 2, h * 0.36);
    ctx.font = `700 ${h * 0.2}px ${FUENTE}`;
    ctx.fillText(tituloTema, w / 2, h * 0.74);
  }, 0, 3.45, Z_LOBBY_FIN + 0.6, 0);
  // Mostrador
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
  solido(6.7, 5.7, 8.3, 7.3);

  // Plantas y sillones para dar vida
  function planta(x, z, escala = 1) {
    const g = new THREE.Group();
    caja(0.6, 0.55, 0.6, 0.18, '#ff7043', 0, 0.28, 0, g);
    const hoja = mat('#66bb6a', { roughness: 0.7 });
    [[0, 0.95, 0, 0.42], [0.22, 1.25, 0.1, 0.32], [-0.2, 1.2, -0.12, 0.3], [0.05, 1.5, -0.05, 0.26]].forEach(([px, py, pz, r]) => {
      const s = new THREE.Mesh(new THREE.SphereGeometry(r, 14, 10), hoja);
      s.position.set(px, py, pz); s.castShadow = true; g.add(s);
    });
    g.scale.setScalar(escala);
    g.position.set(x, 0, z);
    escena.add(g);
    solido(x - 0.4 * escala, z - 0.4 * escala, x + 0.4 * escala, z + 0.4 * escala);
  }
  function sillon(x, z, rotY, color) {
    const g = new THREE.Group();
    caja(2.0, 0.45, 0.9, 0.2, color, 0, 0.35, 0, g);
    caja(2.0, 0.7, 0.3, 0.15, color, 0, 0.75, -0.35, g);
    caja(0.3, 0.55, 0.9, 0.14, color, -0.95, 0.55, 0, g);
    caja(0.3, 0.55, 0.9, 0.14, color, 0.95, 0.55, 0, g);
    g.position.set(x, 0, z); g.rotation.y = rotY;
    escena.add(g);
    const horiz = Math.abs(Math.sin(rotY)) < 0.5;
    solido(x - (horiz ? 1.15 : 0.6), z - (horiz ? 0.6 : 1.15), x + (horiz ? 1.15 : 0.6), z + (horiz ? 0.6 : 1.15));
  }
  planta(-14, 11, 1.2); planta(14, 11, 1.2); planta(-4, 0.2); planta(4, 0.2);
  sillon(12.8, 2.6, -Math.PI / 2, '#7e57c2');
  sillon(-12.8, 2.6, Math.PI / 2, '#26a69a');

  // ── Racks de servidores con luces (InstancedMesh) ────────
  const posLeds = [];
  const matRack = mat(C.rack, { roughness: 0.45, metalness: 0.2 });
  const matFrente = new THREE.MeshStandardMaterial({ map: texRack, roughness: 0.5 });
  function rack(x, z, rotY) {
    const g = new THREE.Group();
    caja(0.95, 2.35, 1.0, 0.08, matRack, 0, 1.175, 0, g);
    const frente = new THREE.Mesh(new THREE.PlaneGeometry(0.8, 2.15), matFrente);
    frente.position.set(0, 1.2, 0.505); g.add(frente);
    caja(0.98, 0.08, 1.02, 0.03, '#ffb74d', 0, 2.37, 0, g, { emissive: '#ff9800', emissiveIntensity: 0.25 });
    g.position.set(x, 0, z); g.rotation.y = rotY;
    escena.add(g);
    g.updateMatrixWorld();
    for (let fila = 0; fila < 9; fila++) for (let col = 0; col < 2; col++) {
      const p = new THREE.Vector3(0.28 + col * 0.06, 0.32 + fila * 0.22, 0.52).applyMatrix4(g.matrixWorld);
      posLeds.push(p);
    }
  }

  // ── Personaje guía «Bit» ─────────────────────────────────
  const bit = new THREE.Group();
  const cuerpoBit = new THREE.Mesh(new THREE.SphereGeometry(0.3, 32, 24), mat('#ffffff', { roughness: 0.25 }));
  cuerpoBit.scale.set(1, 1.08, 0.95); cuerpoBit.castShadow = true; bit.add(cuerpoBit);
  caja(0.36, 0.2, 0.1, 0.07, '#18233b', 0, 0.05, 0.25, bit, { roughness: 0.2 });
  const matOjo = new THREE.MeshStandardMaterial({ color: '#80deea', emissive: '#18ffff', emissiveIntensity: 1.6 });
  const ojos = [-0.08, 0.08].map((x) => { const o = new THREE.Mesh(new THREE.CapsuleGeometry(0.028, 0.05, 4, 10), matOjo); o.position.set(x, 0.05, 0.31); bit.add(o); return o; });
  const antena = new THREE.Mesh(new THREE.CylinderGeometry(0.012, 0.012, 0.18), mat('#90a4ae'));
  antena.position.y = 0.38; bit.add(antena);
  const bolaAntena = new THREE.Mesh(new THREE.SphereGeometry(0.05, 16, 12), new THREE.MeshStandardMaterial({ color: '#ff9800', emissive: '#ff6d00', emissiveIntensity: 1.2 }));
  bolaAntena.position.y = 0.49; bit.add(bolaAntena);
  [-0.31, 0.31].forEach((x) => { const b = new THREE.Mesh(new THREE.SphereGeometry(0.07, 16, 12), mat('#4fc3f7', { roughness: 0.3 })); b.position.set(x, -0.04, 0.02); b.castShadow = true; bit.add(b); });
  escena.add(bit);
  const sombraBit = new THREE.Mesh(new THREE.PlaneGeometry(0.8, 0.8), new THREE.MeshBasicMaterial({ map: texSombra, transparent: true, depthWrite: false }));
  sombraBit.rotation.x = -Math.PI / 2; escena.add(sombraBit);

  // ── Salas (unidades) y computadoras (lecciones) ──────────
  const computadoras = [];
  const salas = [];
  const matMarcador = new THREE.MeshStandardMaterial({ color: '#ffa726', emissive: '#ff9100', emissiveIntensity: 0.9, roughness: 0.3 });
  const matMarcadorOk = new THREE.MeshStandardMaterial({ color: '#69f0ae', emissive: '#00c853', emissiveIntensity: 0.7, roughness: 0.3 });
  const geoMarcador = new THREE.OctahedronGeometry(0.16, 0);

  function dibujarPantalla(lec, ctx, w, h, brillo = 1) {
    const est = lec.estado;
    const g = ctx.createLinearGradient(0, 0, w, h);
    if (est === 'completa') { g.addColorStop(0, '#2e7d32'); g.addColorStop(1, '#66bb6a'); }
    else if (est === 'disponible') { g.addColorStop(0, '#1565c0'); g.addColorStop(1, '#26c6da'); }
    else { g.addColorStop(0, '#37474f'); g.addColorStop(1, '#1c262b'); }
    ctx.fillStyle = g; ctx.fillRect(0, 0, w, h);
    if (brillo !== 1) { ctx.fillStyle = `rgba(255,255,255,${(brillo - 1) * 0.6})`; ctx.fillRect(0, 0, w, h); }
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

  function computadora(lec, unidad, x, z, rotY, colorSala) {
    const g = new THREE.Group();
    // Escritorio
    caja(1.7, 0.08, 0.85, 0.04, C.escritorio, 0, 0.78, 0, g);
    caja(0.08, 0.74, 0.75, 0.03, C.pata, -0.78, 0.37, 0, g);
    caja(0.08, 0.74, 0.75, 0.03, C.pata, 0.78, 0.37, 0, g);
    caja(1.5, 0.3, 0.04, 0.02, C.pata, 0, 0.58, -0.36, g);
    // Monitor redondeado y simpático
    caja(1.0, 0.7, 0.14, 0.07, C.monitor, 0, 1.3, -0.18, g, { roughness: 0.35 });
    caja(0.12, 0.3, 0.08, 0.03, C.monitor, 0, 0.95, -0.24, g);
    caja(0.42, 0.04, 0.26, 0.02, C.monitor, 0, 0.83, -0.22, g);
    const cv = document.createElement('canvas');
    cv.width = 512; cv.height = 330;
    const ctx = cv.getContext('2d');
    dibujarPantalla(lec, ctx, cv.width, cv.height);
    const tex = new THREE.CanvasTexture(cv);
    tex.colorSpace = THREE.SRGBColorSpace; tex.anisotropy = 4;
    const pantalla = new THREE.Mesh(new THREE.PlaneGeometry(0.88, 0.57), new THREE.MeshBasicMaterial({ map: tex, toneMapped: false }));
    pantalla.position.set(0, 1.31, -0.105);
    g.add(pantalla);
    // Teclado, mouse y taza
    caja(0.62, 0.035, 0.2, 0.015, '#cfd8dc', 0, 0.84, 0.12, g);
    caja(0.08, 0.035, 0.12, 0.03, '#cfd8dc', 0.45, 0.84, 0.14, g);
    const taza = new THREE.Mesh(new THREE.CylinderGeometry(0.05, 0.045, 0.11, 16), mat(colorSala));
    taza.position.set(-0.62, 0.88, -0.05); taza.castShadow = true; g.add(taza);
    // Silla de costado (para que se pueda llegar a la pantalla)
    const silla = new THREE.Group();
    caja(0.55, 0.1, 0.55, 0.05, colorSala, 0, 0.5, 0, silla);
    caja(0.55, 0.6, 0.1, 0.05, colorSala, 0, 0.85, -0.25, silla);
    const poste = new THREE.Mesh(new THREE.CylinderGeometry(0.035, 0.035, 0.42), mat('#90a4ae'));
    poste.position.y = 0.24; silla.add(poste);
    caja(0.5, 0.05, 0.5, 0.025, '#607d8b', 0, 0.03, 0, silla);
    silla.position.set(1.15, 0, 0.35); silla.rotation.y = -0.9;
    g.add(silla);

    // Marcador flotante y resplandor
    let marcador = null, resplandor = null;
    if (lec.estado !== 'bloqueada') {
      marcador = new THREE.Mesh(geoMarcador, lec.estado === 'completa' ? matMarcadorOk : matMarcador);
      marcador.position.set(0, 2.05, -0.18);
      marcador.scale.setScalar(lec.estado === 'completa' ? 0.7 : 1);
      g.add(marcador);
      resplandor = new THREE.Sprite(new THREE.SpriteMaterial({ map: texResplandor, color: lec.estado === 'completa' ? '#69f0ae' : '#4fc3f7', transparent: true, opacity: lec.estado === 'completa' ? 0.25 : 0.55, depthWrite: false, blending: THREE.AdditiveBlending }));
      resplandor.scale.set(1.8, 1.4, 1); resplandor.position.set(0, 1.31, -0.05);
      g.add(resplandor);
    } else {
      const led = new THREE.Mesh(new THREE.SphereGeometry(0.025, 10, 8), new THREE.MeshBasicMaterial({ color: '#ff5252' }));
      led.position.set(0.42, 1.0, -0.1); g.add(led);
    }

    g.position.set(x, 0, z); g.rotation.y = rotY;
    escena.add(g);
    // Colisión del escritorio (orientado de frente o de costado)
    const giro = Math.abs(Math.sin(rotY)) > 0.5;
    const mx = giro ? 0.48 : 0.9, mz = giro ? 0.9 : 0.48;
    solido(x - mx, z - mz, x + mx, z + mz);
    // Punto desde donde se usa: frente a la pantalla
    const frente = new THREE.Vector3(Math.sin(rotY), 0, Math.cos(rotY));
    const pc = { lec, unidad, grupo: g, pantalla, tex, ctx, cv, marcador, resplandor, fase: Math.random() * 6,
      uso: new THREE.Vector3(x, 0, z).addScaledVector(frente, 1.05), frente };
    computadoras.push(pc);
    return pc;
  }

  function salaUnidad(u, i) {
    const lado = i % 2 === 0 ? -1 : 1;              // izquierda / derecha del pasillo
    const fila = Math.floor(i / 2);
    const zA = Z_LOBBY_FIN - fila * LARGO_SALA;     // borde cercano a la recepción
    const zB = zA - LARGO_SALA;
    const xIn = lado * (ANCHO_PASILLO / 2);          // borde sobre el pasillo
    const xOut = lado * ANCHO_EDIF;                  // pared exterior
    const color = PALETA[i % PALETA.length];
    const zc = (zA + zB) / 2;

    // Alfombra de color de la sala
    const alf = new THREE.Mesh(new THREE.PlaneGeometry(ANCHO_SALA - 1.6, LARGO_SALA - 3.4), mat(color, { roughness: 0.95 }));
    alf.rotation.x = -Math.PI / 2; alf.position.set((xIn + xOut) / 2, 0.012, zc); alf.receiveShadow = true;
    alf.material = alf.material.clone(); alf.material.color.lerp(new THREE.Color('#ffffff'), 0.45);
    escena.add(alf);

    // Paredes de servidores entre salas (dejan pasar por el pasillo)
    for (const zr of [zA - 0.55, zB + 0.55]) {
      for (let k = 0; k < 10; k++) {
        const xr = xOut - lado * (0.8 + k * 1.0);
        if (Math.abs(xr) < ANCHO_PASILLO / 2 + 0.9) break;
        rack(xr, zr, zr === zA - 0.55 ? Math.PI : 0);
      }
      const xMin = Math.min(xOut, xIn + lado * 0.9), xMax = Math.max(xOut, xIn + lado * 0.9);
      solido(xMin, zr - 0.55, xMax, zr + 0.55);
    }
    // Ventanal en la pared exterior
    ventana(xOut - lado * 0.17, zc, lado < 0 ? Math.PI / 2 : -Math.PI / 2, 6);

    // Cartel de la sala, colgado sobre la entrada y mirando al pasillo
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

    // Computadoras en grilla, con la pantalla mirando al pasillo
    const n = lecs.length;
    const cols = Math.min(3, Math.max(1, Math.ceil(n / 3)));
    const porCol = Math.ceil(n / cols);
    const rotY = lado < 0 ? Math.PI / 2 : -Math.PI / 2;
    lecs.forEach((lec, j) => {
      const col = Math.floor(j / porCol), pos = j % porCol;
      const x = xIn + lado * (2.6 + col * 3.1);
      const paso = Math.min(3.0, (LARGO_SALA - 3.4) / Math.max(1, porCol));
      // Orden de lectura de izquierda a derecha mirando las pantallas desde el pasillo
      const z = lado < 0 ? zA - 1.9 - paso / 2 - pos * paso : zB + 1.9 + paso / 2 + pos * paso;
      computadora(lec, u, x, z, rotY, color);
    });

    // Barrera si la sala no se puede usar
    let barrera = null;
    if (u.estado === 'bloqueada' || u.estado === 'inactiva' || (u.estado === 'cerrada')) {
      const largo = LARGO_SALA - 1.1;
      const campo = new THREE.Mesh(new THREE.PlaneGeometry(largo, 3.2), new THREE.MeshBasicMaterial({ color: '#ff5252', transparent: true, opacity: 0.22, side: THREE.DoubleSide, depthWrite: false }));
      campo.position.set(xIn + lado * 0.15, 1.6, zc); campo.rotation.y = Math.PI / 2;
      escena.add(campo);
      for (const zz of [zA - 0.55, zB + 0.55]) caja(0.25, 3.3, 0.25, 0.1, '#ff8a80', xIn + lado * 0.15, 1.65, zz, null, { emissive: '#ff1744', emissiveIntensity: 0.5 });
      barrera = solido(xIn - 0.12 + lado * 0.15, zB, xIn + 0.12 + lado * 0.15, zA);
      barrera.mensaje = '🔒 La sala «' + u.titulo + '» está ' + ({ bloqueada: 'bloqueada: terminá primero la unidad anterior.', inactiva: 'inactiva en tu curso.', cerrada: 'cerrada por tu docente.' }[u.estado]);
      barrera.campo = campo;
    }
    salas.push({ u, lado, zA, zB, xIn, xOut, color, barrera });
  }
  unidades.forEach(salaUnidad);
  // Racks decorativos al fondo
  for (let k = 0; k < 4; k++) { rack(-ANCHO_PASILLO / 2 - 1 - k, zFin + 0.8, 0); rack(ANCHO_PASILLO / 2 + 1 + k, zFin + 0.8, 0); }
  solido(-ANCHO_PASILLO / 2 - 4.6, zFin, -ANCHO_PASILLO / 2 - 0.4, zFin + 1.35);
  solido(ANCHO_PASILLO / 2 + 0.4, zFin, ANCHO_PASILLO / 2 + 4.6, zFin + 1.35);
  // Racks a los costados de la recepción
  for (let k = 0; k < 3; k++) { rack(-ANCHO_EDIF + 0.8, 9 - k * 1.05, Math.PI / 2); rack(ANCHO_EDIF - 0.8, 9 - k * 1.05, -Math.PI / 2); }
  solido(-ANCHO_EDIF, 6.4, -ANCHO_EDIF + 1.4, 9.6); solido(ANCHO_EDIF - 1.4, 6.4, ANCHO_EDIF, 9.6);

  // LEDs de todos los racks en un solo InstancedMesh
  const COLORES_LED = ['#69f0ae', '#40c4ff', '#ffd740', '#69f0ae', '#69f0ae'].map((c) => new THREE.Color(c));
  const leds = new THREE.InstancedMesh(new THREE.BoxGeometry(0.03, 0.03, 0.03), new THREE.MeshBasicMaterial({ toneMapped: false }), Math.max(1, posLeds.length));
  const m4 = new THREE.Matrix4();
  posLeds.forEach((p, i) => { m4.makeTranslation(p.x, p.y, p.z); leds.setMatrixAt(i, m4); leds.setColorAt(i, COLORES_LED[i % COLORES_LED.length]); });
  leds.count = posLeds.length;
  leds.frustumCulled = false;
  escena.add(leds);
  const apagado = new THREE.Color('#1b2436');

  if (!computadoras.length) {
    cartel(4.6, 1.0, (ctx, w, h) => {
      ctx.fillStyle = '#fff8e1'; ctx.fillRect(0, 0, w, h);
      ctx.fillStyle = '#5d4037'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      ctx.font = `800 ${h * 0.24}px ${FUENTE}`;
      ctx.fillText('Todavía no hay actividades en este tema', w / 2, h / 2);
    }, 0, 2.2, Z_LOBBY_FIN - 4, 0);
  }

  // ── Fusionar lo que no se mueve: menos llamadas de dibujo, más fluidez ──
  // Solo se fusionan mallas sueltas con material compartido (cacheMat) y sin animación.
  const compartidos = new Set(cacheMat.values());
  [matRack, matFrente, matVentana, matLinea].forEach((m) => compartidos.add(m));
  const animados = new Set([bit, holo]);
  computadoras.forEach((pc) => { if (pc.marcador) animados.add(pc.marcador); });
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
      ['position', 'normal', 'uv'].forEach((a) => { if (!g.getAttribute(a)) g.setAttribute(a, new THREE.BufferAttribute(new Float32Array(g.getAttribute('position').count * (a === 'uv' ? 2 : 3)), a === 'uv' ? 2 : 3)); });
      Object.keys(g.attributes).forEach((a) => { if (!['position', 'normal', 'uv'].includes(a)) g.deleteAttribute(a); });
      return g;
    });
    const indexadas = geos.filter((g) => g.index), sueltas = geos.filter((g) => !g.index);
    [indexadas, sueltas].forEach((grupo) => {
      if (!grupo.length) return;
      const unida = mergeGeometries(grupo, false);
      if (!unida) return;
      const malla = new THREE.Mesh(unida, material);
      malla.castShadow = true; malla.receiveShadow = true;
      escena.add(malla);
      grupo.forEach((g) => g.dispose());
    });
    mallas.forEach((m) => m.removeFromParent());
  });

  // ── HUD (todo con textContent: los títulos vienen de la base) ─
  function nodo(tag, cls, texto) { const n = document.createElement(tag); if (cls) n.className = cls; if (texto != null) n.textContent = texto; return n; }
  const hud = nodo('div', 'c3d-hud');
  const objetivo = nodo('div', 'c3d-objetivo');
  const flecha = nodo('div', 'c3d-flecha', '➤');
  const objetivoTxt = nodo('div', 'c3d-objetivo-txt');
  objetivo.append(flecha, objetivoTxt);
  const mira = nodo('div', 'c3d-mira');
  const aviso = nodo('div', 'c3d-aviso');
  const avisoTitulo = nodo('div', 'c3d-aviso-titulo');
  const avisoSub = nodo('div', 'c3d-aviso-sub');
  aviso.append(avisoTitulo, avisoSub);
  const toast = nodo('div', 'c3d-toast');
  const minimapa = document.createElement('canvas');
  minimapa.className = 'c3d-minimapa'; minimapa.width = 170; minimapa.height = 170;
  const botones = nodo('div', 'c3d-botones');
  const btnPista = nodo('button', 'c3d-btn', esTactil ? '🤖 Pista' : '🤖 Pista (H)');
  const btnPantalla = nodo('button', 'c3d-btn', '⛶');
  btnPista.type = btnPantalla.type = 'button';
  btnPantalla.title = 'Pantalla completa'; btnPantalla.setAttribute('aria-label', 'Pantalla completa');
  botones.append(btnPista, btnPantalla);
  hud.append(objetivo, mira, aviso, toast, minimapa, botones);
  raiz.appendChild(hud);

  // Controles táctiles
  const joy = nodo('div', 'c3d-joy'); const perilla = nodo('div', 'c3d-perilla'); joy.appendChild(perilla);
  const btnUsar = nodo('button', 'c3d-usar', 'Usar');
  btnUsar.type = 'button';
  if (esTactil) { raiz.append(joy, btnUsar); raiz.classList.add('c3d-tactil'); }

  // Pantalla de inicio / pausa
  const portada = nodo('div', 'c3d-portada');
  const tarjeta = nodo('div', 'c3d-tarjeta');
  const totalDisp = computadoras.filter((c) => c.lec.estado === 'disponible').length;
  const totalOk = computadoras.filter((c) => c.lec.estado === 'completa').length;
  tarjeta.append(
    nodo('div', 'c3d-tarjeta-ico', '🏢'),
    nodo('h2', null, 'Centro de Informática'),
    nodo('p', 'c3d-tarjeta-tema', tituloTema),
    nodo('p', null, (datos.alumno && datos.alumno.nombre ? '¡Hola, ' + datos.alumno.nombre + '! ' : '') +
      'Recorré las salas y buscá las computadoras con un rombo naranja: tienen actividades para vos. ' +
      totalOk + ' de ' + computadoras.length + ' completas.'),
    nodo('p', 'c3d-tarjeta-ctrl', esTactil ? 'Joystick para caminar · deslizá para mirar · «Usar» para entrar' : 'W A S D o flechas para caminar · mouse para mirar · E para usar · Shift para correr · H pista')
  );
  const btnEntrar = nodo('button', 'c3d-entrar', '▶ Entrar');
  btnEntrar.type = 'button';
  tarjeta.appendChild(btnEntrar);
  portada.appendChild(tarjeta);
  raiz.appendChild(portada);

  // ── Estado del jugador ───────────────────────────────────
  const jugador = { x: 0, z: 9, yaw: 0, pitch: -0.05 };
  try {
    const guardado = JSON.parse(sessionStorage.getItem(claveSesion) || 'null');
    if (guardado && Number.isFinite(guardado.x)) Object.assign(jugador, guardado);
  } catch (e) { /* sin sesión guardada */ }
  let jugando = false, saliendo = false, bloqueoPuntero = false, cercana = null;
  const teclas = {};
  const mov = { x: 0, z: 0 };
  let pistaHasta = 0, toastHasta = 0, ultimoToast = '';

  function mostrarToast(txt, seg = 3.5) {
    if (txt === ultimoToast && performance.now() < toastHasta) return;
    ultimoToast = txt;
    toast.textContent = txt; toast.classList.add('on');
    toastHasta = performance.now() + seg * 1000;
  }

  function proximoObjetivo() {
    return computadoras.find((c) => c.lec.estado === 'disponible') || null;
  }

  // Camino por el pasillo hasta la computadora (para la pista)
  function camino(desde, pc) {
    const pts = [new THREE.Vector2(desde.x, desde.z)];
    const sala = salas.find((s) => s.u === pc.unidad);
    const enPasillo = Math.abs(desde.x) < ANCHO_PASILLO / 2 + 0.2 || desde.z > Z_LOBBY_FIN;
    const salaJugador = salas.find((s) => desde.z <= s.zA && desde.z >= s.zB && Math.sign(desde.x) === s.lado && Math.abs(desde.x) > ANCHO_PASILLO / 2);
    if (salaJugador !== sala) {
      if (!enPasillo) pts.push(new THREE.Vector2(0, desde.z));
      if (sala) pts.push(new THREE.Vector2(0, (sala.zA + sala.zB) / 2), new THREE.Vector2(sala.xIn + sala.lado * 1.2, (sala.zA + sala.zB) / 2));
    }
    pts.push(new THREE.Vector2(pc.uso.x, pc.uso.z));
    return pts;
  }
  const MAX_MIGAS = 90;
  const migas = new THREE.InstancedMesh(new THREE.CircleGeometry(0.15, 18), new THREE.MeshBasicMaterial({ color: '#ffab40', transparent: true, opacity: 0.9, toneMapped: false }), MAX_MIGAS);
  migas.count = 0; migas.renderOrder = 2; migas.frustumCulled = false;
  escena.add(migas);
  function actualizarMigas(t) {
    const pc = proximoObjetivo();
    if (!pc || performance.now() > pistaHasta) { migas.count = 0; return; }
    const pts = camino(jugador, pc);
    let n = 0;
    const q = new THREE.Quaternion().setFromEuler(new THREE.Euler(-Math.PI / 2, 0, 0));
    for (let i = 0; i < pts.length - 1 && n < MAX_MIGAS; i++) {
      const a = pts[i], b = pts[i + 1];
      const largo = a.distanceTo(b);
      for (let d = (i === 0 ? 1.0 : 0); d < largo && n < MAX_MIGAS; d += 0.7) {
        const f = d / largo;
        const s = 0.8 + 0.35 * Math.sin(t * 6 - (n * 0.5));
        m4.compose(new THREE.Vector3(a.x + (b.x - a.x) * f, 0.03, a.y + (b.y - a.y) * f), q, new THREE.Vector3(s, s, s));
        migas.setMatrixAt(n++, m4);
      }
    }
    migas.count = n;
    migas.instanceMatrix.needsUpdate = true;
  }

  function pedirPista() {
    const pc = proximoObjetivo();
    if (!pc) { mostrarToast(totalDisp === 0 && totalOk === computadoras.length && computadoras.length ? '🤖 Bit: ¡Completaste todas las actividades de este tema! 🎉' : '🤖 Bit: Por ahora no hay computadoras disponibles.'); return; }
    pistaHasta = performance.now() + 12000;
    mostrarToast('🤖 Bit: ¡Seguí las luces naranjas del piso! Te llevo a «' + pc.lec.titulo + '».', 4.5);
  }

  // ── Movimiento y colisiones ──────────────────────────────
  function resolverColisiones(p) {
    for (let it = 0; it < 3; it++) {
      for (const s of solidos) {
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
  resolverColisiones(jugador);

  function usar() {
    if (!cercana || saliendo) return;
    const lec = cercana.lec;
    if (lec.estado === 'bloqueada') {
      mostrarToast('🔒 Esta computadora está bloqueada: terminá antes la actividad anterior de la sala.');
      return;
    }
    saliendo = true;
    try { sessionStorage.setItem(claveSesion, JSON.stringify({ x: jugador.x, z: jugador.z, yaw: jugador.yaw, pitch: jugador.pitch })); } catch (e) { /* ok */ }
    if (document.pointerLockElement) document.exitPointerLock();
    raiz.classList.add('c3d-saliendo');
    mostrarToast('💻 Entrando a «' + lec.titulo + '»…', 5);
    setTimeout(() => { window.location.href = 'leccion.php?id=' + encodeURIComponent(lec.id); }, 450);
  }

  // ── Entrada: teclado, mouse, táctil ──────────────────────
  function panelVisible() { const p = document.getElementById('panel-centro'); return !!(p && p.classList.contains('active')); }
  window.addEventListener('keydown', (e) => {
    if (!jugando || !panelVisible() || e.target.closest && e.target.closest('input,textarea,select')) return;
    teclas[e.code] = true;
    if (['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Space'].includes(e.code)) e.preventDefault();
    if (e.code === 'KeyE' || e.code === 'Enter') usar();
    if (e.code === 'KeyH') pedirPista();
  });
  window.addEventListener('keyup', (e) => { teclas[e.code] = false; });
  window.addEventListener('blur', () => { Object.keys(teclas).forEach((k) => { teclas[k] = false; }); });

  const lienzo = renderer.domElement;
  function girar(dx, dy, sens) {
    jugador.yaw -= dx * sens;
    jugador.pitch = Math.max(-1.2, Math.min(1.2, jugador.pitch - dy * sens));
  }
  document.addEventListener('pointerlockchange', () => {
    bloqueoPuntero = document.pointerLockElement === lienzo;
    if (!bloqueoPuntero && jugando && !saliendo && !esTactil) pausar();
  });
  document.addEventListener('mousemove', (e) => { if (bloqueoPuntero) girar(e.movementX, e.movementY, 0.0022); });
  // Si el navegador no permite bloquear el puntero: arrastrar para mirar
  let arrastre = null;
  lienzo.addEventListener('mousedown', (e) => { if (jugando && !bloqueoPuntero && !esTactil) arrastre = { x: e.clientX, y: e.clientY }; });
  window.addEventListener('mouseup', () => { arrastre = null; });
  window.addEventListener('mousemove', (e) => {
    if (!arrastre) return;
    girar(e.clientX - arrastre.x, e.clientY - arrastre.y, 0.004);
    arrastre = { x: e.clientX, y: e.clientY };
  });
  lienzo.addEventListener('click', () => {
    if (jugando && !bloqueoPuntero && !esTactil && lienzo.requestPointerLock) {
      try { const r = lienzo.requestPointerLock(); if (r && r.catch) r.catch(() => {}); } catch (e) { /* arrastre */ }
    }
  });

  // Táctil: joystick a la izquierda, mirar deslizando a la derecha
  const toques = {};
  raiz.addEventListener('touchstart', (e) => {
    if (!jugando) return;
    for (const t of e.changedTouches) {
      if (t.target.closest('.c3d-btn,.c3d-usar')) continue;
      const r = raiz.getBoundingClientRect();
      const izquierda = t.clientX - r.left < r.width * 0.45;
      toques[t.identifier] = { tipo: izquierda ? 'joy' : 'mirar', x0: t.clientX, y0: t.clientY, x: t.clientX, y: t.clientY };
      if (izquierda) { joy.style.left = (t.clientX - r.left - 60) + 'px'; joy.style.top = (t.clientY - r.top - 60) + 'px'; joy.classList.add('on'); }
    }
    e.preventDefault();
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
      delete toques[t.identifier];
    }
  }
  raiz.addEventListener('touchend', finToque);
  raiz.addEventListener('touchcancel', finToque);
  btnUsar.addEventListener('click', usar);
  btnPista.addEventListener('click', (e) => { e.stopPropagation(); pedirPista(); });
  btnPantalla.addEventListener('click', (e) => {
    e.stopPropagation();
    if (document.fullscreenElement) document.exitFullscreen();
    else if (raiz.requestFullscreen) raiz.requestFullscreen().catch(() => {});
  });

  function entrar() {
    jugando = true;
    portada.classList.remove('on');
    raiz.focus({ preventScroll: true });
    if (!esTactil && lienzo.requestPointerLock) {
      try { const r = lienzo.requestPointerLock(); if (r && r.catch) r.catch(() => {}); } catch (e) { /* arrastre */ }
    }
    if (!sessionStorage.getItem(claveSesion + '_bit')) {
      try { sessionStorage.setItem(claveSesion + '_bit', '1'); } catch (e) { /* ok */ }
      setTimeout(() => mostrarToast('🤖 Bit: ¡Hola! Soy Bit. Las computadoras con rombo naranja te esperan. Si te perdés, tocá «Pista».', 6), 600);
    }
    iniciarBucle();
  }
  function pausar() {
    jugando = false;
    Object.keys(teclas).forEach((k) => { teclas[k] = false; });
    btnEntrar.textContent = '▶ Seguir';
    portada.classList.add('on');
  }
  btnEntrar.addEventListener('click', entrar);
  portada.classList.add('on');

  // ── Bucle principal ──────────────────────────────────────
  // Reloj propio (THREE.Clock está obsoleto)
  const reloj = { previo: performance.now(), elapsedTime: 0, getDelta() { const a = performance.now(); const d = (a - this.previo) / 1000; this.previo = a; this.elapsedTime += d; return d; } };
  let bucle = null, acumLed = 0, acumMigas = 0, bamboleo = 0;
  const bitPos = new THREE.Vector3(jugador.x + 1.5, 2.05, jugador.z - 2.6);
  const v = new THREE.Vector3();

  let medCuadros = 0, medTiempo = 0, medido = false;
  function medirRendimiento(dtReal) {
    if (medido || !jugando) return;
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
      escena.traverse((o) => { if (o.material) o.material.needsUpdate = true; });
      ajustar();
      try { localStorage.setItem('eq_c3d_calidad', 'baja'); } catch (e) { /* ok */ }
    }
  }

  function paso() {
    bucle = null;
    if (!panelVisible() || document.hidden) return;
    const dtReal = reloj.getDelta();
    const dt = Math.min(0.1, dtReal);
    const t = reloj.elapsedTime;
    medirRendimiento(dtReal);

    if (jugando) {
      let fx = 0, fz = 0;
      if (teclas.KeyW || teclas.ArrowUp) fz -= 1;
      if (teclas.KeyS || teclas.ArrowDown) fz += 1;
      if (teclas.KeyA || teclas.ArrowLeft) fx -= 1;
      if (teclas.KeyD || teclas.ArrowRight) fx += 1;
      fx += mov.x; fz += mov.z;
      const largo = Math.hypot(fx, fz);
      if (largo > 0.05) {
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
    }
    camara.position.set(jugador.x, ALTO_OJOS + Math.sin(bamboleo) * 0.035, jugador.z);
    camara.rotation.set(jugador.pitch, jugador.yaw, 0);
    sol.position.set(jugador.x + 8, 18, jugador.z + 6);
    sol.target.position.set(jugador.x, 0, jugador.z);

    // Animaciones
    cuboHolo.rotation.y = t * 0.6;
    cuboHolo.position.y = 1.55 + Math.sin(t * 1.6) * 0.06;
    for (const pc of computadoras) {
      if (pc.marcador) {
        pc.marcador.position.y = 2.05 + Math.sin(t * 2.2 + pc.fase) * 0.09;
        pc.marcador.rotation.y = t * 1.5 + pc.fase;
      }
      if (pc.resplandor && pc.lec.estado === 'disponible') pc.resplandor.material.opacity = 0.4 + Math.sin(t * 3 + pc.fase) * 0.18;
    }
    acumLed += dt;
    if (acumLed > 0.12 && posLeds.length) {
      acumLed = 0;
      for (let k = 0; k < 40; k++) {
        const i = Math.floor(Math.random() * posLeds.length);
        leds.setColorAt(i, Math.random() < 0.3 ? apagado : COLORES_LED[i % COLORES_LED.length]);
      }
      leds.instanceColor.needsUpdate = true;
    }
    for (const s of salas) if (s.barrera) s.barrera.campo.material.opacity = 0.18 + Math.sin(t * 2.5) * 0.06;

    // Bit: acompaña al jugador o vuela hasta la próxima actividad si se pidió pista
    const obj = proximoObjetivo();
    const conPista = obj && performance.now() < pistaHasta;
    if (conPista) v.set(obj.uso.x, 2.2, obj.uso.z).addScaledVector(obj.frente, -0.9);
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

    // Computadora cercana
    cercana = null;
    let mejor = 1.6;
    for (const pc of computadoras) {
      const d = Math.hypot(jugador.x - pc.uso.x, jugador.z - pc.uso.z);
      if (d < mejor) { mejor = d; cercana = pc; }
    }
    if (cercana) {
      const l = cercana.lec;
      avisoTitulo.textContent = (l.estado === 'bloqueada' ? '🔒 ' : '💻 ') + l.titulo;
      avisoSub.textContent = l.estado === 'bloqueada' ? 'Bloqueada: terminá antes la actividad anterior'
        : (esTactil ? 'Tocá «Usar» para ' : 'Presioná E para ') + (l.estado === 'completa' ? 'volver a jugar (mejor: ' + l.pts + ' pts)' : 'empezar · ' + l.xp + ' XP');
      aviso.className = 'c3d-aviso on ' + l.estado;
      btnUsar.classList.toggle('on', l.estado !== 'bloqueada');
    } else {
      aviso.className = 'c3d-aviso';
      btnUsar.classList.remove('on');
    }

    // Objetivo y brújula
    if (obj) {
      const dist = Math.hypot(obj.uso.x - jugador.x, obj.uso.z - jugador.z);
      objetivoTxt.textContent = '🎯 ' + obj.lec.titulo + ' · ' + Math.round(dist) + ' m';
      // Flecha relativa a hacia dónde mira el jugador (➤ apunta a la derecha sin rotar)
      const dx = obj.uso.x - jugador.x, dz = obj.uso.z - jugador.z;
      const sy = Math.sin(jugador.yaw), cy = Math.cos(jugador.yaw);
      const adelante = -dx * sy - dz * cy, derecha = dx * cy - dz * sy;
      flecha.style.transform = `rotate(${Math.atan2(-adelante, derecha)}rad)`;
      flecha.style.display = '';
    } else {
      objetivoTxt.textContent = computadoras.length ? '🏆 ¡Todo completo en este tema!' : 'Sin actividades por ahora';
      flecha.style.display = 'none';
    }
    if (performance.now() > toastHasta) toast.classList.remove('on');
    dibujarMinimapa(obj);

    renderer.render(escena, camara);
    bucle = requestAnimationFrame(paso);
  }
  // Arranca el bucle si estaba detenido (el delta se reinicia para no «saltar» tras una pausa)
  function iniciarBucle() { if (!bucle) { reloj.getDelta(); bucle = requestAnimationFrame(paso); } }

  // ── Minimapa ─────────────────────────────────────────────
  const mctx = minimapa.getContext('2d');
  function dibujarMinimapa(obj) {
    const w = minimapa.width, h = minimapa.height;
    const escala = Math.min(w / (ANCHO_EDIF * 2 + 2), h / (largoTotal + 2));
    const ox = w / 2, oz = h / 2;
    const aMapa = (x, z) => [ox + (x - jugador.x) * escala * 2.2, oz + (z - jugador.z) * escala * 2.2];
    mctx.clearRect(0, 0, w, h);
    mctx.save();
    mctx.beginPath(); mctx.arc(w / 2, h / 2, w / 2 - 2, 0, Math.PI * 2); mctx.clip();
    mctx.fillStyle = 'rgba(255,248,235,0.92)'; mctx.fillRect(0, 0, w, h);
    const [px1, pz1] = aMapa(-ANCHO_PASILLO / 2, zIni), [px2, pz2] = aMapa(ANCHO_PASILLO / 2, zFin);
    mctx.fillStyle = '#9fd8d3'; mctx.fillRect(px1, pz1, px2 - px1, pz2 - pz1);
    for (const s of salas) {
      const [a1, b1] = aMapa(Math.min(s.xIn, s.xOut), s.zA), [a2, b2] = aMapa(Math.max(s.xIn, s.xOut), s.zB);
      mctx.fillStyle = s.barrera ? 'rgba(239,83,80,0.35)' : s.color + '88';
      mctx.fillRect(a1, b1, a2 - a1, b2 - b1);
    }
    for (const pc of computadoras) {
      const [x, z] = aMapa(pc.grupo.position.x, pc.grupo.position.z);
      mctx.fillStyle = pc.lec.estado === 'completa' ? '#2e7d32' : pc.lec.estado === 'disponible' ? '#ff9100' : '#78909c';
      mctx.beginPath(); mctx.arc(x, z, pc === obj ? 5 : 3.2, 0, Math.PI * 2); mctx.fill();
    }
    mctx.translate(w / 2, h / 2); mctx.rotate(-jugador.yaw);
    mctx.fillStyle = '#1565c0';
    mctx.beginPath(); mctx.moveTo(0, -8); mctx.lineTo(6, 6); mctx.lineTo(0, 3); mctx.lineTo(-6, 6); mctx.closePath(); mctx.fill();
    mctx.restore();
    mctx.strokeStyle = 'rgba(255,255,255,0.9)'; mctx.lineWidth = 3;
    mctx.beginPath(); mctx.arc(w / 2, h / 2, w / 2 - 2, 0, Math.PI * 2); mctx.stroke();
  }

  // ── Tamaño y visibilidad ─────────────────────────────────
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
  // Primer cuadro (detrás de la portada)
  iniciarBucle();
  window.__centro3d = { jugador, computadoras, salas, usar, pedirPista, entrar, renderer, escena, camara, get calidad() { return calidad; } };
}
