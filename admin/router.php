<?php

function admin_normalize_section(?string $section): string
{
    $section = $section ?: 'dashboard';
    return $section === 'profesores' ? 'alumnos' : $section;
}

function admin_resolve_active_section(array $state): string
{
    $active = admin_normalize_section($state['requested'] ?? 'dashboard');
    if (!empty($state['leccion_editar'])) {
        $active = 'lecciones';
    } elseif (!empty($state['curso_asignar_data']) || !empty($state['asignar_temas'])) {
        $active = 'cursos';
    } elseif (!empty($state['alumno_editar'])) {
        $active = 'alumnos';
    } elseif (!empty($state['logro_editar'])) {
        $active = 'logros';
    } elseif (!empty($state['unidad_editar'])) {
        $active = 'unidades';
    }

    if (!admin_tiene_permiso($active)) {
        $permitidas = array_values(array_filter(array_keys(admin_catalogo_permisos()), 'admin_tiene_permiso'));
        return $permitidas[0] ?? 'dashboard';
    }

    return $active;
}
