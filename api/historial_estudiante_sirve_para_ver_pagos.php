<?php
// ARCHIVO: historial_estudiante_sirve_para_ver_pagos.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: ver todo el historial de un estudiante: préstamos, multas, abonos y saldo.
// QUÉ HACE: GET ?id_usuario=N. Solo personal. Solo lee la base.
// CONECTA CON: principal/admin.html (botón Historial en Cuentas por cobrar); usa conexion_sirve_para_conectar_base_datos.php
require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
semsad_requerir_rol(['Administrador', 'Bibliotecario']);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}
$idUsuario = (int)($_GET['id_usuario'] ?? 0);
if ($idUsuario <= 0) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Falta el estudiante.'], 400);
}

try {
    $u = $conexion->prepare('SELECT id_usuario, nombres, apellidos, correo, estado FROM usuario WHERE id_usuario = :u');
    $u->execute([':u' => $idUsuario]);
    $usuario = $u->fetch(PDO::FETCH_ASSOC);
    if (!$usuario) {
        semsad_responder(['status' => 'error', 'mensaje' => 'El estudiante no existe.'], 404);
    }

    // Préstamos del estudiante, con los títulos de sus libros.
    $pr = $conexion->prepare(
        "SELECT p.id_prestamo, p.fecha_limite, p.fecha_devolucion_real, p.estado,
                (SELECT GROUP_CONCAT(mb.titulo SEPARATOR ', ')
                   FROM detalle_prestamo dp
                   INNER JOIN ejemplar e ON e.id_ejemplar = dp.id_ejemplar
                   INNER JOIN materialbibliografico mb ON mb.id_material = e.id_material
                  WHERE dp.id_prestamo = p.id_prestamo) AS titulos
           FROM prestamo p
          WHERE p.id_usuario = :u
          ORDER BY p.id_prestamo DESC"
    );
    $pr->execute([':u' => $idUsuario]);
    $prestamos = [];
    foreach ($pr->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $prestamos[] = [
            'id_prestamo' => (int)$p['id_prestamo'],
            'titulos'     => $p['titulos'] ?: 'Préstamo #' . (int)$p['id_prestamo'],
            'fecha_limite'=> $p['fecha_limite'] ? date('d/m/Y', strtotime($p['fecha_limite'])) : '',
            'devuelto'    => $p['fecha_devolucion_real'] ? date('d/m/Y', strtotime($p['fecha_devolucion_real'])) : '',
            'estado'      => $p['estado'] ?? '',
        ];
    }

    // Multas del estudiante, con sus abonos.
    $mq = $conexion->prepare(
        "SELECT m.id_multa, m.monto, m.estado_pago, m.fecha_pago, m.metodo_pago, p.id_prestamo
           FROM multa m
           INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
          WHERE p.id_usuario = :u
          ORDER BY m.id_multa DESC"
    );
    $mq->execute([':u' => $idUsuario]);
    $ap = $conexion->prepare(
        "SELECT pm.id_pago_multa, pm.monto, pm.metodo, pm.fecha_pago FROM pago_multa pm WHERE pm.id_multa = :m ORDER BY pm.fecha_pago, pm.id_pago_multa"
    );
    $multas = [];
    $totalMultas = 0.0;
    $totalSaldo = 0.0;
    foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $ap->execute([':m' => $m['id_multa']]);
        $abonos = [];
        $pagado = 0.0;
        foreach ($ap->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $pagado += (float)$a['monto'];
            $abonos[] = [
                'id'     => (int)$a['id_pago_multa'],
                'monto'  => round((float)$a['monto'], 2),
                'metodo' => $a['metodo'] ?? '',
                'fecha'  => $a['fecha_pago'] ? date('d/m/Y H:i', strtotime($a['fecha_pago'])) : '',
            ];
        }
        $monto = round((float)$m['monto'], 2);
        $saldo = $m['estado_pago'] === 'Pendiente' ? round(max(0, $monto - $pagado), 2) : 0.0;
        $totalMultas += $monto;
        $totalSaldo += $saldo;
        $multas[] = [
            'id_multa'    => (int)$m['id_multa'],
            'id_prestamo' => (int)$m['id_prestamo'],
            'monto'       => $monto,
            'pagado'      => round($pagado, 2),
            'saldo'       => $saldo,
            'estado_pago' => $m['estado_pago'],
            'abonos'      => $abonos,
        ];
    }

    semsad_responder([
        'status'    => 'success',
        'usuario'   => [
            'id_usuario' => (int)$usuario['id_usuario'],
            'nombre'     => trim($usuario['nombres'] . ' ' . $usuario['apellidos']),
            'correo'     => $usuario['correo'] ?? '',
            'estado'     => $usuario['estado'] ?? '',
        ],
        'resumen'   => [
            'prestamos'     => count($prestamos),
            'total_multas'  => round($totalMultas, 2),
            'saldo'         => round($totalSaldo, 2),
        ],
        'prestamos' => $prestamos,
        'multas'    => $multas,
    ]);
} catch (Throwable $e) {
    error_log('[SEMSAD] historial_estudiante: ' . $e->getMessage());
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudo cargar el historial.' . semsad_detalle_error($e)], 500);
}
