<?php
// api/configuracion.php — Datos de facturación (CAI, rangos, tickets). Solo administradores.
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['usuario_id'])) {
    echo json_encode(['success' => false, 'message' => 'No autorizado']);
    exit;
}
require_once __DIR__ . '/../config/conexion.php';
if (!esAdminSesion()) {
    echo json_encode(['success' => false, 'message' => 'Solo los administradores pueden cambiar la configuración.']);
    exit;
}

// Campos editables y su tipo
$CAMPOS = [
    'nombre_empresa'        => 'texto',
    'rtn'                   => 'texto',
    'direccion'             => 'texto',
    'telefono'              => 'texto',
    'cai'                   => 'texto',
    'rango_autorizado'      => 'texto',
    'fecha_limite'          => 'fecha',
    'prefijo_factura'       => 'texto',
    'siguiente_correlativo' => 'entero',
    'rango_maximo'          => 'entero',
    'prefijo_ticket'        => 'texto',
    'siguiente_ticket'      => 'entero',
    'comprobante_default'   => 'comprobante',
];

// Solo se usan las columnas que existen en esta base (las de ticket pueden no estar migradas)
$existentes = array_column($pdo->query("SHOW COLUMNS FROM configuracion")->fetchAll(PDO::FETCH_ASSOC), 'Field');
$campos = array_intersect_key($CAMPOS, array_flip($existentes));

$accion = $_REQUEST['accion'] ?? '';

try {
    if ($accion === 'obtener') {
        $fila = $pdo->query("SELECT * FROM configuracion LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
        echo json_encode(['success' => true, 'data' => array_intersect_key($fila, $campos), 'campos' => array_keys($campos)]);
        exit;
    }

    if ($accion === 'guardar') {
        $sets = []; $vals = [];
        foreach ($campos as $campo => $tipo) {
            if (!array_key_exists($campo, $_POST)) continue;
            $v = trim((string)$_POST[$campo]);
            switch ($tipo) {
                case 'entero':
                    if (!ctype_digit($v)) throw new Exception("El campo \"{$campo}\" debe ser un número entero.");
                    $v = (int)$v;
                    break;
                case 'fecha':
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) throw new Exception('La fecha límite no es válida.');
                    break;
                case 'comprobante':
                    if (!in_array($v, ['Factura', 'Ticket'], true)) throw new Exception('Comprobante por defecto no válido.');
                    break;
            }
            $sets[] = "`{$campo}` = ?";
            $vals[] = $v;
        }
        if (!$sets) throw new Exception('No hay datos para guardar.');

        $existe = (int)$pdo->query("SELECT COUNT(*) FROM configuracion")->fetchColumn();
        if (!$existe) throw new Exception('No existe la fila de configuración en esta base de datos.');
        $pdo->prepare("UPDATE configuracion SET " . implode(', ', $sets) . " LIMIT 1")->execute($vals);

        echo json_encode(['success' => true, 'message' => 'Configuración guardada.']);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Acción no válida']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
