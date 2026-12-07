-- ============================================================
-- MIGRACIÓN: plan de pago de multas (cuotas programadas)
-- Crea plan_pago (un plan por estudiante) y plan_pago_cuota (las cuotas con fecha límite).
-- No cambia los cobros: los abonos siguen en pago_multa. El plan solo calcula si cada cuota está pagada, atrasada o pendiente.
-- Es segura de repetir: CREATE TABLE IF NOT EXISTS.
-- Antes de ejecutar: copia de seguridad (phpMyAdmin > Exportar).
-- ============================================================
CREATE TABLE IF NOT EXISTS plan_pago (
  id_plan INT(11) NOT NULL AUTO_INCREMENT,
  id_usuario INT(11) NOT NULL,
  monto_total DECIMAL(10,2) NOT NULL,
  fecha_inicio DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  id_responsable INT(11) DEFAULT NULL,
  estado VARCHAR(20) NOT NULL DEFAULT 'Activo',
  PRIMARY KEY (id_plan),
  KEY idx_plan_usuario (id_usuario),
  CONSTRAINT fk_plan_pago_usuario FOREIGN KEY (id_usuario) REFERENCES usuario (id_usuario)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plan_pago_cuota (
  id_cuota INT(11) NOT NULL AUTO_INCREMENT,
  id_plan INT(11) NOT NULL,
  numero INT(11) NOT NULL,
  monto DECIMAL(10,2) NOT NULL,
  fecha_limite DATE NOT NULL,
  PRIMARY KEY (id_cuota),
  KEY idx_cuota_plan (id_plan),
  CONSTRAINT fk_cuota_plan FOREIGN KEY (id_plan) REFERENCES plan_pago (id_plan) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
