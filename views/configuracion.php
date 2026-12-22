<?php
// views/configuracion.php — Configuración del sistema (solo administradores)
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['usuario_id'])) {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/../config/conexion.php';
if (!esAdminSesion()) {
    die("Acceso denegado. Solo los administradores pueden entrar a Configuración.");
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Configuración</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; }
        .tab-btn.activo { background: #2563eb; color: #fff; border-color: #2563eb; }
        .campo label { display: block; font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px; }
        .campo input, .campo select, .campo textarea { width: 100%; border: 1px solid #e2e8f0; border-radius: 10px; padding: 8px 10px; font-size: 14px; }
        .campo input:focus, .campo select:focus, .campo textarea:focus { outline: 2px solid #3b82f6; outline-offset: -1px; }
    </style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased">
<div class="p-4 sm:p-6 max-w-[1200px] mx-auto">

    <a id="btn-volver" href="../index.php" class="hidden mb-4 inline-flex items-center gap-2 text-sm font-semibold text-blue-600 hover:text-blue-700">
        <i class="fa-solid fa-arrow-left"></i> Volver
    </a>
    <script>if (window.self === window.top) document.getElementById('btn-volver').classList.remove('hidden');</script>

    <div class="flex flex-wrap gap-2 mb-4">
        <button class="tab-btn activo px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="empleados"><i class="fa-solid fa-users"></i> Empleados</button>
        <button class="tab-btn px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="facturacion"><i class="fa-solid fa-file-invoice"></i> Facturación (CAI)</button>
    </div>

    <!-- EMPLEADOS: la pantalla de usuarios existente (crear, editar, permisos por empresa) -->
    <div id="tab-empleados" class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
        <iframe src="usuarios.php" class="w-full border-0" style="height: 78vh;"></iframe>
    </div>

    <!-- FACTURACIÓN -->
    <div id="tab-facturacion" class="hidden">
        <div id="msg" class="hidden mb-4 p-3 rounded-xl text-sm"></div>
        <form id="form-fact" class="flex flex-col gap-4">

            <div class="bg-white border border-slate-200 rounded-2xl p-5">
                <h3 class="font-bold text-slate-900 mb-4"><i class="fa-solid fa-building text-blue-600"></i> Datos del emisor</h3>
                <div class="grid sm:grid-cols-2 gap-4">
                    <div class="campo"><label>Nombre o razón social</label><input name="nombre_empresa" required></div>
                    <div class="campo"><label>RTN</label><input name="rtn" maxlength="30"></div>
                    <div class="campo sm:col-span-2"><label>Dirección</label><textarea name="direccion" rows="2"></textarea></div>
                    <div class="campo"><label>Teléfono</label><input name="telefono" maxlength="20"></div>
                </div>
            </div>

            <div class="bg-white border border-slate-200 rounded-2xl p-5">
                <h3 class="font-bold text-slate-900 mb-1"><i class="fa-solid fa-stamp text-blue-600"></i> Factura fiscal (SAR)</h3>
                <p class="text-xs text-slate-500 mb-4">Estos datos se imprimen en cada factura. Cópialos tal como vienen en la resolución del SAR.</p>
                <div class="grid sm:grid-cols-2 gap-4">
                    <div class="campo sm:col-span-2"><label>CAI</label><input name="cai" maxlength="50" class="font-mono"></div>
                    <div class="campo sm:col-span-2"><label>Rango autorizado (texto que se imprime)</label><input name="rango_autorizado" maxlength="100" placeholder="000-001-01-00000001 al 000-001-01-00000500"></div>
                    <div class="campo"><label>Fecha límite de emisión</label><input type="date" name="fecha_limite"></div>
                    <div class="campo"><label>Prefijo de factura</label><input name="prefijo_factura" maxlength="20" class="font-mono" placeholder="000-001-01-"></div>
                    <div class="campo"><label>Siguiente número de factura</label><input type="number" min="1" name="siguiente_correlativo"></div>
                    <div class="campo"><label>Último número autorizado (0 = sin límite)</label><input type="number" min="0" name="rango_maximo"></div>
                </div>
                <p id="vista-factura" class="text-xs text-slate-600 mt-3"></p>
            </div>

            <div id="bloque-ticket" class="bg-white border border-slate-200 rounded-2xl p-5">
                <h3 class="font-bold text-slate-900 mb-1"><i class="fa-solid fa-receipt text-blue-600"></i> Tickets de venta</h3>
                <p class="text-xs text-slate-500 mb-4">El ticket tiene su propia numeración y no consume números del rango del SAR.</p>
                <div class="grid sm:grid-cols-3 gap-4">
                    <div class="campo"><label>Comprobante por defecto en el POS</label>
                        <select name="comprobante_default">
                            <option value="Ticket">Ticket (la factura se elige a mano)</option>
                            <option value="Factura">Factura</option>
                        </select>
                    </div>
                    <div class="campo"><label>Prefijo de ticket</label><input name="prefijo_ticket" maxlength="20" class="font-mono"></div>
                    <div class="campo"><label>Siguiente número de ticket</label><input type="number" min="1" name="siguiente_ticket"></div>
                </div>
                <p id="vista-ticket" class="text-xs text-slate-600 mt-3"></p>
            </div>
            <p id="aviso-sin-ticket" class="hidden text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-xl p-3">
                Falta correr <b>sql/migracion_configuracion.sql</b> para activar la numeración de tickets y el comprobante por defecto.
            </p>

            <div class="flex justify-end">
                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white font-semibold px-6 py-2.5 rounded-xl"><i class="fa-solid fa-floppy-disk"></i> Guardar</button>
            </div>
        </form>
    </div>
</div>

<script>
const API = '../api/configuracion.php';
const form = document.getElementById('form-fact');
let original = {}, campos = [];

document.querySelectorAll('.tab-btn').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('.tab-btn').forEach(x => x.classList.remove('activo'));
    b.classList.add('activo');
    document.getElementById('tab-empleados').classList.toggle('hidden', b.dataset.tab !== 'empleados');
    document.getElementById('tab-facturacion').classList.toggle('hidden', b.dataset.tab !== 'facturacion');
    if (b.dataset.tab === 'facturacion') cargar();
}));

function mensaje(txt, ok) {
    const m = document.getElementById('msg');
    m.textContent = txt;
    m.className = 'mb-4 p-3 rounded-xl text-sm ' + (ok ? 'bg-emerald-50 border border-emerald-200 text-emerald-800' : 'bg-rose-50 border border-rose-200 text-rose-700');
}

function vistaPrevia() {
    const v = n => form.elements[n] ? form.elements[n].value : '';
    const pad = n => String(n || 0).padStart(8, '0');
    document.getElementById('vista-factura').innerHTML = `Próxima factura: <b class="font-mono">${(v('prefijo_factura') || '000-001-01-') + pad(v('siguiente_correlativo'))}</b>` +
        (+v('rango_maximo') > 0 ? ` · Quedan <b>${Math.max(0, +v('rango_maximo') - +v('siguiente_correlativo') + 1)}</b> facturas autorizadas` : '');
    document.getElementById('vista-ticket').innerHTML = `Próximo ticket: <b class="font-mono">${(v('prefijo_ticket') || 'TK-') + pad(v('siguiente_ticket'))}</b>`;
}
form.addEventListener('input', vistaPrevia);

async function cargar() {
    const res = await (await fetch(API + '?accion=obtener')).json();
    if (!res.success) return mensaje(res.message, false);
    original = res.data; campos = res.campos;
    for (const [k, v] of Object.entries(res.data)) if (form.elements[k]) form.elements[k].value = v ?? '';
    const tieneTicket = campos.includes('siguiente_ticket');
    document.getElementById('bloque-ticket').classList.toggle('hidden', !tieneTicket);
    document.getElementById('aviso-sin-ticket').classList.toggle('hidden', tieneTicket);
    vistaPrevia();
}

form.addEventListener('submit', async e => {
    e.preventDefault();
    // Bajar el correlativo puede repetir números de factura ya emitidos
    if (+form.elements.siguiente_correlativo.value < +original.siguiente_correlativo &&
        !confirm('Estás BAJANDO el siguiente número de factura. Eso puede repetir números ya emitidos ante el SAR. ¿Continuar?')) return;
    if (form.elements.siguiente_ticket && +form.elements.siguiente_ticket.value < +original.siguiente_ticket &&
        !confirm('Estás bajando el siguiente número de ticket; se pueden repetir números. ¿Continuar?')) return;

    const fd = new FormData();
    fd.append('accion', 'guardar');
    campos.forEach(c => { if (form.elements[c]) fd.append(c, form.elements[c].value); });
    const res = await (await fetch(API, {method: 'POST', body: fd})).json();
    mensaje(res.message, res.success);
    if (res.success) cargar();
});
</script>
</body>
</html>
