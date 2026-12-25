<?php
/**
 * Cuentas de EduMeg: los alumnos ingresan acá con el correo y la contraseña de EduMeg.
 *
 * La clave de este sitio está en edumeg.local.php, al lado de este archivo; se crea en el servidor de EduMeg con
 * bin/sitio_clave.php y no se versiona. Sin ese archivo, solo sirven las cuentas propias del sitio.
 */

const EDUMEG_SITIO = 'juegooffice';

/**
 * Comprueba un correo y una contraseña en EduMeg.
 *
 * @return array{alumno: ?array{id:int,email:string,name:string,courseId:?int,courseName:?string}, aviso: ?string}
 *         aviso: lo que hay que decirle al alumno, si EduMeg lo explica (acceso temporal, demasiados intentos).
 */
function edumeg_comprobar(string $correo, string $contrasena): array
{
    $nada = ['alumno' => null, 'aviso' => null];
    $archivo = __DIR__ . '/edumeg.local.php';
    $config = is_file($archivo) ? require $archivo : null;
    $correo = strtolower(trim($correo));
    if (!is_array($config) || empty($config['clave']) || $correo === '' || $contrasena === '') {
        return $nada;
    }

    $ch = curl_init(($config['url'] ?? 'https://edumeg.proyectosmeg.es') . '/public/sitio_api.php?sitio=' . EDUMEG_SITIO . '&action=login');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['X-EduMeg-Site-Key: ' . $config['clave']],
        CURLOPT_POSTFIELDS => http_build_query([
            'email' => $correo,
            'password' => $contrasena,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]),
    ]);
    $cuerpo = curl_exec($ch);
    $estado = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $datos = is_string($cuerpo) ? json_decode($cuerpo, true) : null;

    if ($estado === 409 || $estado === 429) {
        return ['alumno' => null, 'aviso' => (string) ($datos['error'] ?? 'No se pudo ingresar. Probá más tarde.')];
    }
    $alumno = $estado === 200 ? ($datos['student'] ?? null) : null;
    if (is_array($alumno) && strtolower((string) ($alumno['email'] ?? '')) === $correo) {
        return ['alumno' => $alumno, 'aviso' => null];
    }
    if ($estado !== 401) {
        error_log('EduMeg no pudo comprobar una cuenta: respuesta ' . $estado);
    }
    return $nada;
}

/** EduMeg guarda 'Apellidos, Nombres'. @return array{0:string,1:string} [nombres, apellidos] */
function edumeg_nombre(array $alumno): array
{
    $partes = array_map('trim', explode(',', (string) ($alumno['name'] ?? ''), 2));
    return [$partes[1] ?? $partes[0], isset($partes[1]) ? $partes[0] : ''];
}

/** Id del curso de este sitio que se llama igual que el de EduMeg, o null. */
function edumeg_curso(array $alumno, array $cursos): ?int
{
    $igual = static fn($nombre): string => mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $nombre)));
    foreach ($cursos as $curso) {
        if (!empty($alumno['courseName']) && $igual($curso['nombre']) === $igual($alumno['courseName'])) {
            return (int) $curso['id'];
        }
    }
    return null;
}
