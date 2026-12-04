<?php
// ARCHIVO: registrar_pago_multa_sirve_para_cobrar_multa.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: registrar un cobro de multa en ventanilla, completo o en cuotas (abonos).
// QUÉ HACE: Recibe el id de la multa, el método (QR o Efectivo) y el monto a cobrar (opcional: si no viene, cobra todo el saldo).
//   Cada cobro se guarda como un abono en pago_multa. La multa queda Pagado solo cuando el saldo llega a cero.
//   Si ya no debe ninguna multa, la cuenta bloqueada por mora se reactiva.
//   En efectivo, el dinero recibido debe cubrir el abono; el cambio se calcula en el servidor.
// CONECTA CON: principal/admin.html (cobro de multas); usa conexion_sirve_para_conectar_base_datos.php

require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
semsad_requerir_rol(['Administrador', 'Bibliotecario']);

// Solo se acepta POST para cobrar una multa.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}

// Lee el JSON. Los montos llegan con coma o punto.
$entrada     = semsad_leer_json();
$idMulta     = (int)($entrada['id_multa'] ?? 0);
$idUsuario   = (int)($entrada['id_usuario'] ?? 0);
$metodo      = (string)($entrada['metodo'] ?? '');
$recibido    = isset($entrada['monto_recibido']) ? round((float)str_replace(',', '.', (string)$entrada['monto_recibido']), 2) : null;
$montoPedido = (isset($entrada['monto']) && $entrada['monto'] !== '' && $entrada['monto'] !== null)
    ? round((float)str_replace(',', '.', (string)$entrada['monto']), 2) : null;

if ($idMulta <= 0) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Faltan datos obligatorios (id_multa).']);
}
if (!in_array($metodo, ['QR', 'Efectivo'], true)) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Elige un método de pago: QR o Efectivo.']);
}
if ($montoPedido !== null && $montoPedido <= 0) {
    semsad_responder(['status' => 'error', 'mensaje' => 'El monto a cobrar debe ser mayor a cero.']);
}

try {
    $conexion->beginTransaction();

    // FOR UPDATE bloquea la multa mientras se cobra, para que dos cobros no se pisen.
    // El dueño real sale de la base, no de lo que mande la página.
    $q = $conexion->prepare(
        'SELECT m.estado_pago, m.monto, p.id_usuario
           FROM multa m LEFT JOIN prestamo p ON p.id_prestamo = m.id_prestamo
          WHERE m.id_multa = :m FOR UPDATE'
    );
    $q->execute([':m' => $idMulta]);
    $multa = $q->fetch(PDO::FETCH_ASSOC);
    if (!$multa) {
        $conexion->rollBack();
        semsad_responder(['status' => 'error', 'mensaje' => 'La multa no existe.']);
    }
    if ($multa['estado_pago'] !== 'Pendiente') {
        $conexion->rollBack();
        semsad_responder(['status' => 'error', 'mensaje' => 'Esta multa ya fue cobrada.']);
    }

    // Control de caja: si hoy ya se cerró la caja, no se registran más cobros.
    $cierreHoy = $conexion->query("SELECT 1 FROM cierre_caja WHERE fecha = CURDATE()")->fetchColumn();
    if ($cierreHoy) {
        $conexion->rollBack();
        semsad_responder(['status' => 'error', 'mensaje' => 'La caja de hoy ya fue cerrada. No se pueden registrar cobros después del cierre; si hubo un error, corrige el cierre.']);
    }

    $duenio = (int)($multa['id_usuario'] ?: $idUsuario);
    $total  = round((float)$multa['monto'], 2);

    // Saldo = total de la multa menos los abonos ya cobrados.
    $s = $conexion->prepare('SELECT COALESCE(SUM(monto), 0) FROM pago_multa WHERE id_multa = :m');
    $s->execute([':m' => $idMulta]);
    $saldo = round($total - round((float)$s->fetchColumn(), 2), 2);
    if ($saldo <= 0.005) {
        $conexion->rollBack();
        semsad_responder(['status' => 'error', 'mensaje' => 'Esta multa ya fue cobrada.']);
    }

    // Monto de este cobro: el que indicó el personal o, si no hay, todo el saldo.
    $cobrar = $montoPedido ?? $saldo;
    if ($cobrar > $saldo + 0.001) {
        $conexion->rollBack();
        semsad_responder(['status' => 'error', 'mensaje' => 'El monto no puede ser mayor al saldo de Bs. ' . number_format($saldo, 2, ',', '.') . '.']);
    }
    $cobrar = round($cobrar, 2);

    // En efectivo, el dinero recibido tiene que cubrir el abono; el cambio se calcula aquí.
    $cambio = 0.0;
    if ($metodo === 'Efectivo') {
        if ($recibido === null || $recibido + 0.0001 < $cobrar) {
            $conexion->rollBack();
            semsad_responder(['status' => 'error', 'mensaje' => 'El dinero recibido no alcanza para cubrir Bs. ' . number_format($cobrar, 2, ',', '.') . '.']);
        }
        $cambio = round($recibido - $cobrar, 2);
    }

    $cobrador = (int)($_SESSION['id_usuario'] ?? 0) ?: null;

    // Guarda el abono.
    $conexion->prepare('INSERT INTO pago_multa (id_multa, monto, metodo, monto_recibido, cambio, fecha_pago, id_cobrador)
                        VALUES (:m, :mo, :mp, :r, :ch, NOW(), :c)')
             ->execute([
                 ':m'  => $idMulta,
                 ':mo' => $cobrar,
                 ':mp' => $metodo,
                 ':r'  => $metodo === 'Efectivo' ? $recibido : null,
                 ':ch' => $metodo === 'Efectivo' ? $cambio : null,
                 ':c'  => $cobrador,
             ]);

    $nuevoSaldo = round($saldo - $cobrar, 2);
    $completa   = $nuevoSaldo <= 0.005;

    // Solo si el saldo llegó a cero, la multa pasa a Pagado.
    if ($completa) {
        $conexion->prepare("UPDATE multa SET estado_pago = 'Pagado', metodo_pago = :mp, fecha_pago = NOW(), id_cobrador = :c, monto_recibido = :r, cambio = :ch WHERE id_multa = :m")
                 ->execute([
                     ':mp' => $metodo,
                     ':c'  => $cobrador,
                     ':r'  => $metodo === 'Efectivo' ? $recibido : null,
                     ':ch' => $metodo === 'Efectivo' ? $cambio : null,
                     ':m'  => $idMulta,
                 ]);
    }

    $reactivado = false;
    // Si la multa quedó pagada y el usuario ya no debe ninguna, se reactiva la cuenta bloqueada por mora.
    if ($completa && $duenio > 0) {
        $q = $conexion->prepare(
            "SELECT COUNT(*) FROM multa m INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
              WHERE p.id_usuario = :u AND m.estado_pago = 'Pendiente'"
        );
        $q->execute([':u' => $duenio]);
        if ((int)$q->fetchColumn() === 0) {
            // Solo se reactivan cuentas bloqueadas/suspendidas por mora, no las desactivadas a mano.
            $u = $conexion->prepare("UPDATE usuario SET estado = 'Activo', bloqueo_por_mora = 0 WHERE id_usuario = :u AND estado IN ('Bloqueado', 'Suspendido') AND bloqueo_por_mora = 1");
            $u->execute([':u' => $duenio]);
            $reactivado = $u->rowCount() > 0;
        }
    }

    $conexion->commit();

    $detalle = $metodo === 'Efectivo'
        ? sprintf('Efectivo: recibido Bs. %s, cambio Bs. %s', number_format($recibido, 2, ',', '.'), number_format($cambio, 2, ',', '.'))
        : 'QR confirmado por el personal';
    $tipoEvento = $completa ? 'Cobro de multa' : 'Abono de multa';
    semsad_bitacora($tipoEvento, 'Multas',
        "Multa #$idMulta: cobro de Bs. " . number_format($cobrar, 2, ',', '.') . " ($detalle). "
        . ($completa ? 'Multa pagada completa' : 'Saldo pendiente Bs. ' . number_format($nuevoSaldo, 2, ',', '.'))
        . ($reactivado ? '; cuenta reactivada' : ''),
        true, $duenio);

    if ($completa) {
        $mensaje = 'Multa pagada completa.' . ($reactivado ? ' La cuenta del usuario fue reactivada.' : '');
    } else {
        $mensaje = 'Abono de Bs. ' . number_format($cobrar, 2, ',', '.') . ' registrado. Saldo pendiente: Bs. ' . number_format($nuevoSaldo, 2, ',', '.') . '.';
    }

    semsad_responder([
        'status'     => 'success',
        'mensaje'    => $mensaje,
        'monto'      => $cobrar,
        'cambio'     => $cambio,
        'metodo'     => $metodo,
        'saldo'      => $nuevoSaldo,
        'completada' => $completa,
    ]);
} catch (Throwable $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }
    error_log('[SEMSAD] registrar_pago_multa: ' . $e->getMessage());
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudo registrar el pago.'], 500);
}
