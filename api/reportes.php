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

    // ---------------------------------------------------------------- cartera
    // Foto al día de hoy (no usa el rango de fechas): cuánto se debe y qué tan atrasado está
    case 'cartera':
        $fc = filtroEmpresas('con', $empresaIds, $multi);
        $sql = "SELECT con.id AS contrato_id, con.codigo_bp, " . ($multi ? 'con.empresa_id' : 'NULL') . " AS empresa_id,
                       COALESCE(cl.Nombre, con.codigo_bp) AS cliente, cl.Telefono AS telefono,
                       con.producto_descripcion, con.total_credito,
                       SUM(cu.monto_cuota - COALESCE(cu.monto_pagado, 0)) AS saldo,
                       SUM(CASE WHEN cu.fecha_vencimiento < CURDATE() THEN cu.monto_cuota - COALESCE(cu.monto_pagado, 0) ELSE 0 END) AS vencido,
                       SUM(CASE WHEN cu.fecha_vencimiento < CURDATE() THEN 1 ELSE 0 END) AS cuotas_vencidas,
                       COALESCE(MAX(CASE WHEN cu.fecha_vencimiento < CURDATE() THEN DATEDIFF(CURDATE(), cu.fecha_vencimiento) END), 0) AS dias_mora
                FROM contratos con
                JOIN cuotas_contrato cu ON cu.contrato_id = con.id AND cu.estado <> 'PAGADO'
                LEFT JOIN clientes cl ON cl.codigo_bp = con.codigo_bp
                WHERE con.estado = 'ACTIVO' {$fc}
                GROUP BY con.id, con.codigo_bp, empresa_id, cliente, telefono, con.producto_descripcion, con.total_credito
                HAVING saldo > 0.009
                ORDER BY dias_mora DESC, saldo DESC";
        $st = $pdo->query($sql);
        $nombresEmp = $multi ? array_column($empresas, 'nombre', 'id') : [];
        $rangos = [
            'al_dia' => ['nombre' => 'Al día',       'min' => 0,  'max' => 0],
            '1_30'   => ['nombre' => '1 a 30 días',  'min' => 1,  'max' => 30],
            '31_60'  => ['nombre' => '31 a 60 días', 'min' => 31, 'max' => 60],
            '61_90'  => ['nombre' => '61 a 90 días', 'min' => 61, 'max' => 90],
            'mas_90' => ['nombre' => 'Más de 90',    'min' => 91, 'max' => PHP_INT_MAX],
        ];
        $resumen = [];
        foreach ($rangos as $k => $r) $resumen[$k] = ['rango' => $r['nombre'], 'contratos' => 0, 'saldo' => 0, 'vencido' => 0];
        $contratos = [];
        foreach ($st as $c) {
            $dias = (int)$c['dias_mora'];
            foreach ($rangos as $k => $r) {
                if ($dias >= $r['min'] && $dias <= $r['max']) { $rango = $k; break; }
            }
            $resumen[$rango]['contratos']++;
            $resumen[$rango]['saldo'] += (float)$c['saldo'];
            $resumen[$rango]['vencido'] += (float)$c['vencido'];
            $contratos[] = [
                'contrato_id' => (int)$c['contrato_id'], 'codigo_bp' => $c['codigo_bp'], 'cliente' => $c['cliente'],
                'telefono' => $c['telefono'], 'empresa' => $nombresEmp[$c['empresa_id']] ?? '',
                'descripcion' => $c['producto_descripcion'],
                'saldo' => round((float)$c['saldo'], 2), 'vencido' => round((float)$c['vencido'], 2),
                'cuotas_vencidas' => (int)$c['cuotas_vencidas'], 'dias_mora' => $dias, 'rango' => $rangos[$rango]['nombre'],
            ];
        }
        foreach ($resumen as &$r) { $r['saldo'] = round($r['saldo'], 2); $r['vencido'] = round($r['vencido'], 2); }
        echo json_encode(['success' => true, 'resumen' => array_values($resumen), 'contratos' => $contratos]);
        break;

    // ------------------------------------------------------------------- caja
    case 'caja':
        $fcj = filtroEmpresas('c', $empresaIds, $multi) . ($usuarioFiltro ? " AND c.usuario_id = {$usuarioFiltro}" : '');
        $st = $pdo->prepare("SELECT c.*, u.nombre AS responsable FROM cierres_caja c
                             JOIN usuarios u ON u.id = c.usuario_id
                             WHERE DATE(c.fecha_cierre) BETWEEN ? AND ? {$fcj}
                             ORDER BY c.fecha_cierre DESC");
        $st->execute([$desde, $hasta]);
        $nombresEmp = $multi ? array_column($empresas, 'nombre', 'id') : [];
        $cierres = []; $porResp = [];
        foreach ($st as $c) {
            $det = json_decode($c['detalle_transacciones'] ?? '[]', true) ?: [];
            $cajeros = array_values(array_unique(array_filter(array_column($det, 'cajero'))));
            if (isset($c['efectivo_sistema']) && $c['efectivo_sistema'] !== null) {
                $sistema = (float)$c['efectivo_sistema'] + (float)$c['tarjeta_sistema'];
                $contado = (float)$c['efectivo_contado'] + (float)$c['tarjeta_contado'];
                $difEf = (float)$c['efectivo_contado'] - (float)$c['efectivo_sistema'];
                $difTj = (float)$c['tarjeta_contado'] - (float)$c['tarjeta_sistema'];
                $reconstruido = false;
            } else {
                // Cierre anterior a esta versión: sistema = suma de sus transacciones; contado = total registrado
                $sistema = array_sum(array_map(fn($t) => (float)($t['total'] ?? 0), $det));
                $contado = (float)$c['total_ventas'];
                $difEf = null; $difTj = null;
                $reconstruido = true;
            }
            $dif = round($contado - $sistema, 2);
            $cierres[] = [
                'id' => (int)$c['id'], 'fecha' => $c['fecha_cierre'], 'responsable' => $c['responsable'],
                'empresa' => $nombresEmp[$c['empresa_id'] ?? 0] ?? '', 'cajeros' => $cajeros,
                'transacciones' => (int)$c['cantidad_transacciones'],
                'sistema' => round($sistema, 2), 'contado' => round($contado, 2), 'diferencia' => $dif,
                'dif_efectivo' => $difEf === null ? null : round($difEf, 2),
                'dif_tarjeta' => $difTj === null ? null : round($difTj, 2), 'reconstruido' => $reconstruido,
            ];
            // Por cajero: la diferencia de un cierre se reparte a cada cajero que tuvo transacciones en él
            foreach ($cajeros ?: [$c['responsable']] as $caj) {
                $porResp[$caj] = $porResp[$caj] ?? ['nombre' => $caj, 'cierres' => 0, 'faltante' => 0, 'sobrante' => 0, 'con_diferencia' => 0];
                $porResp[$caj]['cierres']++;
                if ($dif < 0) { $porResp[$caj]['faltante'] += $dif; $porResp[$caj]['con_diferencia']++; }
                if ($dif > 0) { $porResp[$caj]['sobrante'] += $dif; $porResp[$caj]['con_diferencia']++; }
            }
        }
        $porResp = array_values($porResp);
        usort($porResp, fn($a, $b) => $a['faltante'] <=> $b['faltante']);
        echo json_encode(['success' => true, 'cierres' => $cierres, 'por_cajero' => $porResp]);
        break;

    // ------------------------------------------------------------- descuentos
    case 'descuentos':
        $fu = $usuarioFiltro ? " AND v.usuario_id = {$usuarioFiltro}" : '';
        $sql = "SELECT u.id, u.nombre,
                       COUNT(DISTINCT v.id_transaccion) AS ventas,
                       COUNT(DISTINCT CASE WHEN dv.descuento_unitario > 0 THEN v.id_transaccion END) AS ventas_con_descuento,
                       SUM(dv.cantidad * dv.precio_unitario) AS precio_lista,
                       SUM(dv.cantidad * COALESCE(dv.descuento_unitario, 0)) AS descuento,
                       SUM(dv.subtotal - dv.cantidad * {$costo}) AS ganancia
                FROM ventas v
                JOIN detalle_ventas dv ON dv.venta_id = v.id_transaccion
                LEFT JOIN productos p ON p.id = dv.producto_id
                JOIN usuarios u ON u.id = v.usuario_id
                WHERE {$VENTA_VALIDA} AND DATE(v.fecha_venta) BETWEEN ? AND ? {$fe} {$fu}
                GROUP BY u.id, u.nombre";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        $resumen = [];
        foreach ($st as $r) {
            $lista = (float)$r['precio_lista'];
            $resumen[] = [
                'id' => (int)$r['id'], 'nombre' => $r['nombre'], 'ventas' => (int)$r['ventas'],
                'ventas_con_descuento' => (int)$r['ventas_con_descuento'],
                'precio_lista' => round($lista, 2), 'descuento' => round((float)$r['descuento'], 2),
                'porcentaje' => $lista > 0 ? round($r['descuento'] / $lista * 100, 1) : 0,
                'ganancia' => round((float)$r['ganancia'], 2),
            ];
        }
        usort($resumen, fn($a, $b) => $b['porcentaje'] <=> $a['porcentaje']);

        // Las ventas con más descuento del periodo
        $sql = "SELECT v.id_transaccion, v.numero_factura, v.fecha_venta, v.cliente_nombre, u.nombre AS vendedor, v.total,
                       SUM(dv.cantidad * COALESCE(dv.descuento_unitario, 0)) AS descuento,
                       SUM(dv.cantidad * dv.precio_unitario) AS precio_lista
                FROM ventas v
                JOIN detalle_ventas dv ON dv.venta_id = v.id_transaccion
                JOIN usuarios u ON u.id = v.usuario_id
                WHERE {$VENTA_VALIDA} AND DATE(v.fecha_venta) BETWEEN ? AND ? {$fe} {$fu}
                GROUP BY v.id_transaccion, v.numero_factura, v.fecha_venta, v.cliente_nombre, u.nombre, v.total
                HAVING descuento > 0
                ORDER BY descuento DESC LIMIT 15";
        $st = $pdo->prepare($sql); $st->execute([$desde, $hasta]);
        echo json_encode(['success' => true, 'resumen' => $resumen, 'top_ventas' => $st->fetchAll(PDO::FETCH_ASSOC)]);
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
