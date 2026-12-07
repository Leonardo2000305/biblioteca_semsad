<?php
// ARCHIVO: plan_pago_sirve_para_cuotas.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: programar el pago de las multas de un estudiante en cuotas, con fecha límite cada 15 días.
// QUÉ HACE:
//   GET ?id_usuario=N            -> plan activo del estudiante, con cada cuota: Pagada, Atrasada o Pendiente.
//   POST {accion:'crear', id_usuario, cuotas}  -> crea el plan con el saldo actual, dividido en cuotas iguales.
//   POST {accion:'cancelar', id_usuario}       -> cancela el plan activo.
// Los cobros siguen en pago_multa. Una cuota está pagada cuando los abonos hechos desde el inicio del plan cubren hasta ella.
// CONECTA CON: principal/admin.html (Historial y Cuentas por cobrar); usa conexion_sirve_para_conectar_base_datos.php
require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
semsad_requerir_rol(['Administrador', 'Bibliotecario']);

const SEMSAD_DIAS_ENTRE_CUOTAS = 15;

// Saldo actual de las multas pendientes del estudiante (monto menos abonos).
function plan_saldo(PDO $c, int $idUsuario): float {
    $q = $c->prepare(
        "SELECT m.monto, (SELECT IFNULL(SUM(pm.monto),0) FROM pago_multa pm WHERE pm.id_multa = m.id_multa) AS pagado
           FROM multa m INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
          WHERE p.id_usuario = :u AND m.estado_pago = 'Pendiente'"
    );
    $q->execute([':u' => $idUsuario]);
    $saldo = 0.0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $saldo += max(0, (float)$m['monto'] - (float)$m['pagado']);
    }
    return round($saldo, 2);
}

// Plan activo del estudiante, o null.
function plan_activo(PDO $c, int $idUsuario): ?array {
    $q = $c->prepare("SELECT * FROM plan_pago WHERE id_usuario = :u AND estado = 'Activo' ORDER BY id_plan DESC LIMIT 1");
    $q->execute([':u' => $idUsuario]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Abonos hechos a multas del estudiante desde el inicio del plan.
function plan_pagado_desde(PDO $c, int $idUsuario, string $desde): float {
    $q = $c->prepare(
        "SELECT IFNULL(SUM(pm.monto), 0) FROM pago_multa pm
           INNER JOIN multa m ON m.id_multa = pm.id_multa
           INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
          WHERE p.id_usuario = :u AND pm.fecha_pago >= :d"
    );
    $q->execute([':u' => $idUsuario, ':d' => $desde]);
    return round((float)$q->fetchColumn(), 2);
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $idUsuario = (int)($_GET['id_usuario'] ?? 0);
        if ($idUsuario <= 0) semsad_responder(['status' => 'error', 'mensaje' => 'Falta el estudiante.'], 400);

        $plan = plan_activo($conexion, $idUsuario);
        if (!$plan) {
            semsad_responder(['status' => 'success', 'plan' => null, 'saldo' => plan_saldo($conexion, $idUsuario)]);
        }

        $pagado = plan_pagado_desde($conexion, $idUsuario, $plan['fecha_inicio']);
        $q = $conexion->prepare('SELECT * FROM plan_pago_cuota WHERE id_plan = :p ORDER BY numero');
        $q->execute([':p' => $plan['id_plan']]);
        $hoy = (string)$conexion->query('SELECT CURDATE()')->fetchColumn();
        $acumulado = 0.0;
        $cuotas = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $acumulado += (float)$c['monto'];
            $pagada = $pagado + 0.005 >= $acumulado;
            $estado = $pagada ? 'Pagada' : ($c['fecha_limite'] < $hoy ? 'Atrasada' : 'Pendiente');
            $cuotas[] = [
                'numero' => (int)$c['numero'],
                'monto' => round((float)$c['monto'], 2),
                'fecha_limite' => date('d/m/Y', strtotime($c['fecha_limite'])),
                'estado' => $estado,
            ];
        }
        semsad_responder([
            'status' => 'success',
            'plan' => [
                'id_plan' => (int)$plan['id_plan'],
                'monto_total' => round((float)$plan['monto_total'], 2),
                'pagado' => $pagado,
                'fecha_inicio' => date('d/m/Y', strtotime($plan['fecha_inicio'])),
                'cuotas' => $cuotas,
            ],
            'saldo' => plan_saldo($conexion, $idUsuario),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);

    $in = semsad_leer_json();
    $accion = (string)($in['accion'] ?? '');
    $idUsuario = (int)($in['id_usuario'] ?? 0);
    if ($idUsuario <= 0) semsad_responder(['status' => 'error', 'mensaje' => 'Falta el estudiante.'], 400);

    if ($accion === 'cancelar') {
        $conexion->prepare("UPDATE plan_pago SET estado = 'Cancelado' WHERE id_usuario = :u AND estado = 'Activo'")->execute([':u' => $idUsuario]);
        semsad_bitacora('Plan de pago', 'Multas', "Plan de pago cancelado del estudiante #$idUsuario", false, (int)($_SESSION['id_usuario'] ?? 0) ?: null);
        semsad_responder(['status' => 'success', 'mensaje' => 'Plan de pago cancelado.']);
    }

    if ($accion !== 'crear') semsad_responder(['status' => 'error', 'mensaje' => 'Acción no válida.'], 400);

    $n = (int)($in['cuotas'] ?? 0);
    if ($n < 2 || $n > 12) semsad_responder(['status' => 'error', 'mensaje' => 'El plan debe tener entre 2 y 12 cuotas.']);
    if (plan_activo($conexion, $idUsuario)) semsad_responder(['status' => 'error', 'mensaje' => 'Este estudiante ya tiene un plan activo. Cancélalo antes de crear otro.']);

    $conexion->beginTransaction();
    $saldo = plan_saldo($conexion, $idUsuario);
    if ($saldo <= 0) {
        $conexion->rollBack();
        semsad_responder(['status' => 'error', 'mensaje' => 'Este estudiante no tiene saldo pendiente para programar.']);
    }
    $conexion->prepare('INSERT INTO plan_pago (id_usuario, monto_total, id_responsable) VALUES (:u, :m, :r)')
             ->execute([':u' => $idUsuario, ':m' => $saldo, ':r' => (int)($_SESSION['id_usuario'] ?? 0) ?: null]);
    $idPlan = (int)$conexion->lastInsertId();

    // Cuotas iguales; la última absorbe los centavos de redondeo.
    $base = floor($saldo / $n * 100) / 100;
    $restante = $saldo;
    $ins = $conexion->prepare('INSERT INTO plan_pago_cuota (id_plan, numero, monto, fecha_limite) VALUES (:p, :n, :m, DATE_ADD(CURDATE(), INTERVAL :d DAY))');
    for ($i = 1; $i <= $n; $i++) {
        $monto = $i === $n ? round($restante, 2) : $base;
        $restante = round($restante - $monto, 2);
        $ins->execute([':p' => $idPlan, ':n' => $i, ':m' => $monto, ':d' => $i * SEMSAD_DIAS_ENTRE_CUOTAS]);
    }
    $conexion->commit();

    semsad_bitacora('Plan de pago', 'Multas', "Plan de pago creado: Bs " . number_format($saldo, 2, ',', '.') . " en $n cuotas al estudiante #$idUsuario", false, (int)($_SESSION['id_usuario'] ?? 0) ?: null);
    semsad_responder(['status' => 'success', 'mensaje' => "Plan de pago creado: $n cuotas de Bs " . number_format($base, 2, ',', '.') . " aprox., cada " . SEMSAD_DIAS_ENTRE_CUOTAS . " días."]);
} catch (Throwable $e) {
    if ($conexion->inTransaction()) $conexion->rollBack();
    error_log('[SEMSAD] plan_pago: ' . $e->getMessage());
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudo completar el plan de pago.' . semsad_detalle_error($e)], 500);
}
