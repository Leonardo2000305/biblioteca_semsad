<?php
// ARCHIVO: recomendados_sirve_para_libros_relacionados.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: mostrar "Te puede interesar": otros libros que suelen pedir los mismos estudiantes.
// QUÉ HACE: GET ?id_material=N. Busca usuarios que pidieron ese libro y cuenta qué otros libros pidieron.
//   Si no hay datos de préstamos, muestra libros de la misma categoría. No usa IA.
// CONECTA CON: conexion_sirve_para_conectar_base_datos.php; principal/asistente.html

require_once 'conexion_sirve_para_conectar_base_datos.php';
semsad_iniciar_sesion();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['id_usuario'])) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Debes iniciar sesión.'], 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}

$idMaterial = (int)($_GET['id_material'] ?? 0);
if ($idMaterial <= 0) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Falta el libro.'], 400);
}

try {
    // 1. Libros que pidieron los mismos estudiantes que pidieron este libro.
    $q = $conexion->prepare("SELECT m.id_material, m.titulo, COUNT(DISTINCT p2.id_usuario) AS coincidencias
        FROM prestamo p1
        INNER JOIN detalle_prestamo d1 ON d1.id_prestamo = p1.id_prestamo
        INNER JOIN ejemplar e1 ON e1.id_ejemplar = d1.id_ejemplar AND e1.id_material = :id1
        INNER JOIN prestamo p2 ON p2.id_usuario = p1.id_usuario AND p2.id_prestamo <> p1.id_prestamo
        INNER JOIN detalle_prestamo d2 ON d2.id_prestamo = p2.id_prestamo
        INNER JOIN ejemplar e2 ON e2.id_ejemplar = d2.id_ejemplar AND e2.id_material <> :id2
        INNER JOIN materialbibliografico m ON m.id_material = e2.id_material
        GROUP BY m.id_material, m.titulo
        ORDER BY coincidencias DESC, m.titulo
        LIMIT 4");
    $q->execute([':id1' => $idMaterial, ':id2' => $idMaterial]);
    $libros = $q->fetchAll(PDO::FETCH_ASSOC);
    $criterio = 'prestamos';

    // 2. Si no hay préstamos relacionados, libros de la misma categoría.
    if (!$libros) {
        $q = $conexion->prepare("SELECT m2.id_material, m2.titulo, 0 AS coincidencias
            FROM materialbibliografico m1
            INNER JOIN materialbibliografico m2 ON m2.id_categoria = m1.id_categoria AND m2.id_material <> m1.id_material
            WHERE m1.id_material = :id
            ORDER BY m2.titulo
            LIMIT 4");
        $q->execute([':id' => $idMaterial]);
        $libros = $q->fetchAll(PDO::FETCH_ASSOC);
        $criterio = 'categoria';
    }

    semsad_responder([
        'status' => 'success',
        'criterio' => $criterio,
        'libros' => array_map(fn($l) => [
            'id_material' => (int)$l['id_material'],
            'titulo' => $l['titulo'],
            'coincidencias' => (int)$l['coincidencias'],
        ], $libros),
    ]);
} catch (Throwable $e) {
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudieron cargar las recomendaciones.' . semsad_detalle_error($e)], 500);
}
