<?php
// ARCHIVO: resenas_sirve_para_calificar_libros.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: que el estudiante califique un libro que ya pidió, y ver la calificación promedio y los comentarios.
// QUÉ HACE:
//   GET ?id_material=N -> promedio, cantidad, últimos comentarios y la reseña propia del estudiante.
//   POST {id_material, calificacion (1-5), comentario} -> guarda o actualiza la reseña propia.
//   Solo puede calificar quien tuvo un préstamo de ese libro. El nombre público es "Nombre A.".
// CONECTA CON: principal/asistente.html (sección de calificación del libro); usa conexion_sirve_para_conectar_base_datos.php
require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
semsad_iniciar_sesion();

if (empty($_SESSION['id_usuario'])) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Debes iniciar sesión.'], 401);
}
$yo = (int)$_SESSION['id_usuario'];
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ¿El estudiante pidió alguna vez este libro?
function resena_puede_calificar(PDO $c, int $yo, int $idMaterial): bool {
    $q = $c->prepare(
        "SELECT 1 FROM prestamo p
           INNER JOIN detalle_prestamo dp ON dp.id_prestamo = p.id_prestamo
           INNER JOIN ejemplar e ON e.id_ejemplar = dp.id_ejemplar
          WHERE p.id_usuario = :u AND e.id_material = :m LIMIT 1"
    );
    $q->execute([':u' => $yo, ':m' => $idMaterial]);
    return (bool)$q->fetchColumn();
}

try {
    if ($metodo === 'POST') {
        $in = semsad_leer_json();
        $idMaterial = (int)($in['id_material'] ?? 0);
        $calif = (int)($in['calificacion'] ?? 0);
        $comentario = trim(mb_substr(strip_tags((string)($in['comentario'] ?? '')), 0, 300));
        if ($idMaterial <= 0) semsad_responder(['status' => 'error', 'mensaje' => 'Falta el libro.'], 400);
        if ($calif < 1 || $calif > 5) semsad_responder(['status' => 'error', 'mensaje' => 'La calificación debe ser de 1 a 5 estrellas.'], 400);
        if (!resena_puede_calificar($conexion, $yo, $idMaterial)) {
            semsad_responder(['status' => 'error', 'mensaje' => 'Solo puedes calificar libros que hayas pedido en la biblioteca.'], 403);
        }
        $conexion->prepare(
            "INSERT INTO resena_libro (id_material, id_usuario, calificacion, comentario) VALUES (:m, :u, :c, :t)
             ON DUPLICATE KEY UPDATE calificacion = VALUES(calificacion), comentario = VALUES(comentario)"
        )->execute([':m' => $idMaterial, ':u' => $yo, ':c' => $calif, ':t' => $comentario !== '' ? $comentario : null]);
        semsad_responder(['status' => 'success', 'mensaje' => 'Gracias por calificar el libro.']);
    }

    if ($metodo !== 'GET') semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);

    $idMaterial = (int)($_GET['id_material'] ?? 0);
    if ($idMaterial <= 0) semsad_responder(['status' => 'error', 'mensaje' => 'Falta el libro.'], 400);

    $r = $conexion->prepare("SELECT ROUND(AVG(calificacion), 1) AS promedio, COUNT(*) AS total FROM resena_libro WHERE id_material = :m");
    $r->execute([':m' => $idMaterial]);
    $resumen = $r->fetch(PDO::FETCH_ASSOC);

    $l = $conexion->prepare(
        "SELECT r.calificacion, r.comentario, r.fecha, u.nombres, u.apellidos
           FROM resena_libro r INNER JOIN usuario u ON u.id_usuario = r.id_usuario
          WHERE r.id_material = :m AND r.comentario IS NOT NULL
          ORDER BY r.fecha DESC LIMIT 5"
    );
    $l->execute([':m' => $idMaterial]);
    $ultimas = [];
    foreach ($l->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $inicial = $f['apellidos'] !== '' ? mb_substr($f['apellidos'], 0, 1) . '.' : '';
        $ultimas[] = [
            'nombre'      => trim(explode(' ', trim((string)$f['nombres']))[0] . ' ' . $inicial),
            'calificacion'=> (int)$f['calificacion'],
            'comentario'  => $f['comentario'],
            'fecha'       => date('d/m/Y', strtotime($f['fecha'])),
        ];
    }

    $m = $conexion->prepare("SELECT calificacion, comentario FROM resena_libro WHERE id_material = :m AND id_usuario = :u");
    $m->execute([':m' => $idMaterial, ':u' => $yo]);
    $propia = $m->fetch(PDO::FETCH_ASSOC) ?: null;

    semsad_responder([
        'status'            => 'success',
        'promedio'          => $resumen['promedio'] !== null ? (float)$resumen['promedio'] : null,
        'total'             => (int)$resumen['total'],
        'comentarios'       => $ultimas,
        'mi_resena'         => $propia ? ['calificacion' => (int)$propia['calificacion'], 'comentario' => (string)$propia['comentario']] : null,
        'puede_calificar'   => resena_puede_calificar($conexion, $yo, $idMaterial),
    ]);
} catch (Throwable $e) {
    error_log('[SEMSAD] resenas: ' . $e->getMessage());
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudieron cargar las reseñas.' . semsad_detalle_error($e)], 500);
}
