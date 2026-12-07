<?php
// ARCHIVO: cuentas_por_cobrar_sirve_para_listar_saldos.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: ver cuánto debe cada estudiante en total (saldo pendiente de sus multas), de mayor a menor.
// QUÉ HACE: GET. Solo personal. Suma el saldo de las multas Pendiente de cada usuario, descontando los abonos ya cobrados.
// CONECTA CON: principal/admin.html (módulo Cuentas por cobrar); usa conexion_sirve_para_conectar_base_datos.php
require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
semsad_requerir_rol(['Administrador', 'Bibliotecario']);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}

try {
    // Por cada multa pendiente: saldo = monto - abonos. Luego se agrupa por usuario.
    $q = $conexion->query(
        "SELECT p.id_usuario, u.nombres, u.apellidos, u.correo, u.estado,
                COUNT(m.id_multa) AS multas,
                SUM(GREATEST(m.monto - (SELECT IFNULL(SUM(pm.monto), 0) FROM pago_multa pm WHERE pm.id_multa = m.id_multa), 0)) AS saldo,
                SUM(m.monto) AS total_multas
           FROM multa m
           INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
           INNER JOIN usuario u ON u.id_usuario = p.id_usuario
          WHERE m.estado_pago = 'Pendiente'
          GROUP BY p.id_usuario, u.nombres, u.apellidos, u.correo, u.estado
         HAVING saldo > 0.005
          ORDER BY saldo DESC, u.apellidos"
    );
    $usuarios = [];
    $total = 0.0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $saldo = round((float)$r['saldo'], 2);
        $total += $saldo;
        $usuarios[] = [
            'id_usuario'   => (int)$r['id_usuario'],
            'nombre'       => trim(($r['nombres'] ?? '') . ' ' . ($r['apellidos'] ?? '')),
            'correo'       => $r['correo'] ?? '',
            'estado'       => $r['estado'] ?? '',
            'multas'       => (int)$r['multas'],
            'total_multas' => round((float)$r['total_multas'], 2),
            'saldo'        => $saldo,
        ];
    }
    semsad_responder([
        'status'    => 'success',
        'total'     => round($total, 2),
        'usuarios'  => $usuarios,
    ]);
} catch (Throwable $e) {
    error_log('[SEMSAD] cuentas_por_cobrar: ' . $e->getMessage());
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudieron cargar las cuentas por cobrar.' . semsad_detalle_error($e)], 500);
}
