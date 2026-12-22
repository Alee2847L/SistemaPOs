<?php
// api/reportes.php — Reportes para administradores (vendedores, empresas, productos, puntaje)
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['usuario_id'])) {
    echo json_encode(['success' => false, 'message' => 'No autorizado']);
    exit;
}
require_once __DIR__ . '/../config/conexion.php';

if (!esAdminSesion() || !in_array('reportes', $_SESSION['modulos_plan'] ?? $_SESSION['modulos_activos'] ?? [])) {
    echo json_encode(['success' => false, 'message' => 'Acceso denegado: solo administradores con el módulo Reportes.']);
    exit;
}

// ---------- Filtros comunes ----------
$accion  = $_REQUEST['accion'] ?? '';
$desde   = validarFecha($_REQUEST['desde'] ?? '') ?? date('Y-m-01');
$hasta   = validarFecha($_REQUEST['hasta'] ?? '') ?? date('Y-m-d');
$periodo = in_array($_REQUEST['periodo'] ?? '', ['dia', 'semana', 'quincena', 'mes']) ? $_REQUEST['periodo'] : 'semana';
$usuarioFiltro = (int)($_REQUEST['usuario_id'] ?? 0);

$empresas = empresasDisponibles($pdo);
$multi = !empty($empresas);
$empresaIds = array_values(array_filter(array_map('intval', explode(',', $_REQUEST['empresas'] ?? ''))));

function validarFecha($f): ?string
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) ? $f : null;
}

/** " AND alias.empresa_id IN (1,2)" según las empresas elegidas (ids ya son int). */
function filtroEmpresas(string $alias, array $ids, bool $multi): string
{
    if (!$multi || empty($ids)) return '';
    return " AND {$alias}.empresa_id IN (" . implode(',', $ids) . ")";
}

/** Expresión SQL que agrupa una fecha por día/semana/quincena/mes. */
function exprPeriodo(string $col, string $periodo): string
{
    switch ($periodo) {
        case 'dia':      return "DATE_FORMAT({$col}, '%Y-%m-%d')";
        case 'semana':   return "DATE_FORMAT({$col} - INTERVAL WEEKDAY({$col}) DAY, '%Y-%m-%d')"; // lunes de esa semana
        case 'quincena': return "CONCAT(DATE_FORMAT({$col}, '%Y-%m'), IF(DAY({$col}) <= 15, '-1', '-2'))";
        default:         return "DATE_FORMAT({$col}, '%Y-%m')";
    }
}

/** Costo por línea: histórico si existe la columna, si no el precio de compra actual. */
function exprCosto(PDO $pdo): string
{
    try {
        $tiene = $pdo->query("SHOW COLUMNS FROM detalle_ventas LIKE 'costo_unitario'")->fetch();
    } catch (Exception $e) { $tiene = false; }
    return $tiene ? "COALESCE(dv.costo_unitario, p.precio_compra, 0)" : "COALESCE(p.precio_compra, 0)";
}

// Venta real: excluye cotizaciones, órdenes pendientes, primas de préstamo y las filas de devolución
$VENTA_VALIDA = "v.total > 0
    AND COALESCE(v.tipo_comprobante, '') NOT IN ('Cotización', 'Orden Pendiente', 'Devolución')
    AND COALESCE(v.tipo_comprobante, '') NOT LIKE 'Prima%'";

$costo = exprCosto($pdo);
// Ganancia por venta = Σ (subtotal - cantidad × costo)
$SUB_GANANCIA = "(SELECT dv.venta_id, SUM(dv.subtotal - dv.cantidad * {$costo}) AS ganancia
                  FROM detalle_ventas dv LEFT JOIN productos p ON p.id = dv.producto_id
                  GROUP BY dv.venta_id)";

$fe = filtroEmpresas('v', $empresaIds, $multi);

try {
    switch ($accion) {

    // ---------------------------------------------------------------- filtros
    case 'filtros':
        $usuarios = $pdo->query("SELECT id, nombre FROM usuarios ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'usuarios' => $usuarios,
            'empresas' => array_map(fn($e) => ['id' => (int)$e['id'], 'nombre' => $e['nombre']], $empresas)]);
        break;

    // ------------------------------------------------------------- vendedores
    case 'vendedores':
        $fu = $usuarioFiltro ? " AND v.usuario_id = {$usuarioFiltro}" : '';

        $sql = "SELECT u.id, u.nombre,
                       COUNT(v.id_transaccion) AS ventas,
                       COALESCE(SUM(v.total), 0) AS total_vendido,
                       COALESCE(SUM(g.ganancia), 0) AS ganancia
                FROM ventas v
                JOIN usuarios u ON u.id = v.usuario_id
                LEFT JOIN {$SUB_GANANCIA} g ON g.venta_id = v.id_transaccion
                WHERE {$VENTA_VALIDA} AND DATE(v.fecha_venta) BETWEEN ? AND ? {$fe} {$fu}
                GROUP BY u.id, u.nombre";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        $filas = [];
        foreach ($st as $r) $filas[$r['id']] = $r + ['devoluciones' => 0, 'ganancia_devuelta' => 0, 'puntos' => 0];

        // Devoluciones: se le restan al vendedor de la venta original
        $sql = "SELECT v.usuario_id, u.nombre, SUM(d.total_reembolso) AS devoluciones, COALESCE(SUM(g.ganancia), 0) AS ganancia_devuelta
                FROM devoluciones d
                JOIN ventas v ON v.id_transaccion = d.venta_id
                JOIN usuarios u ON u.id = v.usuario_id
                LEFT JOIN {$SUB_GANANCIA} g ON g.venta_id = v.id_transaccion
                WHERE DATE(d.fecha) BETWEEN ? AND ? {$fe} {$fu}
                GROUP BY v.usuario_id, u.nombre";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        foreach ($st as $r) {
            $id = $r['usuario_id'];
            $filas[$id] = ($filas[$id] ?? ['id' => $id, 'nombre' => $r['nombre'], 'ventas' => 0, 'total_vendido' => 0, 'ganancia' => 0, 'puntos' => 0]);
            $filas[$id]['devoluciones'] = $r['devoluciones'];
            $filas[$id]['ganancia_devuelta'] = $r['ganancia_devuelta'];
        }

        // Puntos del periodo
        foreach (puntosPorUsuario($pdo, $desde, $hasta, $empresaIds, $multi, $usuarioFiltro) as $uid => $p) {
            if (isset($filas[$uid])) $filas[$uid]['puntos'] = $p;
        }

        $resumen = [];
        foreach ($filas as $f) {
            $neto = (float)$f['total_vendido'] - (float)$f['devoluciones'];
            $gan  = (float)$f['ganancia'] - (float)$f['ganancia_devuelta'];
            $resumen[] = [
                'id' => (int)$f['id'], 'nombre' => $f['nombre'],
                'ventas' => (int)$f['ventas'],
                'total_vendido' => round((float)$f['total_vendido'], 2),
                'devoluciones' => round((float)$f['devoluciones'], 2),
                'venta_neta' => round($neto, 2),
                'ganancia_neta' => round($gan, 2),
                'margen' => $neto > 0 ? round($gan / $neto * 100, 1) : 0,
                'ticket_promedio' => $f['ventas'] > 0 ? round($f['total_vendido'] / $f['ventas'], 2) : 0,
                'puntos' => round((float)$f['puntos'], 2),
            ];
        }
        usort($resumen, fn($a, $b) => $b['ganancia_neta'] <=> $a['ganancia_neta']);

        // Serie en el tiempo (venta neta por vendedor)
        $per = exprPeriodo('v.fecha_venta', $periodo);
        $sql = "SELECT {$per} AS periodo, v.usuario_id, SUM(v.total) AS total, COALESCE(SUM(g.ganancia), 0) AS ganancia
                FROM ventas v LEFT JOIN {$SUB_GANANCIA} g ON g.venta_id = v.id_transaccion
                WHERE {$VENTA_VALIDA} AND DATE(v.fecha_venta) BETWEEN ? AND ? {$fe} {$fu}
                GROUP BY periodo, v.usuario_id ORDER BY periodo";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        echo json_encode(['success' => true, 'resumen' => $resumen, 'serie' => $st->fetchAll(PDO::FETCH_ASSOC)]);
        break;

    // --------------------------------------------------------------- empresas
    case 'empresas':
        // Sin multi-empresa: un solo grupo "General"
        $grupo = $multi ? 'v.empresa_id' : '0';
        $per = exprPeriodo('v.fecha_venta', $periodo);
        $datos = []; $serie = [];

        $sql = "SELECT {$grupo} AS grp, {$per} AS periodo, COUNT(*) AS ventas, SUM(v.total) AS total, COALESCE(SUM(g.ganancia), 0) AS ganancia
                FROM ventas v LEFT JOIN {$SUB_GANANCIA} g ON g.venta_id = v.id_transaccion
                WHERE {$VENTA_VALIDA} AND DATE(v.fecha_venta) BETWEEN ? AND ? {$fe}
                GROUP BY grp, periodo";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        foreach ($st as $r) {
            sumar($datos, $r['grp'], ['ventas' => $r['ventas'], 'total_vendido' => $r['total'], 'ganancia_ventas' => $r['ganancia']]);
            sumar($serie, $r['grp'] . '|' . $r['periodo'], ['ganancia' => $r['ganancia'], 'ingresos' => $r['total']]);
        }

        // Devoluciones (restan venta y ganancia a la empresa de la venta original)
        $per = exprPeriodo('d.fecha', $periodo);
        $sql = "SELECT {$grupo} AS grp, {$per} AS periodo, SUM(d.total_reembolso) AS dev, COALESCE(SUM(g.ganancia), 0) AS gan
                FROM devoluciones d JOIN ventas v ON v.id_transaccion = d.venta_id
                LEFT JOIN {$SUB_GANANCIA} g ON g.venta_id = v.id_transaccion
                WHERE DATE(d.fecha) BETWEEN ? AND ? {$fe}
                GROUP BY grp, periodo";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        foreach ($st as $r) {
            sumar($datos, $r['grp'], ['devoluciones' => $r['dev'], 'ganancia_ventas' => -$r['gan']]);
            sumar($serie, $r['grp'] . '|' . $r['periodo'], ['ganancia' => -$r['gan'], 'ingresos' => -$r['dev']]);
        }

        // Préstamos y créditos: monto otorgado e interés generado
        $grupoC = $multi ? 'c.empresa_id' : '0';
        $per = exprPeriodo('c.fecha_inicio', $periodo);
        $sql = "SELECT {$grupoC} AS grp, {$per} AS periodo, COUNT(*) AS n, SUM(c.monto_financiar) AS monto,
                       SUM(c.total_credito - c.monto_financiar) AS interes
                FROM contratos c
                WHERE c.estado <> 'CANCELADO' AND c.fecha_inicio BETWEEN ? AND ? " . filtroEmpresas('c', $empresaIds, $multi) . "
                GROUP BY grp, periodo";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        foreach ($st as $r) {
            sumar($datos, $r['grp'], ['contratos' => $r['n'], 'monto_financiado' => $r['monto'], 'interes' => $r['interes']]);
            sumar($serie, $r['grp'] . '|' . $r['periodo'], ['ganancia' => $r['interes']]);
        }

        // Recaudado en el periodo (dinero que entró por cuotas)
        $grupoR = $multi ? 'tr.empresa_id' : '0';
        $per = exprPeriodo('tr.fecha', $periodo);
        $sql = "SELECT {$grupoR} AS grp, {$per} AS periodo, SUM(tr.monto_total) AS rec
                FROM transacciones_recaudo tr
                WHERE DATE(tr.fecha) BETWEEN ? AND ? " . filtroEmpresas('tr', $empresaIds, $multi) . "
                GROUP BY grp, periodo";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        foreach ($st as $r) {
            sumar($datos, $r['grp'], ['recaudado' => $r['rec']]);
            sumar($serie, $r['grp'] . '|' . $r['periodo'], ['ingresos' => $r['rec']]);
        }

        $nombres = $multi ? array_column($empresas, 'nombre', 'id') : [0 => 'General'];
        // Mostrar también las empresas elegidas que no tuvieron movimientos
        if ($multi) {
            foreach ($empresas as $e) {
                if (empty($empresaIds) || in_array((int)$e['id'], $empresaIds)) $datos[$e['id']] = $datos[$e['id']] ?? [];
            }
        }
        $resumen = [];
        foreach ($datos as $eid => $d) {
            $d += ['ventas' => 0, 'total_vendido' => 0, 'devoluciones' => 0, 'ganancia_ventas' => 0,
                   'contratos' => 0, 'monto_financiado' => 0, 'interes' => 0, 'recaudado' => 0];
            $resumen[] = array_map(fn($x) => is_numeric($x) ? round((float)$x, 2) : $x, $d) + [
                'empresa_id' => (int)$eid,
                'nombre' => $nombres[$eid] ?? 'Sin empresa asignada',
                'ganancia_total' => round($d['ganancia_ventas'] + $d['interes'], 2),
            ];
        }
        usort($resumen, fn($a, $b) => $b['ganancia_total'] <=> $a['ganancia_total']);

        $serieOut = [];
        foreach ($serie as $k => $v) {
            [$eid, $p] = explode('|', $k, 2);
            $serieOut[] = ['empresa_id' => (int)$eid, 'periodo' => $p,
                           'ganancia' => round($v['ganancia'] ?? 0, 2), 'ingresos' => round($v['ingresos'] ?? 0, 2)];
        }
        echo json_encode(['success' => true, 'resumen' => $resumen, 'serie' => $serieOut]);
        break;

    // -------------------------------------------------------------- productos
    case 'productos':
        $fu = $usuarioFiltro ? " AND v.usuario_id = {$usuarioFiltro}" : '';
        $sql = "SELECT p.id, p.nombre, p.codigo_barra, p.stock,
                       SUM(dv.cantidad) AS unidades,
                       SUM(dv.subtotal) AS ingresos,
                       SUM(dv.cantidad * {$costo}) AS costo
                FROM detalle_ventas dv
                JOIN ventas v ON v.id_transaccion = dv.venta_id
                JOIN productos p ON p.id = dv.producto_id
                WHERE {$VENTA_VALIDA} AND DATE(v.fecha_venta) BETWEEN ? AND ? {$fe} {$fu}
                GROUP BY p.id, p.nombre, p.codigo_barra, p.stock";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        $prod = [];
        foreach ($st as $r) $prod[$r['id']] = $r + ['unidades_devueltas' => 0, 'monto_devuelto' => 0, 'costo_devuelto' => 0];

        // Devoluciones por producto
        $sql = "SELECT dd.producto_id, SUM(dd.cantidad) AS uds, SUM(dd.cantidad * dd.precio_unitario) AS monto,
                       SUM(dd.cantidad * COALESCE(p.precio_compra, 0)) AS costo
                FROM detalle_devoluciones dd
                JOIN devoluciones d ON d.id = dd.devolucion_id
                JOIN ventas v ON v.id_transaccion = d.venta_id
                LEFT JOIN productos p ON p.id = dd.producto_id
                WHERE DATE(d.fecha) BETWEEN ? AND ? {$fe} {$fu}
                GROUP BY dd.producto_id";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        foreach ($st as $r) {
            if (!isset($prod[$r['producto_id']])) continue; // devolución de algo vendido antes del rango
            $prod[$r['producto_id']]['unidades_devueltas'] = $r['uds'];
            $prod[$r['producto_id']]['monto_devuelto'] = $r['monto'];
            $prod[$r['producto_id']]['costo_devuelto'] = $r['costo'];
        }

        $resumen = [];
        foreach ($prod as $p) {
            $ingresos = $p['ingresos'] - $p['monto_devuelto'];
            $gan = $ingresos - ($p['costo'] - $p['costo_devuelto']);
            $resumen[] = [
                'id' => (int)$p['id'], 'nombre' => $p['nombre'], 'codigo' => $p['codigo_barra'], 'stock' => (int)$p['stock'],
                'unidades' => (int)$p['unidades'] - (int)$p['unidades_devueltas'],
                'unidades_devueltas' => (int)$p['unidades_devueltas'],
                'ingresos' => round($ingresos, 2),
                'ganancia' => round($gan, 2),
                'margen' => $ingresos > 0 ? round($gan / $ingresos * 100, 1) : 0,
            ];
        }
        usort($resumen, fn($a, $b) => $b['ganancia'] <=> $a['ganancia']);
        echo json_encode(['success' => true, 'resumen' => $resumen]);
        break;

    // ---------------------------------------------------------------- puntaje
    case 'puntaje':
        $fp = filtroEmpresas('pe', $empresaIds, $multi) . ($usuarioFiltro ? " AND pe.usuario_id = {$usuarioFiltro}" : '');
        $sql = "SELECT pe.usuario_id, u.nombre, pe.accion, SUM(pe.puntos) AS puntos, COUNT(*) AS veces
                FROM puntaje_eventos pe JOIN usuarios u ON u.id = pe.usuario_id
                WHERE DATE(pe.fecha) BETWEEN ? AND ? {$fp}
                GROUP BY pe.usuario_id, u.nombre, pe.accion";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        $ranking = [];
        foreach ($st as $r) {
            $id = $r['usuario_id'];
            $ranking[$id] = $ranking[$id] ?? ['id' => (int)$id, 'nombre' => $r['nombre'], 'total' => 0, 'detalle' => []];
            $ranking[$id]['total'] += (float)$r['puntos'];
            $ranking[$id]['detalle'][$r['accion']] = ['puntos' => round((float)$r['puntos'], 2), 'veces' => (int)$r['veces']];
        }
        $ranking = array_values($ranking);
        foreach ($ranking as &$r) $r['total'] = round($r['total'], 2);
        usort($ranking, fn($a, $b) => $b['total'] <=> $a['total']);

        $per = exprPeriodo('pe.fecha', $periodo);
        $st = $pdo->prepare("SELECT {$per} AS periodo, pe.usuario_id, SUM(pe.puntos) AS puntos
                             FROM puntaje_eventos pe WHERE DATE(pe.fecha) BETWEEN ? AND ? {$fp}
                             GROUP BY periodo, pe.usuario_id ORDER BY periodo");
        $st->execute([$desde, $hasta]);
        $reglas = $pdo->query("SELECT accion, descripcion, puntos, activo FROM puntaje_reglas ORDER BY puntos DESC")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'ranking' => $ranking, 'serie' => $st->fetchAll(PDO::FETCH_ASSOC), 'reglas' => $reglas]);
        break;

    case 'guardar_reglas':
        $reglas = json_decode($_POST['reglas'] ?? '[]', true);
        if (!is_array($reglas)) throw new Exception('Datos inválidos');
        $up = $pdo->prepare("UPDATE puntaje_reglas SET puntos = ?, activo = ? WHERE accion = ?");
        foreach ($reglas as $r) {
            $up->execute([round((float)($r['puntos'] ?? 0), 2), empty($r['activo']) ? 0 : 1, (string)($r['accion'] ?? '')]);
        }
        echo json_encode(['success' => true, 'message' => 'Reglas guardadas. Aplican a las acciones que se hagan desde ahora.']);
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'Acción no válida']);
    }
} catch (Exception $e) {
    error_log('Reportes: ' . $e->getMessage());
    $msg = (stripos($e->getMessage(), 'puntaje_') !== false || stripos($e->getMessage(), 'empresa_id') !== false)
        ? 'Falta correr la migración de reportes/multi-empresa en esta base de datos.'
        : 'Error al generar el reporte.';
    echo json_encode(['success' => false, 'message' => $msg]);
}

// ---------- utilidades ----------
function sumar(array &$arr, $clave, array $valores): void
{
    foreach ($valores as $k => $v) $arr[$clave][$k] = ($arr[$clave][$k] ?? 0) + (float)$v;
}

function puntosPorUsuario(PDO $pdo, string $desde, string $hasta, array $empresaIds, bool $multi, int $usuario): array
{
    try {
        $f = filtroEmpresas('pe', $empresaIds, $multi) . ($usuario ? " AND pe.usuario_id = {$usuario}" : '');
        $st = $pdo->prepare("SELECT pe.usuario_id, SUM(pe.puntos) FROM puntaje_eventos pe WHERE DATE(pe.fecha) BETWEEN ? AND ? {$f} GROUP BY pe.usuario_id");
        $st->execute([$desde, $hasta]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Exception $e) {
        return []; // tablas de puntaje aún no migradas
    }
}
