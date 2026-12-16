-- ============================================================================
-- MOTORIX — Administración General y Estadísticas (Séptimo Sistema)
-- Script de verificación y compatibilidad para la base de datos central `motorix`
-- ============================================================================
-- Reglas de compatibilidad aplicadas:
--   * Utiliza la base de datos existente `motorix`.
--   * NO crea bases alternativas.
--   * NO reconstruye, elimina ni sobrescribe tablas ni registros existentes.
--   * El séptimo sistema opera exclusivamente sobre las tablas ya creadas por
--     los seis sistemas previos (solo lectura y supervisión).
-- ============================================================================

USE motorix;

-- Verificación rápida de existencia de las tablas del ecosistema MOTORIX
SELECT
    TABLE_NAME AS tabla,
    TABLE_ROWS AS filas_estimadas,
    ENGINE AS motor,
    TABLE_COLLATION AS colacion
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'motorix'
  AND TABLE_NAME IN (
      'clientes',
      'vehiculos',
      'turnos',
      'ordenes_trabajo',
      'solicitudes_detail',
      'productos_inventario',
      'movimientos_inventario',
      'pedidos_parts',
      'pedido_items',
      'ventas_parts',
      'venta_items'
  )
ORDER BY TABLE_NAME;
