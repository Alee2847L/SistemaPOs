<?php
// config/puntaje_helper.php
// Puntaje por interacción. Las reglas (cuántos puntos vale cada acción) viven en
// la tabla puntaje_reglas y se editan desde Reportes > Puntaje.
// Si las tablas no existen (cliente sin la migración), todo se ignora en silencio:
// el puntaje NUNCA debe romper una venta, un cobro o un préstamo.

/**
 * Registra puntos para un usuario.
 *  $accion     clave de puntaje_reglas ('venta', 'recaudo', ...)
 *  $refId      id del registro relacionado (venta, cliente, contrato...)
 *  $usuarioId  a quién se le asignan (por defecto, el usuario en sesión)
 *  $cantidad   multiplicador (ej. 3.5 para "por cada L. 1,000" en una venta de L. 3,500)
 * No registra dos veces la misma acción sobre la misma referencia.
 */
function registrarPuntos(PDO $pdo, string $accion, $refId = null, $usuarioId = null, float $cantidad = 1): void
{
    static $reglas = null;
    try {
        if ($reglas === null) {
            $reglas = [];
            foreach ($pdo->query("SELECT accion, puntos FROM puntaje_reglas WHERE activo = 1") as $r) {
                $reglas[$r['accion']] = (float)$r['puntos'];
            }
        }
        $puntos = ($reglas[$accion] ?? 0) * $cantidad;
        $usuarioId = $usuarioId ?? ($_SESSION['usuario_id'] ?? null);
        if (!$usuarioId || abs($puntos) < 0.005) return;

        if ($refId !== null) {
            $dup = $pdo->prepare("SELECT 1 FROM puntaje_eventos WHERE accion = ? AND referencia_id = ? LIMIT 1");
            $dup->execute([$accion, $refId]);
            if ($dup->fetchColumn()) return;
        }

        $empresaId = function_exists('empresaActualId') ? empresaActualId() : null;
        $pdo->prepare("INSERT INTO puntaje_eventos (usuario_id, empresa_id, accion, referencia_id, puntos, fecha)
                       VALUES (?, ?, ?, ?, ?, NOW())")
            ->execute([(int)$usuarioId, $empresaId, $accion, $refId, round($puntos, 2)]);
    } catch (Exception $e) {
        error_log('Puntaje no registrado (' . $accion . '): ' . $e->getMessage());
    }
}

/** Quita los puntos de una acción (ej. cuando se revierte un recaudo). */
function anularPuntos(PDO $pdo, string $accion, $refId): void
{
    try {
        $pdo->prepare("DELETE FROM puntaje_eventos WHERE accion = ? AND referencia_id = ?")
            ->execute([$accion, $refId]);
    } catch (Exception $e) {
        error_log('No se pudo anular puntaje (' . $accion . '): ' . $e->getMessage());
    }
}

/**
 * Guarda el costo del producto al momento de la venta (para que la ganancia
 * histórica no cambie si luego se edita el precio de compra).
 */
function guardarCostoHistorico(PDO $pdo, $ventaId): void
{
    try {
        $pdo->prepare("UPDATE detalle_ventas dv JOIN productos p ON p.id = dv.producto_id
                       SET dv.costo_unitario = p.precio_compra
                       WHERE dv.venta_id = ? AND dv.costo_unitario IS NULL")
            ->execute([$ventaId]);
    } catch (Exception $e) {
        // Columna aún no migrada: los reportes usan el costo actual del producto.
    }
}
