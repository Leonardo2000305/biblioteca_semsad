<?php
// ARCHIVO: asistente_sirve_para_consultas_de_libros.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: asistente de la biblioteca con IA (Groq). Responde qué libros hay, da un resumen y una valoración general.
// QUÉ HACE: recibe JSON {accion, pregunta | id_material}.
//   - preguntar:  busca en la base los libros que coinciden con la pregunta y la IA redacta la respuesta usando solo esos libros.
//   - resumen:    devuelve la descripción guardada del libro; si no tiene, la IA escribe un resumen general.
//   - valoracion: muestra datos reales de uso (préstamos, lista de espera, disponibles) y una opinión general de la IA.
//   Si la IA no responde, devuelve igual los datos de la base (sin IA).
//   La clave va en api/config.php como groq_api_key. Requiere sesión iniciada.
// CONECTA CON: conexion_sirve_para_conectar_base_datos.php; principal/asistente.html

require_once 'conexion_sirve_para_conectar_base_datos.php';
semsad_iniciar_sesion();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['id_usuario'])) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Debes iniciar sesión para usar el asistente.'], 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}

/** Llama a Groq (formato compatible con OpenAI). Devuelve el texto o null si no hay clave o falla. */
function asistente_llamar_ia(array $cfg, string $sistema, string $usuario): ?string
{
    $clave = trim((string)($cfg['groq_api_key'] ?? ''));
    if ($clave === '') {
        return null;
    }
    $url = (string)($cfg['groq_url'] ?? 'https://api.groq.com/openai/v1/chat/completions');
    $cuerpo = json_encode([
        'model'       => (string)($cfg['groq_modelo'] ?? 'llama-3.3-70b-versatile'),
        'temperature' => 0.2,
        'max_tokens'  => 1200,
        'messages'    => [
            ['role' => 'system', 'content' => $sistema],
            ['role' => 'user', 'content' => $usuario],
        ],
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $cuerpo,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $clave],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $respuesta = curl_exec($ch);
    $codigo = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($respuesta === false || $codigo !== 200) {
        return null;
    }
    $json = json_decode((string)$respuesta, true);
    $texto = trim((string)($json['choices'][0]['message']['content'] ?? ''));
    return $texto !== '' ? $texto : null;
}

/** Palabras útiles de la pregunta (sin palabras vacías). */
function asistente_palabras(string $texto): array
{
    $vacias = ['que', 'qué', 'hay', 'los', 'las', 'del', 'para', 'tienen', 'tiene', 'libro', 'libros', 'quiero',
        'saber', 'disponible', 'disponibles', 'sobre', 'dame', 'una', 'uno', 'unos', 'unas', 'este', 'esta',
        'como', 'cómo', 'sus', 'con', 'por', 'de', 'la', 'el', 'en', 'y', 'o', 'es', 'un', 'me', 'mi', 'algo', 'hay',
        'están', 'estan', 'están', 'existe', 'existen', 'tengo', 'tienen', 'donde', 'dónde', 'cuales', 'cuáles', 'cual', 'cuál', 'mas', 'más'];
    $limpio = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($texto, 'UTF-8'));
    $palabras = [];
    foreach (preg_split('/\s+/u', trim((string)$limpio)) as $p) {
        if ($p !== '' && mb_strlen($p) >= 3 && !in_array($p, $vacias, true)) {
            $palabras[] = $p;
        }
    }
    return array_values(array_unique($palabras));
}

/** Busca libros del catálogo que coincidan con alguna palabra (título, categoría o autor). */
function asistente_buscar_libros(PDO $c, array $palabras): array
{
    $libre = semsad_sql_ejemplar_libre('e');
    $filtro = '';
    $params = [];
    $orden = 'm.titulo';
    foreach ($palabras as $i => $p) {
        $filtro .= ($filtro === '' ? 'WHERE ' : ' OR ')
            . "(LOWER(m.titulo) LIKE :p$i OR LOWER(IFNULL(c.nombre,'')) LIKE :p$i"
            . " OR LOWER(IFNULL(a.nombres,'')) LIKE :p$i OR LOWER(IFNULL(a.apellidos,'')) LIKE :p$i)";
        $params[":p$i"] = '%' . $p . '%';
    }
    $sql = "SELECT m.id_material, m.titulo, m.agno_publicacion, IFNULL(c.nombre, '') AS categoria,
                GROUP_CONCAT(DISTINCT TRIM(CONCAT(IFNULL(a.nombres,''), ' ', IFNULL(a.apellidos,'')))
                    SEPARATOR ', ') AS autores,
                (SELECT COUNT(*) FROM ejemplar e WHERE e.id_material = m.id_material) AS total_ejemplares,
                (SELECT COUNT(*) FROM ejemplar e WHERE e.id_material = m.id_material AND $libre) AS disponibles,
                (SELECT COUNT(*) FROM detalle_prestamo dp
                    INNER JOIN ejemplar e2 ON e2.id_ejemplar = dp.id_ejemplar
                    WHERE e2.id_material = m.id_material) AS veces_prestado,
                (SELECT COUNT(*) FROM reserva r WHERE r.id_material = m.id_material AND r.estado = 'Pendiente') AS en_espera
            FROM materialbibliografico m
            LEFT JOIN categoria c ON c.id_categoria = m.id_categoria
            LEFT JOIN material_autor ma ON ma.id_material = m.id_material
            LEFT JOIN autor a ON a.id_autor = ma.id_autor
            $filtro
            GROUP BY m.id_material
            ORDER BY (m.titulo LIKE :exacto) DESC, m.titulo
            LIMIT 10";
    // Sin palabras útiles (ej. "qué libros están disponibles") se listan los libros del catálogo.
    if ($palabras) {
        $params[':exacto'] = '%' . $palabras[0] . '%';
    } else {
        $params[':exacto'] = '%';
    }
    $q = $c->prepare($sql);
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Texto de respaldo cuando la IA no responde: lista los datos de la base tal cual. */
function asistente_texto_lista(array $libros): string
{
    if (!$libros) {
        return 'No encontré libros en el catálogo con esas palabras. Prueba con el nombre del libro, el autor o la materia.';
    }
    $lineas = ['Encontré ' . count($libros) . ' libro(s):'];
    foreach ($libros as $l) {
        $lineas[] = '- ' . $l['titulo'] . ($l['autores'] ? ' (' . $l['autores'] . ')' : '')
            . ': ' . (int)$l['disponibles'] . ' de ' . (int)$l['total_ejemplares'] . ' ejemplares disponibles';
    }
    return implode("\n", $lineas);
}

$entrada = semsad_leer_json();
$accion = (string)($entrada['accion'] ?? '');
$cfg = $GLOBALS['cfg'] ?? [];

try {
    if ($accion === 'preguntar') {
        $pregunta = trim((string)($entrada['pregunta'] ?? ''));
        if ($pregunta === '' || mb_strlen($pregunta) > 300) {
            semsad_responder(['status' => 'error', 'mensaje' => 'Escribe una pregunta de hasta 300 caracteres.'], 400);
        }
        $libros = asistente_buscar_libros($conexion, asistente_palabras($pregunta));
        // Si ninguna palabra coincide (por ejemplo "¿qué libros hay?"), se pasa el catálogo completo a la IA.
        if (!$libros) {
            $libros = asistente_buscar_libros($conexion, []);
        }
        $datos = array_map(fn($l) => [
            'titulo' => $l['titulo'], 'autores' => $l['autores'], 'categoria' => $l['categoria'],
            'agno' => $l['agno_publicacion'], 'disponibles' => (int)$l['disponibles'],
            'total' => (int)$l['total_ejemplares'], 'en_espera' => (int)$l['en_espera'],
        ], $libros);
        $sistema = 'Eres un asistente conversacional de la Biblioteca SEMSAD. Hablas en español, de forma natural y cercana, como alguien que conoce bien el catálogo y disfruta recomendar libros. '
            . 'Puedes explayarte: comenta por qué un libro encaja con lo que pide el estudiante, qué tipo de lector lo disfrutaría y cómo se compara con otro de la lista. '
            . 'Pero tus opiniones y explicaciones se limitan a los libros de la lista que recibes: no menciones libros, autores ni temas que no estén en esa lista, ni inventes datos. '
            . 'Si lo que pide el estudiante no está en la lista, dilo con naturalidad y sugiere la alternativa más cercana que sí esté. '
            . 'Si la lista viene vacía, no te quedes callado: responde con naturalidad (si te saludan, saluda) y pregunta qué tema o libro busca el estudiante. '
            . 'Menciona la disponibilidad (cuántos ejemplares hay) cuando sea útil.';
        $usuario = "Pregunta: $pregunta\nLibros del catálogo (JSON):\n" . json_encode($datos, JSON_UNESCAPED_UNICODE);
        $texto = asistente_llamar_ia($cfg, $sistema, $usuario);
        semsad_responder([
            'status' => 'success',
            'respuesta' => $texto ?? asistente_texto_lista($libros),
            'libros' => $datos,
            'ia' => $texto !== null,
        ]);
    }

    if ($accion === 'resumen' || $accion === 'valoracion') {
        $idMaterial = (int)($entrada['id_material'] ?? 0);
        if ($idMaterial <= 0) {
            semsad_responder(['status' => 'error', 'mensaje' => 'Falta el libro.'], 400);
        }
        $q = $conexion->prepare("SELECT m.titulo, m.agno_publicacion, m.descripcion, IFNULL(c.nombre,'') AS categoria,
                GROUP_CONCAT(DISTINCT TRIM(CONCAT(IFNULL(a.nombres,''), ' ', IFNULL(a.apellidos,'')))
                    SEPARATOR ', ') AS autores
            FROM materialbibliografico m
            LEFT JOIN categoria c ON c.id_categoria = m.id_categoria
            LEFT JOIN material_autor ma ON ma.id_material = m.id_material
            LEFT JOIN autor a ON a.id_autor = ma.id_autor
            WHERE m.id_material = :id GROUP BY m.id_material");
        $q->execute([':id' => $idMaterial]);
        $libro = $q->fetch(PDO::FETCH_ASSOC);
        if (!$libro) {
            semsad_responder(['status' => 'error', 'mensaje' => 'El libro no existe.'], 404);
        }
        $ficha = "Título: {$libro['titulo']}\nAutor(es): " . ($libro['autores'] ?: 'no registrado')
            . "\nCategoría: {$libro['categoria']}\nAño: {$libro['agno_publicacion']}";

        if ($accion === 'resumen') {
            if (!empty($libro['descripcion'])) {
                semsad_responder(['status' => 'success', 'respuesta' => $libro['descripcion'], 'fuente' => 'base de datos']);
            }
            $texto = asistente_llamar_ia($cfg,
                'Escribe un resumen general de 3 frases en español del libro indicado. Si no conoces el libro, dilo en vez de inventar su contenido. No des spoilers.',
                $ficha);
            semsad_responder([
                'status' => 'success',
                'respuesta' => $texto ?? 'Este libro no tiene resumen registrado y la IA no está disponible.',
                'fuente' => $texto ? 'ia' : 'ninguna',
            ]);
        }

        // valoracion: datos reales de uso + opinión general
        $libros = asistente_buscar_libros($conexion, [mb_strtolower($libro['titulo'], 'UTF-8')]);
        $uso = null;
        foreach ($libros as $l) {
            if ((int)$l['id_material'] === $idMaterial) {
                $uso = $l;
            }
        }
        if (!$uso) {
            $uso = ['veces_prestado' => 0, 'en_espera' => 0, 'disponibles' => 0, 'total_ejemplares' => 0];
        }
        // Calificación de los estudiantes (si la tabla de reseñas existe todavía).
        $calif = ['promedio' => null, 'total' => 0];
        try {
            $rq = $conexion->prepare("SELECT ROUND(AVG(calificacion), 1) AS promedio, COUNT(*) AS total FROM resena_libro WHERE id_material = :m");
            $rq->execute([':m' => $idMaterial]);
            $calif = $rq->fetch(PDO::FETCH_ASSOC) ?: $calif;
        } catch (PDOException $e) {
            $calif = ['promedio' => null, 'total' => 0];
        }
        $textoCalif = (int)$calif['total'] > 0
            ? "Calificación de estudiantes: {$calif['promedio']} de 5 estrellas ({$calif['total']} reseña(s))."
            : 'Todavía no hay calificaciones de estudiantes.';
        $datos = "Se prestó {$uso['veces_prestado']} vez/veces; {$uso['en_espera']} persona(s) en lista de espera; "
            . "{$uso['disponibles']} de {$uso['total_ejemplares']} ejemplares disponibles. " . $textoCalif;
        $texto = asistente_llamar_ia($cfg,
            'Da una opinión general breve (2 o 3 frases) en español sobre si este libro sirve para estudiar, según su tema y los datos de uso. '
            . 'Aclara que es una opinión general y no una reseña de lectores. No inventes reseñas ni citas.',
            $ficha . "\nDatos de uso en la biblioteca: " . $datos);
        semsad_responder([
            'status' => 'success',
            'respuesta' => $texto ?? ('Datos de uso: ' . $datos),
            'datos' => [
                'veces_prestado' => (int)$uso['veces_prestado'],
                'en_espera' => (int)$uso['en_espera'],
                'disponibles' => (int)$uso['disponibles'],
                'total_ejemplares' => (int)$uso['total_ejemplares'],
                'calificacion' => $calif['promedio'] !== null ? (float)$calif['promedio'] : null,
                'resenas' => (int)$calif['total'],
            ],
            'ia' => $texto !== null,
        ]);
    }

    semsad_responder(['status' => 'error', 'mensaje' => 'Acción no válida.'], 400);
} catch (Throwable $e) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Error en el asistente.' . semsad_detalle_error($e)], 500);
}
