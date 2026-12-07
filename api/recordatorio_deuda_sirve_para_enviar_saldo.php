<?php
// ARCHIVO: recordatorio_deuda_sirve_para_enviar_saldo.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: enviar a un estudiante un correo con cuánto debe (saldo pendiente de sus multas).
// QUÉ HACE: POST {id_usuario}. Solo personal. Calcula el saldo real (monto menos abonos) y envía el correo.
//   Si el estudiante no debe nada o no tiene correo, no envía. Queda registrado en la bitácora.
// CONECTA CON: principal/admin.html (botón Recordar en Cuentas por cobrar); usa conexion_sirve_para_conectar_base_datos.php
require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
semsad_requerir_rol(['Administrador', 'Bibliotecario']);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}

try {
    $in = semsad_leer_json();
    $idUsuario = (int)($in['id_usuario'] ?? 0);
    if ($idUsuario <= 0) {
        semsad_responder(['status' => 'error', 'mensaje' => 'Falta el estudiante.'], 400);
    }

    $u = $conexion->prepare('SELECT nombres, apellidos, correo FROM usuario WHERE id_usuario = :u');
    $u->execute([':u' => $idUsuario]);
    $usuario = $u->fetch(PDO::FETCH_ASSOC);
    if (!$usuario) {
        semsad_responder(['status' => 'error', 'mensaje' => 'El estudiante no existe.'], 404);
    }
    if (empty($usuario['correo'])) {
        semsad_responder(['status' => 'error', 'mensaje' => 'Este estudiante no tiene correo registrado.']);
    }

    // Saldo real: cada multa pendiente menos los abonos ya cobrados.
    $q = $conexion->prepare(
        "SELECT m.id_multa, m.monto,
                (SELECT IFNULL(SUM(pm.monto), 0) FROM pago_multa pm WHERE pm.id_multa = m.id_multa) AS pagado
           FROM multa m
           INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
          WHERE p.id_usuario = :u AND m.estado_pago = 'Pendiente'"
    );
    $q->execute([':u' => $idUsuario]);
    $saldo = 0.0;
    $cantidad = 0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $pendiente = max(0, (float)$m['monto'] - (float)$m['pagado']);
        if ($pendiente > 0.005) { $saldo += $pendiente; $cantidad++; }
    }
    $saldo = round($saldo, 2);
    if ($saldo <= 0) {
        semsad_responder(['status' => 'error', 'mensaje' => 'Este estudiante no tiene saldo pendiente. No se envió correo.']);
    }

    $nombre = htmlspecialchars(trim($usuario['nombres'] . ' ' . $usuario['apellidos']), ENT_QUOTES, 'UTF-8');
    $montoTxt = number_format($saldo, 2, '.', ',');
    $asunto = 'Tu saldo pendiente en la Biblioteca SEMSAD';
    $cuerpo = "<html><body style='font-family:Arial,sans-serif;color:#1e293b'>"
            . "<h2 style='color:#1d4ed8'>Biblioteca SEMSAD</h2>"
            . "<p>Hola $nombre,</p>"
            . "<p>Te recordamos que tienes un saldo pendiente de <b>Bs $montoTxt</b> en <b>$cantidad</b> multa(s).</p>"
            . "<p>Puedes pagarlo en ventanilla de la biblioteca con QR o efectivo. Si ya pagaste una parte, este es el monto que aún falta.</p>"
            . "<p style='color:#64748b;font-size:12px'>Este es un aviso automático; no respondas a este correo.</p></body></html>";
    $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n"
             . 'From: Biblioteca SEMSAD <' . $cfg['mail_from'] . ">\r\n"
             . 'X-Mailer: PHP/' . phpversion();

    $ok = @mail($usuario['correo'], '=?UTF-8?B?' . base64_encode($asunto) . '?=', $cuerpo, $headers);
    if (!$ok) {
        error_log('[SEMSAD] recordatorio de deuda no enviado a ' . $usuario['correo']);
        semsad_responder(['status' => 'error', 'mensaje' => 'No se pudo enviar el correo. Revisa la configuración de correo del servidor.'], 500);
    }

    semsad_bitacora('Recordatorio de deuda', 'Multas', "Correo con saldo de Bs $montoTxt enviado al estudiante #$idUsuario", false, (int)($_SESSION['id_usuario'] ?? 0) ?: null);
    semsad_responder(['status' => 'success', 'mensaje' => "Recordatorio enviado a {$usuario['nombres']}: saldo de Bs $montoTxt."]);
} catch (Throwable $e) {
    error_log('[SEMSAD] recordatorio_deuda: ' . $e->getMessage());
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudo enviar el recordatorio.' . semsad_detalle_error($e)], 500);
}
