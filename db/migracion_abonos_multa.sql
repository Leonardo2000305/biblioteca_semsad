-- ============================================================
-- MIGRACIÓN: pagos de multas en cuotas (abonos)
-- Crea la tabla pago_multa: cada cobro parcial o total queda registrado.
-- La multa sigue Pendiente hasta que la suma de sus abonos cubre el total.
-- Es segura de repetir: CREATE TABLE IF NOT EXISTS y el INSERT solo copia multas sin abonos.
-- Antes de ejecutar: copia de seguridad (phpMyAdmin > Exportar).
-- ============================================================
CREATE TABLE IF NOT EXISTS pago_multa (
  id_pago_multa INT(11) NOT NULL AUTO_INCREMENT,
  id_multa INT(11) NOT NULL,
  monto DECIMAL(10,2) NOT NULL,
  metodo VARCHAR(40) NOT NULL,
  monto_recibido DECIMAL(10,2) DEFAULT NULL,
  cambio DECIMAL(10,2) DEFAULT NULL,
  fecha_pago DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  id_cobrador INT(11) DEFAULT NULL,
  PRIMARY KEY (id_pago_multa),
  KEY idx_pago_multa_multa (id_multa),
  KEY idx_pago_multa_fecha (fecha_pago),
  CONSTRAINT fk_pago_multa_multa FOREIGN KEY (id_multa) REFERENCES multa (id_multa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Multas ya pagadas antes de esta migración: se registra su pago completo, para que la caja y los reportes no cambien.
INSERT INTO pago_multa (id_multa, monto, metodo, monto_recibido, cambio, fecha_pago, id_cobrador)
SELECT m.id_multa, m.monto, COALESCE(m.metodo_pago, 'Otro'), m.monto_recibido, m.cambio, m.fecha_pago, m.id_cobrador
  FROM multa m
 WHERE m.estado_pago = 'Pagado' AND m.fecha_pago IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM pago_multa pm WHERE pm.id_multa = m.id_multa);
