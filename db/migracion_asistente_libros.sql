-- ============================================================
-- MIGRACIÓN LOCAL: descripción de cada libro para el asistente de IA
-- Solo para la base local (bibliosemsad_db). Ejecutar una sola vez.
-- Libros reales: resúmenes generales de sus temas.
-- Libros de demostración (ficticios): se indica en el texto.
-- ============================================================
ALTER TABLE materialbibliografico ADD COLUMN IF NOT EXISTS descripcion TEXT NULL;

UPDATE materialbibliografico SET descripcion = 'Libro de texto sobre ingeniería de software: el proceso de desarrollo, la especificación de requisitos, el diseño de arquitectura, la implementación, las pruebas y la evolución de los sistemas, además de gestión de proyectos y calidad.'
 WHERE id_material = 1;

UPDATE materialbibliografico SET descripcion = 'Libro de texto sobre bases de datos relacionales: el modelo relacional y el lenguaje SQL, el diseño con modelo entidad-relación y normalización, el almacenamiento e indexación, las transacciones, el control de concurrencia y la recuperación ante fallos.'
 WHERE id_material = 2;

UPDATE materialbibliografico SET descripcion = 'Novela de Gabriel García Márquez (1967). Sigue a la familia Buendía a lo largo de varias generaciones en el pueblo ficticio de Macondo, entre el amor, la guerra, la soledad y el destino. Es una obra central del realismo mágico.'
 WHERE id_material = 3;

UPDATE materialbibliografico SET descripcion = 'Libro de demostración (ficticio). Curso introductorio de inglés básico: saludos, presentaciones, vocabulario cotidiano y estructuras gramaticales sencillas.'
 WHERE id_material = 4;

UPDATE materialbibliografico SET descripcion = 'Libro de demostración (ficticio). Continuación del curso de inglés: tiempos verbales, vocabulario de uso diario y práctica de comprensión lectora.'
 WHERE id_material = 5;

UPDATE materialbibliografico SET descripcion = 'Libro de demostración (ficticio). Introducción a las ecuaciones diferenciales: ecuaciones de primer orden, de orden superior y aplicaciones básicas.'
 WHERE id_material = 12;
