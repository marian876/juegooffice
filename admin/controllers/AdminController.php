<?php

function admin_bootstrap_storage(PDO $pdo): void
{
    ensureAdminRoleEnum($pdo);
    ensureAdminPermisosColumn($pdo);
    ensureAvatarCustomColumn($pdo);
    ensureMapBackgroundSettings($pdo);
    ensureCourseContentControls($pdo);
    ensureCapturaIntentosTable($pdo);
    ensureCapturaPoliticas($pdo);
}

function admin_request_message(): array
{
    $msg = htmlspecialchars_decode($_GET['msg'] ?? '');
    return [
        'msg' => $msg,
        'tipo' => $_GET['tipo'] ?? (str_starts_with($msg, '⚠️') || str_starts_with($msg, '❌') ? 'warn' : 'ok'),
    ];
}

function admin_logro_condiciones(): array
{
    return [
        'lecciones_completadas'   => ['label'=>'Completar N lecciones',               'usa_valor'=>true,  'hint'=>'Ej: 1, 5, 10'],
        'todas_lecciones'         => ['label'=>'Completar todas las lecciones',        'usa_valor'=>false, 'hint'=>''],
        'top_ranking'             => ['label'=>'Estar en el top N del ranking',        'usa_valor'=>true,  'hint'=>'Ej: 3 (top 3)'],
        'puntaje_maximo'          => ['label'=>'Obtener puntaje máximo en una lección','usa_valor'=>false, 'hint'=>''],
        'puntaje_maximo_primero'  => ['label'=>'Puntaje máximo al primer intento',     'usa_valor'=>false, 'hint'=>''],
        'intentos'                => ['label'=>'Intentar una lección N veces',         'usa_valor'=>true,  'hint'=>'Ej: 3'],
        'mejora_puntaje'          => ['label'=>'Mejorar el puntaje en un 2do intento', 'usa_valor'=>false, 'hint'=>''],
        'tiempo_segundos'         => ['label'=>'Completar en menos de N segundos',     'usa_valor'=>true,  'hint'=>'Ej: 300 (5 min), 600 (10 min)'],
        'racha_semanas'           => ['label'=>'Racha de N semanas consecutivas',      'usa_valor'=>true,  'hint'=>'Ej: 3, 7, 12'],
    ];
}

function admin_resolve_usuarios_vista(): string
{
    $vista = $_GET['uv'] ?? 'listado';
    if (isset($_GET['permisos_usuario']) || isset($_GET['nuevo_profesor']) || (($_GET['sec'] ?? '') === 'profesores')) {
        $vista = 'permisos';
    }
    return in_array($vista, ['listado', 'permisos'], true) ? $vista : 'listado';
}
