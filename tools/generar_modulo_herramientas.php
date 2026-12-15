<?php
declare(strict_types=1);

/**
 * Genera las lecciones del módulo «Herramientas de Excel» a partir de:
 *   tools/herramientas/cintas.json   → cintas, grupos, herramientas y problemas (el contenido)
 *   tools/herramientas/plantilla.html → el motor de la lección
 *
 * Uso (desde la carpeta del proyecto):
 *   php tools/generar_modulo_herramientas.php
 *
 * Crea en lecciones/ un archivo por lección (herramientas_*.html). Cada archivo lleva en una
 * etiqueta <meta name="eq-leccion"> los datos con los que el panel lo instala
 * (Panel → Lecciones → Módulo Herramientas de Excel).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$raiz = dirname(__DIR__);
$datos = json_decode((string) file_get_contents($raiz . '/tools/herramientas/cintas.json'), true, 512, JSON_THROW_ON_ERROR);
$plantilla = (string) file_get_contents($raiz . '/tools/herramientas/plantilla.html');

// Validar el contenido antes de generar.
$ids = [];
foreach ($datos['cintas'] as $c) {
    foreach ($c['grupos'] as $g) {
        foreach ($g['herramientas'] as $h) {
            foreach (['id', 'n', 'i', 'f'] as $k) {
                if (!isset($h[$k]) || trim((string) $h[$k]) === '') {
                    fwrite(STDERR, "Falta «$k» en una herramienta de {$c['nombre']} › {$g['nombre']}\n");
                    exit(1);
                }
            }
            if (isset($ids[$h['id']])) {
                fwrite(STDERR, "El id «{$h['id']}» está repetido.\n");
                exit(1);
            }
            $ids[$h['id']] = $c['id'];
        }
    }
}
foreach ($datos['problemas'] as $p) {
    foreach ((array) $p['h'] as $h) {
        if (!isset($ids[$h])) {
            fwrite(STDERR, "El problema «{$p['t']}» apunta a una herramienta que no existe: $h\n");
            exit(1);
        }
    }
}

$modulo = $datos['modulo'];
$json = static fn($v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);

function generar(string $raiz, string $plantilla, string $archivo, array $config, array $datosLeccion, array $meta, callable $json): void
{
    $html = strtr($plantilla, [
        '{{TITULO}}' => htmlspecialchars($config['titulo'], ENT_QUOTES, 'UTF-8'),
        '{{META}}' => htmlspecialchars($json($meta), ENT_QUOTES, 'UTF-8'),
        '/*__CONFIG__*/null' => $json($config),
        '/*__DATOS__*/null' => $json($datosLeccion),
    ]);
    file_put_contents($raiz . '/lecciones/' . $archivo, $html);
    echo "  ✔ lecciones/$archivo\n";
}

$tipos = [
    'donde' => [
        'sufijo' => 'donde', 'titulo' => '¿Dónde está?', 'icono' => '📍', 'xp' => 100, 'preguntas' => 10,
        'intro' => 'Cada herramienta de Excel vive en una cinta y, dentro de ella, en un grupo (el nombre que aparece abajo). Explorá la cinta %s tocando cada herramienta y, cuando te sientas listo, empezá.',
        'pasos' => ['1. Explorá la cinta', '2. Decí en qué grupo está cada herramienta', '3. Encontrala en la cinta'],
    ],
    'para_que' => [
        'sufijo' => 'para_que', 'titulo' => '¿Para qué sirve?', 'icono' => '💡', 'xp' => 100, 'preguntas' => 10,
        'intro' => 'Ya sabés dónde están las herramientas de la cinta %s. Ahora vas a aprender para qué sirve cada una. Repasalas tocándolas en la cinta o en la lista de abajo.',
        'pasos' => ['1. Repasá las herramientas', '2. Elegí para qué sirve cada una', '3. Reconocé la herramienta por lo que hace'],
    ],
    'problemas' => [
        'sufijo' => 'problemas', 'titulo' => 'Problemas prácticos', 'icono' => '🛠️', 'xp' => 150, 'preguntas' => 8,
        'intro' => 'Vas a leer situaciones reales de trabajo con Excel. En cada una tenés que elegir qué herramienta de la cinta %s la resuelve y después encontrarla en la cinta.',
        'pasos' => ['1. Leé el problema', '2. Elegí la herramienta', '3. Hacé clic en ella en la cinta'],
    ],
];

echo "Generando el módulo «{$modulo['tema']}»…\n";
$total = 0;
foreach ($datos['cintas'] as $i => $c) {
    $unidad = 'Cinta ' . $c['nombre'];
    $datosCinta = [
        'cintas' => [$c],
        'problemas' => array_values(array_filter($datos['problemas'], static fn($p) => $p['c'] === $c['id'])),
    ];
    $orden = 1;
    foreach ($tipos as $modo => $t) {
        // El tipo va primero: el mapa corta los títulos largos y así se distinguen las tres lecciones.
        $titulo = $t['titulo'] . ' · ' . $c['nombre'];
        $config = [
            'modo' => $modo,
            'cinta' => $c['id'],
            'xp' => $t['xp'],
            'preguntas' => $t['preguntas'],
            'titulo' => $titulo,
            'subtitulo' => 'Herramientas de Excel · Cinta ' . $c['nombre'],
            'intro' => sprintf($t['intro'], $c['nombre']),
            'pasos' => $t['pasos'],
        ];
        $meta = [
            'modulo' => 'herramientas',
            'tema' => $modulo['tema'], 'tema_descripcion' => $modulo['descripcion'],
            'tema_icono' => $modulo['icono'], 'tema_color' => $modulo['color'],
            'unidad' => $unidad, 'unidad_orden' => $i + 1, 'unidad_icono' => $c['icono'],
            'unidad_descripcion' => 'Grupos y herramientas de la cinta ' . $c['nombre'] . '.',
            'titulo' => $titulo, 'descripcion' => $t['titulo'] . ' — cinta ' . $c['nombre'] . '.',
            'icono' => $t['icono'], 'orden' => $orden++, 'xp' => $t['xp'],
        ];
        generar($raiz, $plantilla, 'herramientas_' . $c['id'] . '_' . $t['sufijo'] . '.html', $config, $datosCinta, $meta, $json);
        $total++;
    }
}

$tituloFinal = 'Desafío final · Todas las cintas';
generar($raiz, $plantilla, 'herramientas_desafio_final.html', [
    'modo' => 'final',
    'cinta' => null,
    'xp' => 300,
    'preguntas' => 14,
    'titulo' => $tituloFinal,
    'subtitulo' => 'Herramientas de Excel · Todas las cintas',
    'intro' => 'Problemas de todas las cintas mezclados. Para cada uno elegí la herramienta y después encontrala: primero tenés que abrir la pestaña de la cinta correcta.',
    'pasos' => ['1. Leé el problema', '2. Elegí la herramienta', '3. Abrí la cinta correcta y hacé clic en ella'],
], ['cintas' => $datos['cintas'], 'problemas' => $datos['problemas']], [
    'modulo' => 'herramientas',
    'tema' => $modulo['tema'], 'tema_descripcion' => $modulo['descripcion'],
    'tema_icono' => $modulo['icono'], 'tema_color' => $modulo['color'],
    'unidad' => 'Desafío final', 'unidad_orden' => count($datos['cintas']) + 1, 'unidad_icono' => '🏆',
    'unidad_descripcion' => 'Problemas de todas las cintas.',
    'titulo' => $tituloFinal, 'descripcion' => 'Problemas prácticos de todas las cintas.',
    'icono' => '🏆', 'orden' => 1, 'xp' => 300,
], $json);
$total++;

echo "Listo: $total lecciones.\n";
