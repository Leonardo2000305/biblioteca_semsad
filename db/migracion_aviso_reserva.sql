-- ============================================================
-- MIGRACIÓN: aviso por correo cuando un libro con lista de espera vuelve a la biblioteca
-- Agrega en reserva la fecha en que se envió el correo de "libro disponible".
-- Requiere haber ejecutado antes db/caducidad_reservas.sql.
-- Es segura de repetir: ADD COLUMN IF NOT EXISTS.
-- Antes de ejecutar: copia de seguridad (phpMyAdmin > Exportar).
-- ============================================================
ALTER TABLE reserva ADD COLUMN IF NOT EXISTS aviso_correo_at DATETIME NULL;
