<?php
// views/recaudo.php
// 1. INICIAR LA SESIÓN PRIMERO QUE TODO
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 2. VALIDAR QUE EXISTA LA SESIÓN DEL USUARIO ANTES DE NADA
if (!isset($_SESSION['usuario_id'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'No autorizado']);
    exit;
}

// 3. VALIDAR QUE LA EMPRESA TENGA CONTRATADO EL MÓDULO DE COTIZACIONES
$modulos_permitidos = $_SESSION['modulos_activos'] ?? [];

if (!in_array('recaudo', $modulos_permitidos)) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false, 
        'message' => 'Acceso denegado: El módulo de Cotizaciones no está incluido en el plan de su empresa.'
    ]);
    exit; // Detiene la ejecución por completo
}
require_once '../config/conexion.php';

if (!isset($_SESSION['usuario_id'])) {
    header('Location: login.php');
    exit;
}
$rolActual = $_SESSION['usuario_rol'] ?? 'vendedor';
// --- OBTENER EL NOMBRE DE LA EMPRESA DESDE LA BD ---
$nombre_empresa = htmlspecialchars($_SESSION['empresa_nombre'] ?? "INVERSIONES J.A"); // Valor por defecto
// mora_diaria_activa / mora_diaria_porcentaje: recargo diario por cuotas vencidas,
// configurable por empresa (una fila de `configuracion` por base de datos). Ver
// migracion_mora_diaria.sql. Si la empresa no lo tiene activado, esto queda en
// false/0 y el recaudo cobra solo la cuota, sin ningún recargo.
$mora_diaria_activa = false;
$mora_diaria_porcentaje = 0.0;
try {
    // Si tu variable de conexión usa otro nombre (ej. $conn), cámbiala aquí
    $stmt_config = $pdo->query("SELECT nombre_empresa, mora_diaria_activa, mora_diaria_porcentaje FROM configuracion LIMIT 1");
    if ($row_config = $stmt_config->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($row_config['nombre_empresa'])) {
            $nombre_empresa = htmlspecialchars($_SESSION['empresa_nombre'] ?? $row_config['nombre_empresa']);
        }
        $mora_diaria_activa = !empty($row_config['mora_diaria_activa']);
        $mora_diaria_porcentaje = (float)($row_config['mora_diaria_porcentaje'] ?? 0);
    }
} catch (Exception $e) {
    // Si falta la migración (columnas mora_diaria_*) se reintenta solo con
    // nombre_empresa, para no romper el resto de la pantalla.
    try {
        $stmt_config = $pdo->query("SELECT nombre_empresa FROM configuracion LIMIT 1");
        if ($row_config = $stmt_config->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($row_config['nombre_empresa'])) {
                $nombre_empresa = htmlspecialchars($_SESSION['empresa_nombre'] ?? $row_config['nombre_empresa']);
            }
        }
    } catch (Exception $e2) { }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Módulo de Recaudo — <?php echo $nombre_empresa; ?></title>
    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        brand: { 50: '#f8fafc', 100: '#f1f5f9', 600: '#2563eb', 700: '#1d4ed8' }
                    }
                }
            }
        }
    </script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style> body { font-family: 'Inter', sans-serif; } </style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased min-h-screen flex flex-col">

    <!-- Barra de Navegación -->
    <header class="bg-white border-b border-slate-200 px-4 sm:px-8 py-3.5 flex justify-between items-center sticky top-0 z-40 shadow-xs">
        <div class="flex items-center gap-2">
            <div class="bg-emerald-600 text-white p-2 rounded-xl shadow-sm"><i class="fa-solid fa-hand-holding-dollar text-sm"></i></div>
            <div>
                <span class="font-bold text-sm sm:text-base text-slate-900 block leading-none">Módulo de Recaudo y Cuotas</span>
                <span class="text-[11px] text-slate-400 font-medium"><?php echo $nombre_empresa; ?></span>
            </div>
        </div>
        <div>
            <a href="clientes.php" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium text-xs px-3.5 py-2 rounded-xl transition flex items-center gap-1.5">
                <i class="fa-solid fa-arrow-left"></i> Volver a Clientes
            </a>
        </div>
    </header>

    <!-- Contenido Principal -->
    <main class="max-w-[1400px] w-full mx-auto px-4 sm:px-6 py-6 flex-grow flex flex-col lg:flex-row gap-6">
        
        <!-- COLUMNA IZQUIERDA: Búsqueda y Selección de Créditos -->
        <div class="flex-2 flex flex-col gap-5">
            
            <!-- Buscador de Cliente -->
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 relative search-container">
                <label class="block text-xs font-semibold text-slate-700 mb-1.5">
                    <i class="fa-solid fa-magnifying-glass text-blue-600 mr-1"></i> Buscar Cliente (por Código BP o DNI/RTN o Nombre):
                </label>
                <div class="relative">
                    <input type="text" id="input_buscar_recaudo" class="w-full bg-slate-50 border border-slate-200 rounded-xl pl-4 pr-3.5 py-2.5 text-sm text-slate-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-blue-500 transition" placeholder="Escriba para buscar cliente..." onkeyup="buscarClienteRecaudo(this.value)" autocomplete="off">
                    <div id="sugerencias_recaudo" class="hidden absolute top-full left-0 w-full bg-white border border-slate-200 max-h-56 overflow-y-auto z-50 shadow-lg rounded-xl mt-1"></div>
                </div>

                <!-- Info Cliente Seleccionado -->
                <div id="info_cliente_seleccionado" class="mt-4 p-4 bg-slate-50 border border-slate-200 rounded-xl hidden">
                    <div class="flex justify-between items-start">
                        <div>
                            <span class="text-xs text-slate-400 font-semibold block">CLIENTE SELECCIONADO</span>
                            <h4 id="lbl_nombre_cliente" class="font-bold text-slate-900 text-base">Nombre del Cliente</h4>
                            <p class="text-xs text-slate-600 mt-0.5">BP: <span id="lbl_bp_cliente" class="font-medium text-slate-800"></span> | DNI/RTN: <span id="lbl_rtn_cliente" class="font-medium text-slate-800"></span></p>
                        </div>
                        <button type="button" onclick="limpiarSeleccionCliente()" class="text-rose-500 hover:text-rose-700 text-xs font-medium bg-rose-50 px-2.5 py-1 rounded-lg">Cambiar</button>
                    </div>
                    <input type="hidden" id="hidden_bp_seleccionado">
                </div>
            </div>

            <!-- Listado de Créditos / Contratos Activos -->
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 flex-grow flex flex-col">
                <h3 class="text-base font-bold text-slate-900 mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-file-contract text-blue-600"></i> Créditos y Contratos Activos
                </h3>
                <div class="overflow-x-auto flex-grow">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-50 border-b border-slate-200 text-slate-500 text-[11px] uppercase tracking-wider font-semibold">
                                <th class="px-4 py-3">ID Contrato</th>
                                <th class="px-4 py-3">Plazo</th>
                                <th class="px-4 py-3">Monto Financiado</th>
                                <th class="px-4 py-3">Cuota Mensual</th>
                                <th class="px-4 py-3 text-center">Acción / Seleccionar</th>
                            </tr>
                        </thead>
                        <tbody id="tablaContratosCliente" class="divide-y divide-slate-100 text-sm">
                            <tr>
                                <td colspan="5" class="text-center text-slate-400 py-8">Seleccione un cliente para ver sus créditos activos</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tabla de Cuotas Pendientes del Contrato Seleccionado -->
            <div id="seccion_cuotas" class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 hidden">
                <div class="flex justify-between items-center mb-3">
                    <h3 class="text-base font-bold text-slate-900 flex items-center gap-2">
                        <i class="fa-solid fa-list-check text-emerald-600"></i> Cuotas Pendientes (Contrato #<span id="lbl_nro_contrato">0</span>)
                    </h3>
                    <div class="flex gap-2">
                        <select id="select_tipo_pago_modalidad" class="bg-slate-50 border border-slate-200 rounded-xl px-3 py-1.5 text-xs font-semibold text-slate-700" onchange="cambiarTipoModoRecaudo()">
                            <option value="cuota">Pago de Cuota(s)</option>
                            <option value="total">Pago Total del Contrato (Cancelación)</option>
                        </select>
                    </div>
                </div>
                <div id="banner_mora_cuotas" class="hidden mb-3 p-3 bg-rose-50 border border-rose-300 rounded-xl text-xs text-rose-700 font-semibold flex items-start gap-2">
                    <i class="fa-solid fa-triangle-exclamation mt-0.5"></i>
                    <span id="banner_mora_cuotas_texto"></span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase tracking-wider font-semibold">
                                <th class="p-2.5 text-center"><input type="checkbox" id="chk_todas_cuotas" onclick="seleccionarTodasCuotas(this)"></th>
                                <th class="p-2.5">N° Cuota</th>
                                <th class="p-2.5">Vencimiento</th>
                                <th class="p-2.5">Monto Cuota</th>
                                <th class="p-2.5">Estado</th>
                            </tr>
                        </thead>
                        <tbody id="tablaCuotasPendientes" class="divide-y divide-slate-100">
                        </tbody>
                    </table>
                </div>
            </div>

        </div>

        <!-- COLUMNA DERECHA: Resumen de Pago y Métodos -->
        <div class="flex-1 min-w-[380px] flex flex-col gap-4">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 flex flex-col gap-4">
                <h3 class="text-base font-bold text-slate-900 flex items-center gap-2">
                    <i class="fa-solid fa-cash-register text-blue-600"></i> Ejecutar Recaudo / Pago
                </h3>

                <!-- Sección para Agregar Método de Pago -->
                <div class="bg-slate-50 border border-slate-200 p-4 rounded-xl">
                    <h5 class="text-xs font-bold text-blue-600 uppercase tracking-wider mb-3 flex items-center gap-1.5">
                        <i class="fa-solid fa-plus-circle"></i> Agregar Método de Pago
                    </h5>
                    <div class="mb-3">
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Método:</label>
                        <select id="recaudo_metodo_pago" class="w-full bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500 transition" onchange="cambiarMetodoPagoRecaudo()">
                            <option value="efectivo">💵 Efectivo</option>
                            <option value="tarjeta">💳 Tarjeta de Crédito / Débito</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="block text-xs font-semibold text-slate-700 mb-1">Monto a Abonar (L.):</label>
                        <input type="number" id="recaudo_monto_input" class="w-full bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-blue-500 transition" step="0.01" placeholder="0.00">
                    </div>

                    <div id="seccion_tarjeta_recaudo" style="display: none;" class="space-y-3 mb-3">
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1">Nombre Titular:</label>
                            <input type="text" id="recaudo_tarjeta_nombre" class="w-full bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-sm text-slate-800" placeholder="Nombre en tarjeta">
                        </div>
                        <div class="flex gap-2">
                            <div class="flex-grow">
                                <label class="block text-xs font-semibold text-slate-700 mb-1">Últimos 4 Dig.:</label>
                                <input type="text" id="recaudo_tarjeta_digitos" class="w-full bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-sm text-slate-800" maxlength="4" placeholder="4589">
                            </div>
                            <div class="flex-grow">
                                <label class="block text-xs font-semibold text-slate-700 mb-1">Voucher/Ref:</label>
                                <input type="text" id="recaudo_tarjeta_voucher" class="w-full bg-white border border-slate-200 rounded-xl px-3.5 py-2 text-sm text-slate-800" placeholder="987654">
                            </div>
                        </div>
                    </div>

                    <button type="button" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-semibold text-xs py-2.5 rounded-xl transition shadow-xs flex items-center justify-center gap-1.5" onclick="agregarPagoRecaudo()">
                        <i class="fa-solid fa-plus text-xs"></i> Agregar Pago al Listado
                    </button>
                </div>

                <!-- Pagos Registrados -->
                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-2">📌 Pagos Registrados:</label>
                    <div class="border border-slate-200 rounded-xl overflow-hidden">
                        <table class="w-full text-left text-xs">
                            <thead>
                                <tr class="bg-slate-50 border-b border-slate-200 text-slate-500 font-semibold">
                                    <th class="p-2.5">Método</th>
                                    <th class="p-2.5">Detalle</th>
                                    <th class="p-2.5">Monto</th>
                                    <th class="p-2.5 text-center">Acción</th>
                                </tr>
                            </thead>
                            <tbody id="tablaPagosRecaudo" class="divide-y divide-slate-100">
                                <tr>
                                    <td colspan="4" class="text-center text-slate-400 py-3">Sin pagos agregados</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Totales y Resumen -->
                <div class="bg-slate-50 border border-slate-200 p-4 rounded-xl space-y-2 text-sm">
                    <div class="flex justify-between text-slate-600 font-medium">
                        <span>Total a Cobrar Selección:</span>
                        <span id="lbl_total_cobrar" class="text-slate-900 font-bold">L. 0.00</span>
                    </div>
                    <div class="flex justify-between text-emerald-600 font-semibold text-xs">
                        <span>Total Abonado:</span>
                        <span id="lbl_recaudo_abonado">L. 0.00</span>
                    </div>
                    <div class="flex justify-between text-rose-600 font-semibold text-xs" id="contenedor_saldo_recaudo">
                        <span>Pendiente / Cambio:</span>
                        <span id="lbl_recaudo_saldo">L. 0.00</span>
                    </div>
                </div>

                <!-- Botón Procesar Recaudo -->
                <button type="button" class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-3 rounded-xl transition shadow-sm flex items-center justify-center gap-2 text-base" onclick="procesarPagoRecaudo()">
                    <i class="fa-solid fa-circle-check"></i> Procesar y Registrar Recaudo
                </button>
            </div>
        </div>

    </main>

    <!-- Script de lógica de recaudo -->
    <script>
        // Recargo por mora diaria: viene de `configuracion` (por empresa/base de datos).
        // Si MORA_DIARIA_ACTIVA es false, todo el cálculo de mora de abajo da 0 y el
        // recaudo cobra solo el monto de la cuota, igual que antes.
        const MORA_DIARIA_ACTIVA = <?php echo json_encode($mora_diaria_activa); ?>;
        const MORA_DIARIA_PORCENTAJE = <?php echo json_encode($mora_diaria_porcentaje); ?>;

        let clienteSeleccionadoActual = null;
        let contratoSeleccionadoActual = null;
        let listaCuotasContrato = [];
        let listaPagosRecaudo = [];
        let timeoutBusqueda = null;

        function escapeHtml(text) {
            return String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
        }

        // --- HELPERS DE FECHA (para detectar cuotas en mora) ---
        // Se comparan como texto 'YYYY-MM-DD' (igual formato que devuelve la BD),
        // así se evitan los problemas de zona horaria de "new Date('YYYY-MM-DD')".
        function fechaHoyISO() {
            const d = new Date();
            const y = d.getFullYear();
            const m = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            return `${y}-${m}-${day}`;
        }

        function diasEntreFechasISO(fechaMenor, fechaMayor) {
            const [y1, m1, d1] = fechaMenor.split('-').map(Number);
            const [y2, m2, d2] = fechaMayor.split('-').map(Number);
            const utc1 = Date.UTC(y1, m1 - 1, d1);
            const utc2 = Date.UTC(y2, m2 - 1, d2);
            return Math.round((utc2 - utc1) / (1000 * 60 * 60 * 24));
        }

        // Recargo por mora de UNA cuota: si la cuota vence HOY, diasMora es 0 y el
        // recargo da 0 (no se cobra mora el mismo día que vence), aunque igual se
        // siga marcando/mostrando en rojo como "en mora" en la tabla. Si venció
        // ANTES de hoy, se cobra el % diario configurado por cada día de atraso.
        function calcularMontoMoraCuota(montoCuota, diasMora) {
            if (!MORA_DIARIA_ACTIVA || !(MORA_DIARIA_PORCENTAJE > 0) || diasMora <= 0) {
                return 0;
            }
            return Math.round(montoCuota * (MORA_DIARIA_PORCENTAJE / 100) * diasMora * 100) / 100;
        }

        document.addEventListener('DOMContentLoaded', () => {
            abrirRecaudoDesdeUrlSiAplica();
        });

        // Si se llega desde el módulo de Cobros (o Clientes) con ?codigo_bp=...,
        // selecciona automáticamente a ese cliente y carga sus contratos activos,
        // para que el cobrador no tenga que volver a buscarlo a mano.
        function abrirRecaudoDesdeUrlSiAplica() {
            const codigoBpUrl = new URLSearchParams(window.location.search).get('codigo_bp');
            if (!codigoBpUrl) return;

            fetch(`/api/pos_clientes.php?accion=buscar&q=${encodeURIComponent(codigoBpUrl)}`)
                .then(res => res.json())
                .then(res => {
                    if (!res.success || !Array.isArray(res.data)) return;
                    const cliente = res.data.find(c => c.codigo_bp === codigoBpUrl);
                    if (cliente) {
                        seleccionarClienteRecaudo(cliente.codigo_bp, cliente.rtn_dni, cliente.Nombre);
                    }
                })
                .catch(() => { /* si falla, el módulo igual queda listo para buscar manualmente */ });
        }

        // --- BUSCADOR DE CLIENTES ---
        function buscarClienteRecaudo(query) {
            clearTimeout(timeoutBusqueda);
            if (!query.trim()) {
                document.getElementById('sugerencias_recaudo').classList.add('hidden');
                return;
            }

            timeoutBusqueda = setTimeout(() => {
                fetch(`/api/pos_clientes.php?accion=buscar&q=${encodeURIComponent(query)}`)
                .then(res => res.json())
                .then(res => {
                    const div = document.getElementById('sugerencias_recaudo');
                    if (res.success && res.data.length > 0) {
                        let html = '';
                        res.data.forEach(c => {
                            html += `
                                <div class="p-3 border-b border-slate-100 hover:bg-slate-50 cursor-pointer flex justify-between items-center text-xs sm:text-sm" onclick="seleccionarClienteRecaudo('${c.codigo_bp}', '${c.rtn_dni}', '${escapeHtml(c.Nombre)}')">
                                    <div><b>${c.codigo_bp}</b> - ${escapeHtml(c.Nombre)}</div>
                                    <span class="text-slate-500">${c.rtn_dni}</span>
                                </div>
                            `;
                        });
                        div.innerHTML = html;
                        div.classList.remove('hidden');
                    } else {
                        div.innerHTML = '<div class="p-3 text-slate-400 text-center text-xs">No se encontró ningún cliente</div>';
                        div.classList.remove('hidden');
                    }
                });
            }, 200);
        }

        function seleccionarClienteRecaudo(bp, rtn, nombre) {
            clienteSeleccionadoActual = { bp, rtn, nombre };
            document.getElementById('hidden_bp_seleccionado').value = bp;
            document.getElementById('lbl_bp_cliente').innerText = bp;
            document.getElementById('lbl_rtn_cliente').innerText = rtn;
            document.getElementById('lbl_nombre_cliente').innerText = nombre;
            
            document.getElementById('input_buscar_recaudo').value = '';
            document.getElementById('sugerencias_recaudo').classList.add('hidden');
            document.getElementById('info_cliente_seleccionado').classList.remove('hidden');

            cargarContratosCliente(bp);
        }

        function limpiarSeleccionCliente() {
            clienteSeleccionadoActual = null;
            contratoSeleccionadoActual = null;
            listaCuotasContrato = [];
            listaPagosRecaudo = [];
            document.getElementById('info_cliente_seleccionado').classList.add('hidden');
            document.getElementById('seccion_cuotas').classList.add('hidden');
            document.getElementById('tablaContratosCliente').innerHTML = '<tr><td colspan="5" class="text-center text-slate-400 py-8">Seleccione un cliente para ver sus créditos activos</td></tr>';
            renderizarPagosRecaudo();
        }

        // --- CARGAR CONTRATOS ACTIVOS ---
        function cargarContratosCliente(codigoBp) {
            fetch(`/api/recaudo.php?accion=listar_contratos&codigo_bp=${encodeURIComponent(codigoBp)}`)
            .then(res => res.json())
            .then(res => {
                const tbody = document.getElementById('tablaContratosCliente');
                
                const contratosActivos = res.success && Array.isArray(res.data) 
                    ? res.data.filter(c => (c.estado || '').toLowerCase() === 'activo') 
                    : [];

                if (contratosActivos.length > 0) {
                    let html = '';
                    contratosActivos.forEach(cont => {
                        html += `
                            <tr class="hover:bg-slate-50 transition border-b border-slate-100">
                                <td class="px-4 py-3 font-bold text-slate-900">
                                    #${cont.id_contrato}
                                    <span class="ml-2 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700">ACTIVO</span>
                                </td>
                                <td class="px-4 py-3">${cont.plazo_meses} Meses</td>
                                <td class="px-4 py-3 font-semibold text-slate-700">L. ${Number(cont.monto_financiar).toFixed(2)}</td>
                                <td class="px-4 py-3 font-bold text-blue-600">L. ${Number(cont.cuota_mensual).toFixed(2)}</td>
                                <td class="px-4 py-3 text-center">
                                    <button type="button" class="bg-blue-600 hover:bg-blue-700 text-white font-medium text-xs px-3 py-1.5 rounded-xl shadow-xs transition" onclick="seleccionarContrato(${cont.id_contrato})">
                                        Seleccionar
                                    </button>
                                </td>
                            </tr>
                        `;
                    });
                    tbody.innerHTML = html;
                } else {
                    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-slate-400 py-6">El cliente no tiene contratos o créditos activos.</td></tr>';
                }
            })
            .catch(error => {
                console.error('Error al cargar contratos:', error);
                document.getElementById('tablaContratosCliente').innerHTML = '<tr><td colspan="5" class="text-center text-red-500 py-6">Error al consultar los contratos.</td></tr>';
            });
        }

        // --- CARGAR CUOTAS ---
        function seleccionarContrato(idContrato) {
            contratoSeleccionadoActual = idContrato;
            document.getElementById('lbl_nro_contrato').innerText = idContrato;
            document.getElementById('seccion_cuotas').classList.remove('hidden');

            fetch(`/api/recaudo.php?accion=listar_cuotas&id_contrato=${idContrato}`)
            .then(res => res.json())
            .then(res => {
                if (res.success) {
                    listaCuotasContrato = res.data;
                    renderizarCuotas();
                }
            });
        }

        function renderizarCuotas() {
            const tbody = document.getElementById('tablaCuotasPendientes');
            if (listaCuotasContrato.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" class="text-center text-slate-400 py-4">No hay cuotas pendientes</td></tr>';
                mostrarAvisoMoraCuotas(false, [], fechaHoyISO());
                return;
            }

            const hoy = fechaHoyISO();
            // ¿Tiene alguna cuota pendiente ya vencida (en mora)? De ser así, solo se
            // pueden seleccionar/pagar esas cuotas; las futuras quedan bloqueadas
            // hasta que el cliente se ponga al día.
            const hayMora = listaCuotasContrato.some(c => (c.estado || '').toLowerCase() !== 'pagado' && c.fecha_vencimiento <= hoy);

            let html = '';
            let totalMoraAcumulada = 0;
            listaCuotasContrato.forEach((cuota, index) => {
                const pagada = (cuota.estado || '').toLowerCase() === 'pagado';
                const enMora = !pagada && cuota.fecha_vencimiento <= hoy;
                const diasMora = enMora ? diasEntreFechasISO(cuota.fecha_vencimiento, hoy) : 0;
                const bloqueadaPorMora = !pagada && hayMora && !enMora;
                const deshabilitada = pagada || bloqueadaPorMora;

                const montoCuota = Number(cuota.monto);
                // diasMora ya da 0 si la cuota vence justo hoy, así que el recargo
                // también da 0 ese día (no se cobra mora el mismo día del vencimiento),
                // aunque la fila se siga marcando en rojo como "en mora".
                const montoMora = calcularMontoMoraCuota(montoCuota, diasMora);
                const montoACobrar = montoCuota + montoMora;
                if (!pagada) totalMoraAcumulada += montoMora;

                let etiquetaEstado = (cuota.estado || '').toUpperCase();
                let claseEstado = 'bg-amber-100 text-amber-700';
                if (pagada) {
                    claseEstado = 'bg-slate-200 text-slate-600';
                } else if (enMora) {
                    etiquetaEstado = `EN MORA (${diasMora === 0 ? 'hoy' : diasMora + (diasMora === 1 ? ' día' : ' días')})`;
                    claseEstado = 'bg-rose-100 text-rose-700';
                }

                // Columna de monto: si hay recargo por mora, se desglosa cuota + mora
                // y se muestra el total a cobrar; si no hay mora (o vence hoy mismo,
                // sin días de atraso todavía), se muestra solo el monto de la cuota.
                let celdaMonto;
                if (montoMora > 0) {
                    celdaMonto = `
                        <div class="text-slate-600">Cuota: L. ${montoCuota.toFixed(2)}</div>
                        <div class="text-rose-600">+ Mora (${diasMora} día${diasMora === 1 ? '' : 's'} × ${MORA_DIARIA_PORCENTAJE}%/día): L. ${montoMora.toFixed(2)}</div>
                        <div class="font-bold text-rose-700">Total a cobrar: L. ${montoACobrar.toFixed(2)}</div>
                    `;
                } else {
                    celdaMonto = `<span class="font-semibold ${enMora ? 'text-rose-700' : 'text-slate-800'}">L. ${montoCuota.toFixed(2)}</span>`;
                }

                html += `
                    <tr class="hover:bg-slate-50 border-b border-slate-100 ${pagada ? 'bg-slate-100/50 text-slate-400' : ''} ${enMora ? 'bg-rose-50/60' : ''}">
                        <td class="p-2.5 text-center">
                            <input type="checkbox" class="chk-cuota" value="${cuota.id_cuota}" data-monto="${montoACobrar}" ${deshabilitada ? 'disabled' : ''} title="${bloqueadaPorMora ? 'Debe pagar primero las cuotas en mora' : ''}" onchange="calcularTotalCobrar()">
                        </td>
                        <td class="p-2.5 font-bold ${enMora ? 'text-rose-700' : ''}">Cuota #${cuota.numero_cuota}</td>
                        <td class="p-2.5 ${enMora ? 'text-rose-700 font-semibold' : ''}">${cuota.fecha_vencimiento}</td>
                        <td class="p-2.5">${celdaMonto}</td>
                        <td class="p-2.5"><span class="px-2 py-0.5 rounded-md text-[10px] font-bold ${claseEstado}">${etiquetaEstado}</span></td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;

            mostrarAvisoMoraCuotas(hayMora, listaCuotasContrato, hoy, totalMoraAcumulada);
            calcularTotalCobrar();
        }

        function mostrarAvisoMoraCuotas(hayMora, cuotas, hoy, totalMoraAcumulada) {
            const banner = document.getElementById('banner_mora_cuotas');
            const texto = document.getElementById('banner_mora_cuotas_texto');
            const selectModo = document.getElementById('select_tipo_pago_modalidad');
            const optTotal = selectModo ? selectModo.querySelector('option[value="total"]') : null;

            if (hayMora) {
                const cuotasVencidas = cuotas.filter(c => (c.estado || '').toLowerCase() !== 'pagado' && c.fecha_vencimiento <= hoy);
                let mensaje = `Este contrato tiene ${cuotasVencidas.length} cuota(s) en mora. Solo puede cobrar las cuotas vencidas; no se permite adelantar cuotas futuras hasta que el cliente se ponga al día.`;
                if (MORA_DIARIA_ACTIVA && totalMoraAcumulada > 0) {
                    mensaje += ` Recargo por mora acumulado (${MORA_DIARIA_PORCENTAJE}% diario): L. ${totalMoraAcumulada.toFixed(2)}.`;
                }
                texto.innerText = mensaje;
                banner.classList.remove('hidden');
                if (optTotal) optTotal.disabled = true;
                if (selectModo && selectModo.value === 'total') selectModo.value = 'cuota';
            } else {
                banner.classList.add('hidden');
                if (optTotal) optTotal.disabled = false;
            }
        }

        function seleccionarTodasCuotas(master) {
            const checkboxes = document.querySelectorAll('.chk-cuota:not(:disabled)');
            checkboxes.forEach(chk => chk.checked = master.checked);
            calcularTotalCobrar();
        }

        function cambiarTipoModoRecaudo() {
            const tipo = document.getElementById('select_tipo_pago_modalidad').value;
            const checkboxes = document.querySelectorAll('.chk-cuota:not(:disabled)');
            
            if (tipo === 'total') {
                checkboxes.forEach(chk => chk.checked = true);
            } else {
                checkboxes.forEach(chk => chk.checked = false);
            }
            calcularTotalCobrar();
        }

        function calcularTotalCobrar() {
            let total = 0;
            const checkboxes = document.querySelectorAll('.chk-cuota:checked');
            checkboxes.forEach(chk => {
                total += parseFloat(chk.getAttribute('data-monto') || 0);
            });
            document.getElementById('lbl_total_cobrar').innerText = 'L. ' + total.toFixed(2);
            document.getElementById('recaudo_monto_input').value = total > 0 ? total.toFixed(2) : '';
        }

        // --- GESTIÓN DE PAGOS ---
        function cambiarMetodoPagoRecaudo() {
            const metodo = document.getElementById('recaudo_metodo_pago').value;
            document.getElementById('seccion_tarjeta_recaudo').style.display = (metodo === 'tarjeta') ? 'block' : 'none';
        }

        function agregarPagoRecaudo() {
            const monto = parseFloat(document.getElementById('recaudo_monto_input').value);
            if (isNaN(monto) || monto <= 0) {
                alert('Ingrese un monto válido para abonar.');
                return;
            }

            const metodo = document.getElementById('recaudo_metodo_pago').value;
            let detalle = 'Efectivo';
            let tarjetaInfo = null;

            if (metodo === 'tarjeta') {
                const nombre = document.getElementById('recaudo_tarjeta_nombre').value.trim();
                const digitos = document.getElementById('recaudo_tarjeta_digitos').value.trim();
                const voucher = document.getElementById('recaudo_tarjeta_voucher').value.trim();

                if (!nombre || !digitos || !voucher) {
                    alert('Complete los datos de la tarjeta.');
                    return;
                }
                detalle = `Tarjeta (****${digitos} - V: ${voucher})`;
                tarjetaInfo = { titular: nombre, digitos, voucher };
            }

            listaPagosRecaudo.push({ metodo: metodo === 'efectivo' ? 'Efectivo' : 'Tarjeta', monto, detalle, detalles_tarjeta: tarjetaInfo });
            document.getElementById('recaudo_monto_input').value = '';
            renderizarPagosRecaudo();
        }

        function eliminarPagoRecaudo(index) {
            listaPagosRecaudo.splice(index, 1);
            renderizarPagosRecaudo();
        }

        function renderizarPagosRecaudo() {
            const tbody = document.getElementById('tablaPagosRecaudo');
            if (listaPagosRecaudo.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="text-center text-slate-400 py-3">Sin pagos agregados</td></tr>';
                actualizarResumenRecaudo();
                return;
            }

            let html = '';
            listaPagosRecaudo.forEach((p, idx) => {
                html += `
                    <tr class="hover:bg-slate-50 transition">
                        <td class="p-2.5 font-bold text-slate-800">${p.metodo}</td>
                        <td class="p-2.5 text-slate-600">${escapeHtml(p.detalle)}</td>
                        <td class="p-2.5 font-bold text-emerald-600">L. ${p.monto.toFixed(2)}</td>
                        <td class="p-2.5 text-center">
                            <button class="bg-rose-50 text-rose-600 px-2 py-1 rounded-md text-xs" onclick="eliminarPagoRecaudo(${idx})"><i class="fa-solid fa-trash"></i></button>
                        </td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;
            actualizarResumenRecaudo();
        }

        function actualizarResumenRecaudo() {
            const totalCobrar = parseFloat(document.getElementById('lbl_total_cobrar').innerText.replace('L. ', '')) || 0;
            const totalAbonado = listaPagosRecaudo.reduce((sum, p) => sum + p.monto, 0);
            const diferencia = totalCobrar - totalAbonado;

            document.getElementById('lbl_recaudo_abonado').innerText = 'L. ' + totalAbonado.toFixed(2);
            const lblSaldo = document.getElementById('lbl_recaudo_saldo');

            if (diferencia > 0) {
                lblSaldo.innerText = 'Faltan L. ' + diferencia.toFixed(2);
            } else if (diferencia < 0) {
                lblSaldo.innerText = 'Cambio: L. ' + Math.abs(diferencia).toFixed(2);
            } else {
                lblSaldo.innerText = 'L. 0.00 (Exacto)';
            }
        }

        // --- PROCESAR PAGO AL BACKEND Y ABRIR COMPROBANTE ---
        function procesarPagoRecaudo() {
            if (!clienteSeleccionadoActual || !contratoSeleccionadoActual) {
                alert('Seleccione un cliente y un contrato.');
                return;
            }

            const cuotasSeleccionadas = [];
            document.querySelectorAll('.chk-cuota:checked').forEach(chk => cuotasSeleccionadas.push(chk.value));

            if (cuotasSeleccionadas.length === 0) {
                alert('Seleccione al menos una cuota para pagar.');
                return;
            }

            // Verificación de mora: si el contrato tiene cuotas vencidas sin pagar,
            // no se permite incluir en el cobro ninguna cuota futura (no vencida).
            // El backend valida esto también; esto es solo una segunda barrera.
            const hoyMora = fechaHoyISO();
            const hayMoraEnvio = listaCuotasContrato.some(c => (c.estado || '').toLowerCase() !== 'pagado' && c.fecha_vencimiento <= hoyMora);
            if (hayMoraEnvio) {
                const seleccionoFutura = listaCuotasContrato.some(c =>
                    cuotasSeleccionadas.includes(String(c.id_cuota)) &&
                    (c.estado || '').toLowerCase() !== 'pagado' &&
                    c.fecha_vencimiento > hoyMora
                );
                if (seleccionoFutura) {
                    alert('⚠️ Este contrato tiene cuotas en mora. Debe pagar primero las cuotas vencidas antes de adelantar cuotas futuras.');
                    return;
                }
            }

            if (listaPagosRecaudo.length === 0) {
                alert('Agregue al menos un método de pago.');
                return;
            }

            const totalCobrar = parseFloat(document.getElementById('lbl_total_cobrar').innerText.replace('L. ', ''));
            const totalAbonado = listaPagosRecaudo.reduce((sum, p) => sum + p.monto, 0);

            if (totalAbonado < totalCobrar) {
                alert('El monto abonado es menor al total de las cuotas seleccionadas.');
                return;
            }

            const tipoModo = document.getElementById('select_tipo_pago_modalidad').value;

            const payload = {
                codigo_bp: clienteSeleccionadoActual.bp,
                id_contrato: contratoSeleccionadoActual,
                cuotas: cuotasSeleccionadas,
                pagos: listaPagosRecaudo,
                es_cancelacion_total: (tipoModo === 'total')
            };

            fetch('/api/procesar_recaudo.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    // 1. Extraemos de forma segura el ID del recaudo devuelto por la API
                    const idRecaudoGenerado = data.recaudo_id || data.id || data.id_recaudo;

                    if (idRecaudoGenerado) {
                        // 2. Abrimos la vista de impresión en una ventana emergente compacta (estilo ticket)
                        window.open(`imprimir_recibo_recaudo.php?id=${idRecaudoGenerado}`, '_blank', 'width=320,height=600');
                    } else {
                        alert('✅ Recaudo procesado, pero no se detectó el ID para la impresión automática.');
                    }

                    // 3. Recargamos la página actual para limpiar los campos
                    location.reload();
                } else {
                    alert('❌ Error: ' + (data.message || 'No se pudo procesar el recaudo.'));
                }
            })
            .catch(err => {
                console.error(err);
                alert('Error de conexión al procesar el recaudo.');
            });
        }
    </script>
</body>
</html>