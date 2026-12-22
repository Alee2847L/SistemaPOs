<?php
// config/empresa_helper.php
// Soporte multi-empresa dentro de una misma base de datos de cliente.
//
// - Si la tabla `empresas` no existe o está vacía (clientes actuales como
//   Inversiones J.A), todo funciona igual que antes: no hay selector y no se
//   filtra nada por empresa.
// - Si hay empresas activas, después del login el index muestra el selector.
//   Al elegir una, los módulos visibles = módulos del plan (BD central)
//   ∩ módulos configurados para esa empresa.
// - Los clientes son compartidos. Lo que tiene que ver con caja
//   (ventas, contratos, recaudos, anulaciones, cierres) se marca con empresa_id.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/** Lista de empresas activas, o [] si este cliente no usa multi-empresa. */
function empresasDisponibles(PDO $pdo): array
{
    try {
        $stmt = $pdo->query("SELECT * FROM empresas WHERE estado = 'ACT' ORDER BY orden, id");
        $empresas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return []; // La tabla no existe: cliente sin multi-empresa
    }
    foreach ($empresas as &$e) {
        $e['modulos'] = json_decode($e['modulos'] ?? '[]', true) ?: [];
        $e['logo']    = logoEmpresaValido($e['logo'] ?? null);
    }
    return $empresas;
}

/**
 * Devuelve la ruta del logo (relativa a la raíz del sistema) solo si el archivo
 * existe dentro de assets/empresas/. Si no, null (se muestra el ícono).
 */
function logoEmpresaValido(?string $logo): ?string
{
    if (!$logo) return null;
    $archivo = basename($logo); // evita rutas raras como ../../
    if (!preg_match('/\.(png|jpe?g|webp|svg)$/i', $archivo)) return null;
    return is_file(__DIR__ . '/../assets/empresas/' . $archivo) ? 'assets/empresas/' . $archivo : null;
}

/**
 * ¿El usuario en sesión puede entrar a esta empresa?
 * Admin: siempre. Empleado sin permisos configurados: sí (ve todo).
 * Empleado con lista vacía de módulos: NO tiene acceso a esa empresa.
 */
function puedeEntrarEmpresa(PDO $pdo, int $empresaId): bool
{
    if (esAdminSesion()) return true;
    $permisos = modulosUsuarioEmpresa($pdo, (int)($_SESSION['usuario_id'] ?? 0), $empresaId);
    return $permisos === null || count($permisos) > 0;
}

/** Empresas a las que el usuario en sesión puede entrar (para el selector). */
function empresasDelUsuario(PDO $pdo): array
{
    return array_values(array_filter(empresasDisponibles($pdo), fn($e) => puedeEntrarEmpresa($pdo, (int)$e['id'])));
}

/** true si este cliente maneja varias empresas. */
function usaMultiEmpresa(PDO $pdo): bool
{
    return count(empresasDisponibles($pdo)) > 0;
}

/** Id de la empresa elegida en esta sesión, o null. */
function empresaActualId(): ?int
{
    return isset($_SESSION['empresa_id']) ? (int)$_SESSION['empresa_id'] : null;
}

/**
 * Guarda la empresa elegida en la sesión y recalcula los módulos visibles.
 * Devuelve false si la empresa no existe o está inactiva.
 */
function seleccionarEmpresa(PDO $pdo, int $empresaId): bool
{
    foreach (empresasDisponibles($pdo) as $e) {
        if ((int)$e['id'] === $empresaId) {
            if (!puedeEntrarEmpresa($pdo, $empresaId)) return false; // sin permiso de entrada
            // Módulos del plan contratado (se guardan en el login, ver api/auth.php)
            $plan = $_SESSION['modulos_plan'] ?? ($_SESSION['modulos_activos'] ?? []);
            $modulos = array_intersect($e['modulos'], $plan);

            // Permisos del empleado en esta empresa (los admin ven todo)
            $permisos = modulosUsuarioEmpresa($pdo, (int)($_SESSION['usuario_id'] ?? 0), (int)$e['id']);
            if (!esAdminSesion() && $permisos !== null) {
                $modulos = array_intersect($modulos, $permisos);
            }

            $_SESSION['empresa_id']      = (int)$e['id'];
            $_SESSION['empresa_nombre']  = $e['nombre'];
            $_SESSION['empresa_logo']    = $e['logo'];
            $_SESSION['modulos_activos'] = array_values($modulos);
            return true;
        }
    }
    return false;
}

function esAdminSesion(): bool
{
    $rol = strtolower($_SESSION['usuario_rol'] ?? '');
    return $rol === 'admin' || $rol === 'administrador';
}

/**
 * Módulos que un empleado tiene asignados en una empresa.
 * Devuelve null si no tiene nada configurado (= ve todos los módulos de la empresa).
 */
function modulosUsuarioEmpresa(PDO $pdo, int $usuarioId, int $empresaId): ?array
{
    try {
        $stmt = $pdo->prepare("SELECT modulos FROM usuario_empresa_modulos WHERE usuario_id = ? AND empresa_id = ?");
        $stmt->execute([$usuarioId, $empresaId]);
        $json = $stmt->fetchColumn();
    } catch (Exception $e) {
        return null;
    }
    if ($json === false) return null;
    return json_decode($json, true) ?: [];
}

/** Catálogo de módulos con su nombre visible (mismas claves que usa index.php). */
function catalogoModulos(): array
{
    return [
        'pos'           => 'Punto de Venta',
        'cotizaciones'  => 'Cotizaciones y Órdenes',
        'productos'     => 'Productos',
        'clientes'      => 'Clientes',
        'prestamos'     => 'Préstamos y Créditos / Devolución de Préstamo',
        'transacciones' => 'Transacciones',
        'recaudo'       => 'Recaudo',
        'cobros'        => 'Cobros',
        'historial'     => 'Historial de Recaudos',
        'auditoria'     => 'Auditoría Inventario',
        'arqueo'        => 'Arqueo de Caja',
        'devoluciones'  => 'Devoluciones (ventas)',
        'repprestamos'  => 'Reporte de Préstamos',
        'terrenos'      => 'Crédito de Terrenos (en construcción)',
    ];
}

/** Sale de la empresa actual (para volver al selector). */
function limpiarEmpresa(): void
{
    unset($_SESSION['empresa_id'], $_SESSION['empresa_nombre'], $_SESSION['empresa_logo']);
    if (isset($_SESSION['modulos_plan'])) {
        $_SESSION['modulos_activos'] = $_SESSION['modulos_plan'];
    }
}

/**
 * Fragmento SQL para filtrar por la empresa actual, ej: " AND v.empresa_id = 2".
 * Devuelve "" si no hay empresa seleccionada (clientes sin multi-empresa).
 * El id se castea a int, así que es seguro concatenarlo.
 */
function filtroEmpresa(string $alias = ''): string
{
    $id = empresaActualId();
    if ($id === null) return '';
    $col = $alias !== '' ? "{$alias}.empresa_id" : 'empresa_id';
    return " AND {$col} = {$id}";
}

/**
 * Marca un registro recién insertado con la empresa actual.
 * Uso: marcarEmpresa($pdo, 'ventas', 'id_transaccion', $ventaId);
 * No hace nada si no hay empresa seleccionada.
 */
function marcarEmpresa(PDO $pdo, string $tabla, string $columnaId, $id): void
{
    $empresaId = empresaActualId();
    if ($empresaId === null || !$id) return;
    $permitidas = ['ventas', 'contratos', 'transacciones_recaudo', 'anulaciones_prestamo', 'cierres_caja'];
    if (!in_array($tabla, $permitidas, true)) return;
    $pdo->prepare("UPDATE `{$tabla}` SET empresa_id = ? WHERE `{$columnaId}` = ?")
        ->execute([$empresaId, $id]);
}
