-- ============================================================
-- MIGRACIÓN: reseñas de libros (calificación de 1 a 5 y comentario corto)
-- Crea resena_libro. Cada estudiante tiene una sola reseña por libro (puede cambiarla).
-- Es segura de repetir: CREATE TABLE IF NOT EXISTS.
-- Antes de ejecutar: copia de seguridad (phpMyAdmin > Exportar).
-- ============================================================
CREATE TABLE IF NOT EXISTS resena_libro (
  id_resena INT(11) NOT NULL AUTO_INCREMENT,
  id_material INT(11) NOT NULL,
  id_usuario INT(11) NOT NULL,
  calificacion TINYINT(1) NOT NULL,
  comentario VARCHAR(300) DEFAULT NULL,
  fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id_resena),
  UNIQUE KEY uq_resena_libro_usuario (id_material, id_usuario),
  KEY idx_resena_material (id_material),
  CONSTRAINT fk_resena_material FOREIGN KEY (id_material) REFERENCES materialbibliografico (id_material) ON DELETE CASCADE,
  CONSTRAINT fk_resena_usuario FOREIGN KEY (id_usuario) REFERENCES usuario (id_usuario) ON DELETE CASCADE,
  CONSTRAINT chk_resena_calificacion CHECK (calificacion BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
