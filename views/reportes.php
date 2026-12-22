<?php
// views/reportes.php — Reportes para administradores
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['usuario_id'])) {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/../config/conexion.php';

if (!esAdminSesion() || !in_array('reportes', $_SESSION['modulos_plan'] ?? $_SESSION['modulos_activos'] ?? [])) {
    die("Acceso denegado. Solo los administradores pueden ver los reportes.");
}
$hayEmpresas = usaMultiEmpresa($pdo);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reportes</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
    <style>
        body { font-family: 'Inter', sans-serif; }
        .viz-root {
            --surface-1: #ffffff; --text-primary: #191919; --text-secondary: #666666; --grid: #ececec;
            --series-1: #257de0; --series-2: #f47230; --series-3: #00b894; --series-4: #f2a600;
            --series-5: #ee7fac; --series-6: #008a17; --series-7: #6a4ce2; --series-8: #ec4647;
        }
        .tab-btn.activo { background: #2563eb; color: #fff; }
        .num { font-variant-numeric: tabular-nums; }
        #print-header { display: none; }
        @media print {
            @page { size: landscape; margin: 12mm; }
            body { background: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .no-print, #btn-volver { display: none !important; }
            #print-header { display: block; margin-bottom: 12px; }
            .p-4.sm\:p-6 { padding: 0 !important; }
            .rounded-2xl { border-radius: 6px !important; box-shadow: none !important; }
            #kpis { grid-template-columns: repeat(4, 1fr) !important; }
            .overflow-x-auto { overflow: visible !important; }
            table { font-size: 10px; }
            thead { display: table-header-group; }   /* repetir encabezado en cada página */
            tr { page-break-inside: avoid; }
            .bloque-grafica { page-break-inside: avoid; }
        }
    </style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased viz-root">
<div class="p-4 sm:p-6 max-w-[1400px] mx-auto">

    <!-- Volver (solo cuando se abre como página completa, no dentro del visor del index) -->
    <a id="btn-volver" href="../index.php" class="hidden mb-4 inline-flex items-center gap-2 text-sm font-semibold text-blue-600 hover:text-blue-700">
        <i class="fa-solid fa-arrow-left"></i> Volver
    </a>
    <script>if (window.self === window.top) document.getElementById('btn-volver').classList.remove('hidden');</script>

    <!-- Pestañas -->
    <div class="no-print flex flex-wrap gap-2 mb-4">
        <button class="tab-btn activo px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="vendedores"><i class="fa-solid fa-user-tie"></i> Vendedores</button>
        <button class="tab-btn px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="empresas"><i class="fa-solid fa-building"></i> <?php echo $hayEmpresas ? 'Empresas' : 'General'; ?></button>
        <button class="tab-btn px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="productos"><i class="fa-solid fa-box"></i> Productos</button>
        <button class="tab-btn px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="puntaje"><i class="fa-solid fa-star"></i> Puntaje</button>
        <button class="tab-btn px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="cartera"><i class="fa-solid fa-hand-holding-dollar"></i> Cartera y mora</button>
        <button class="tab-btn px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="caja"><i class="fa-solid fa-cash-register"></i> Diferencias de caja</button>
        <button class="tab-btn px-4 py-2 rounded-xl text-sm font-semibold bg-white border border-slate-200" data-tab="descuentos"><i class="fa-solid fa-tags"></i> Descuentos</button>
        <button onclick="imprimir()" class="ml-auto px-4 py-2 rounded-xl text-sm font-semibold bg-slate-800 hover:bg-slate-900 text-white"><i class="fa-solid fa-print"></i> Imprimir</button>
    </div>

    <!-- Encabezado que solo sale al imprimir -->
    <div id="print-header">
        <h1 id="ph-titulo" class="text-xl font-bold text-slate-900"></h1>
        <p id="ph-detalle" class="text-xs text-slate-600"></p>
    </div>

    <!-- Filtros (una sola fila) -->
    <div id="barra-filtros" class="no-print bg-white border border-slate-200 rounded-2xl p-4 mb-4 flex flex-wrap items-end gap-3 text-sm">
        <div class="filtro-fecha">
            <label class="block text-xs font-semibold text-slate-500 mb-1">Rango</label>
            <select id="f-rango" class="border border-slate-200 rounded-lg px-2 py-1.5">
                <option value="semana">Esta semana</option>
                <option value="quincena">Esta quincena</option>
                <option value="mes" selected>Este mes</option>
                <option value="mes_pasado">Mes pasado</option>
                <option value="anio">Este año</option>
                <option value="custom">Personalizado</option>
            </select>
        </div>
        <div class="filtro-fecha"><label class="block text-xs font-semibold text-slate-500 mb-1">Desde</label><input type="date" id="f-desde" class="border border-slate-200 rounded-lg px-2 py-1.5"></div>
        <div class="filtro-fecha"><label class="block text-xs font-semibold text-slate-500 mb-1">Hasta</label><input type="date" id="f-hasta" class="border border-slate-200 rounded-lg px-2 py-1.5"></div>
        <div id="wrap-periodo">
            <label class="block text-xs font-semibold text-slate-500 mb-1">Agrupar por</label>
            <select id="f-periodo" class="border border-slate-200 rounded-lg px-2 py-1.5">
                <option value="dia">Día</option>
                <option value="semana" selected>Semana</option>
                <option value="quincena">Quincena</option>
                <option value="mes">Mes</option>
            </select>
        </div>
        <div id="wrap-vendedor">
            <label id="lbl-usuario" class="block text-xs font-semibold text-slate-500 mb-1">Vendedor</label>
            <select id="f-usuario" class="border border-slate-200 rounded-lg px-2 py-1.5"><option value="">Todos</option></select>
        </div>
        <?php if ($hayEmpresas): ?>
        <div>
            <label class="block text-xs font-semibold text-slate-500 mb-1">Empresas</label>
            <div id="f-empresas" class="flex flex-wrap gap-3 py-1.5"></div>
        </div>
        <?php endif; ?>
        <button id="btn-aplicar" class="ml-auto bg-blue-600 hover:bg-blue-700 text-white font-semibold px-4 py-2 rounded-xl"><i class="fa-solid fa-rotate"></i> Actualizar</button>
    </div>

    <div id="msg" class="hidden mb-4 p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm"></div>

    <!-- Indicadores -->
    <div id="kpis" class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4"></div>

    <!-- Gráfica -->
    <div class="bloque-grafica bg-white border border-slate-200 rounded-2xl p-4 mb-4">
        <h3 id="chart-titulo" class="font-bold text-slate-900 text-sm mb-3"></h3>
        <div class="relative h-[320px]"><canvas id="grafica"></canvas></div>
        <p id="chart-nota" class="text-xs text-slate-500 mt-2"></p>
    </div>

    <!-- Tabla -->
    <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto">
        <table class="w-full text-sm">
            <thead id="tabla-head" class="bg-slate-50 text-slate-500 text-xs uppercase"></thead>
            <tbody id="tabla-body"></tbody>
        </table>
    </div>

    <!-- Tabla secundaria (por cajero, ventas con más descuento...) -->
    <div id="bloque-tabla2" class="hidden mt-4">
        <h3 id="tabla2-titulo" class="font-bold text-slate-900 text-sm mb-2"></h3>
        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto">
            <table class="w-full text-sm">
                <thead id="tabla2-head" class="bg-slate-50 text-slate-500 text-xs uppercase"></thead>
                <tbody id="tabla2-body"></tbody>
            </table>
        </div>
    </div>

    <!-- Reglas de puntaje -->
    <div id="panel-reglas" class="no-print hidden bg-white border border-slate-200 rounded-2xl p-4 mt-4">
        <div class="flex justify-between items-center mb-3">
            <h3 class="font-bold text-slate-900 text-sm"><i class="fa-solid fa-sliders text-blue-600"></i> ¿Cuántos puntos vale cada acción?</h3>
            <button onclick="guardarReglas()" class="bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold px-4 py-2 rounded-xl">Guardar reglas</button>
        </div>
        <p class="text-xs text-slate-500 mb-3">Los cambios aplican a las acciones que se hagan desde ahora; no recalculan puntos ya ganados. Usa valores negativos para restar.</p>
        <div id="reglas-lista" class="grid sm:grid-cols-2 gap-2"></div>
    </div>
</div>

<script>
const HAY_EMPRESAS = <?php echo $hayEmpresas ? 'true' : 'false'; ?>;
const API = '../api/reportes.php';
const css = n => getComputedStyle(document.body).getPropertyValue(n).trim();
const SERIES = [1,2,3,4,5,6,7,8].map(i => css('--series-' + i));
const L = n => 'L. ' + Number(n || 0).toLocaleString('es-HN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const N = n => Number(n || 0).toLocaleString('es-HN', {maximumFractionDigits: 2});
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const NOMBRES_ACCION = {venta:'Ventas', venta_por_1000:'Por monto vendido', cliente_nuevo:'Clientes nuevos', prestamo:'Préstamos', recaudo:'Recaudos', cotizacion:'Cotizaciones', devolucion:'Devoluciones'};

let tab = 'vendedores', chart = null, usuarios = {}, empresas = {}, reglasActuales = [];
// El color sigue a la persona/empresa, no a su posición en el ranking
const colorDe = {};   // { 'usuario_id': {5: 0, 9: 1}, 'empresa_id': {1: 0, ...} }
function colorPara(grupo, id) {
    const m = colorDe[grupo] = colorDe[grupo] || {};
    if (!(id in m)) m[id] = Object.keys(m).length;
    return m[id] < 8 ? SERIES[m[id]] : '#9c9c9c';
}

// ---------- Fechas ----------
const iso = d => d.toISOString().slice(0, 10);
function aplicarRango() {
    const r = document.getElementById('f-rango').value, hoy = new Date();
    let d = new Date(hoy), h = new Date(hoy);
    if (r === 'semana') { d.setDate(hoy.getDate() - ((hoy.getDay() + 6) % 7)); }
    else if (r === 'quincena') { d.setDate(hoy.getDate() <= 15 ? 1 : 16); }
    else if (r === 'mes') { d = new Date(hoy.getFullYear(), hoy.getMonth(), 1); }
    else if (r === 'mes_pasado') { d = new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1); h = new Date(hoy.getFullYear(), hoy.getMonth(), 0); }
    else if (r === 'anio') { d = new Date(hoy.getFullYear(), 0, 1); }
    else return;
    // toISOString usa UTC: corregir a la fecha local
    const local = x => { const t = new Date(x); t.setMinutes(t.getMinutes() - t.getTimezoneOffset()); return iso(t); };
    document.getElementById('f-desde').value = local(d);
    document.getElementById('f-hasta').value = local(h);
}
function etiquetaPeriodo(p) {
    const per = document.getElementById('f-periodo').value;
    const meses = ['ene','feb','mar','abr','may','jun','jul','ago','sep','oct','nov','dic'];
    const [y, m, d] = p.split('-');
    if (per === 'mes') return meses[+m - 1] + ' ' + y;
    if (per === 'quincena') return (d === '1' ? '1ª' : '2ª') + ' quinc. ' + meses[+m - 1];
    if (per === 'semana') return 'Sem. ' + d + ' ' + meses[+m - 1];
    return d + ' ' + meses[+m - 1];
}

function params() {
    const p = new URLSearchParams({
        accion: tab,
        desde: document.getElementById('f-desde').value,
        hasta: document.getElementById('f-hasta').value,
        periodo: document.getElementById('f-periodo').value,
        usuario_id: document.getElementById('f-usuario').value,
    });
    if (HAY_EMPRESAS) p.set('empresas', [...document.querySelectorAll('.chk-empresa:checked')].map(c => c.value).join(','));
    return p;
}

// ---------- Carga ----------
async function cargar() {
    const sinFechas = tab === 'cartera';                       // cartera es una foto al día de hoy
    document.querySelectorAll('.filtro-fecha').forEach(el => el.style.display = sinFechas ? 'none' : '');
    document.getElementById('wrap-periodo').style.display = ['vendedores', 'empresas', 'puntaje'].includes(tab) ? '' : 'none';
    document.getElementById('wrap-vendedor').style.display = ['empresas', 'cartera'].includes(tab) ? 'none' : '';
    document.getElementById('lbl-usuario').textContent = tab === 'caja' ? 'Responsable del cierre' : (tab === 'puntaje' ? 'Empleado' : 'Vendedor');
    document.getElementById('panel-reglas').classList.toggle('hidden', tab !== 'puntaje');
    document.getElementById('bloque-tabla2').classList.add('hidden');
    const msg = document.getElementById('msg'); msg.classList.add('hidden');
    try {
        const res = await (await fetch(API + '?' + params())).json();
        if (!res.success) throw new Error(res.message);
        ({vendedores: pintarVendedores, empresas: pintarEmpresas, productos: pintarProductos, puntaje: pintarPuntaje,
          cartera: pintarCartera, caja: pintarCaja, descuentos: pintarDescuentos})[tab](res);
    } catch (e) {
        msg.textContent = e.message || 'No se pudo cargar el reporte.';
        msg.classList.remove('hidden');
    }
}

function kpis(items) {
    document.getElementById('kpis').innerHTML = items.map(([t, v, s]) => `
        <div class="bg-white border border-slate-200 rounded-2xl p-4">
            <p class="text-xs font-semibold text-slate-500">${t}</p>
            <p class="text-xl font-bold text-slate-900 num mt-1">${v}</p>
            ${s ? `<p class="text-xs text-slate-500 mt-0.5 truncate">${s}</p>` : ''}
        </div>`).join('');
}
function tabla(cols, filas, destino = 'tabla') {
    if (destino === 'tabla2') document.getElementById('bloque-tabla2').classList.remove('hidden');
    document.getElementById(destino + '-head').innerHTML = '<tr>' + cols.map(c => `<th class="px-4 py-3 ${c.r ? 'text-right' : 'text-left'}">${c.t}</th>`).join('') + '</tr>';
    document.getElementById(destino + '-body').innerHTML = filas.length
        ? filas.map(f => '<tr class="border-t border-slate-100 hover:bg-slate-50">' + f.map((v, i) => `<td class="px-4 py-2.5 ${cols[i].r ? 'text-right num' : ''}">${v}</td>`).join('') + '</tr>').join('')
        : `<tr><td colspan="${cols.length}" class="text-center text-slate-400 py-8">Sin datos en este rango.</td></tr>`;
}
function grafica(titulo, config, nota = '') {
    document.getElementById('chart-titulo').textContent = titulo;
    document.getElementById('chart-nota').textContent = nota;
    if (chart) chart.destroy();
    const base = {
        responsive: true, maintainAspectRatio: false,
        interaction: {mode: config.type === 'line' ? 'index' : 'nearest', intersect: false},
        plugins: {
            legend: {display: config.data.datasets.length > 1, position: 'top', align: 'start',
                     labels: {color: css('--text-primary'), usePointStyle: true, boxWidth: 8}},
            tooltip: {callbacks: {label: c => ` ${c.dataset.label}: ${config.fmt(c.parsed[config.options?.indexAxis === 'y' ? 'x' : 'y'])}`}},
        },
        scales: {
            x: {grid: {color: config.options?.indexAxis === 'y' ? css('--grid') : 'transparent'}, ticks: {color: css('--text-secondary')}},
            y: {grid: {color: config.options?.indexAxis === 'y' ? 'transparent' : css('--grid')}, ticks: {color: css('--text-secondary')}, beginAtZero: true},
        },
    };
    chart = new Chart(document.getElementById('grafica'), {type: config.type, data: config.data, options: Object.assign(base, config.options || {})});
}
function serieLineas(serie, claveId, valor, nombreDe, maxSeries = 8) {
    const periodos = [...new Set(serie.map(s => s.periodo))].sort();
    // Las que más suman van como línea propia; el resto se agrupa en "Otros"
    const totales = {};
    serie.forEach(s => totales[s[claveId]] = (totales[s[claveId]] || 0) + +s[valor]);
    const orden = Object.keys(totales).sort((a, b) => totales[b] - totales[a]);
    const top = orden.slice(0, maxSeries - (orden.length > maxSeries ? 1 : 0));
    const grupos = [...top, ...(orden.length > top.length ? ['otros'] : [])];
    const datasets = grupos.map(g => {
        const data = periodos.map(p => serie.filter(s => s.periodo === p && (g === 'otros' ? !top.includes(String(s[claveId])) : String(s[claveId]) === g))
                                         .reduce((a, s) => a + +s[valor], 0));
        const color = g === 'otros' ? '#9c9c9c' : colorPara(claveId, g);
        return {label: g === 'otros' ? 'Otros' : nombreDe(g), data, borderColor: color, backgroundColor: color,
                borderWidth: 2, pointRadius: periodos.length > 20 ? 0 : 4, pointHoverRadius: 6, tension: 0.25};
    });
    return {labels: periodos.map(etiquetaPeriodo), datasets};
}

// ---------- Vendedores ----------
function pintarVendedores(res) {
    const r = res.resumen;
    const tot = k => r.reduce((a, x) => a + x[k], 0);
    const mejor = r[0];
    kpis([
        ['Venta neta', L(tot('venta_neta')), `${N(tot('ventas'))} ventas`],
        ['Ganancia neta', L(tot('ganancia_neta')), tot('venta_neta') > 0 ? `Margen ${N(tot('ganancia_neta') / tot('venta_neta') * 100)}%` : ''],
        ['Devoluciones', L(tot('devoluciones')), ''],
        ['Vendedor más rentable', mejor ? esc(mejor.nombre) : '—', mejor ? 'Ganancia ' + L(mejor.ganancia_neta) : ''],
    ]);
    grafica('Ventas por vendedor en el tiempo', {
        type: 'line', fmt: L,
        data: serieLineas(res.serie, 'usuario_id', 'total', id => usuarios[id] || 'Usuario ' + id),
    }, 'Ventas brutas por periodo (antes de devoluciones). La tabla muestra los valores netos.');
    tabla([
        {t: '#'}, {t: 'Vendedor'}, {t: 'Ventas', r: 1}, {t: 'Vendido', r: 1}, {t: 'Devoluciones', r: 1},
        {t: 'Venta neta', r: 1}, {t: 'Ganancia neta', r: 1}, {t: 'Margen', r: 1}, {t: 'Ticket prom.', r: 1}, {t: 'Puntos', r: 1},
    ], r.map((x, i) => [i + 1, `<span class="font-semibold">${esc(x.nombre)}</span>`, N(x.ventas), L(x.total_vendido), L(x.devoluciones),
        L(x.venta_neta), `<span class="font-semibold">${L(x.ganancia_neta)}</span>`, N(x.margen) + '%', L(x.ticket_promedio), N(x.puntos)]));
}

// ---------- Empresas ----------
function pintarEmpresas(res) {
    const r = res.resumen;
    const tot = k => r.reduce((a, x) => a + x[k], 0);
    kpis([
        ['Ganancia total', L(tot('ganancia_total')), 'Ganancia en ventas + intereses'],
        ['Venta neta', L(tot('total_vendido') - tot('devoluciones')), `${N(tot('ventas'))} ventas`],
        ['Monto financiado', L(tot('monto_financiado')), `${N(tot('contratos'))} contratos · interés ${L(tot('interes'))}`],
        ['Recaudado', L(tot('recaudado')), 'Cobros de cuotas'],
    ]);
    const nombres = Object.fromEntries(r.map(x => [x.empresa_id, x.nombre]));
    grafica('Ganancia por empresa en el tiempo', {
        type: 'line', fmt: L,
        data: serieLineas(res.serie, 'empresa_id', 'ganancia', id => nombres[id] || 'Sin empresa'),
    }, 'Ganancia = margen de lo vendido (menos devoluciones) + intereses de los préstamos/créditos otorgados en el periodo.');
    tabla([
        {t: 'Empresa'}, {t: 'Venta neta', r: 1}, {t: 'Ganancia ventas', r: 1}, {t: 'Monto financiado', r: 1},
        {t: 'Interés generado', r: 1}, {t: 'Recaudado', r: 1}, {t: 'Ganancia total', r: 1},
    ], r.map(x => [`<span class="font-semibold">${esc(x.nombre)}</span>`, L(x.total_vendido - x.devoluciones), L(x.ganancia_ventas),
        L(x.monto_financiado), L(x.interes), L(x.recaudado), `<span class="font-semibold">${L(x.ganancia_total)}</span>`]));
}

// ---------- Productos ----------
function pintarProductos(res) {
    const r = res.resumen;
    const tot = k => r.reduce((a, x) => a + x[k], 0);
    const peor = r.filter(x => x.unidades > 0).sort((a, b) => a.margen - b.margen)[0];
    kpis([
        ['Ingresos por productos', L(tot('ingresos')), `${N(tot('unidades'))} unidades`],
        ['Ganancia', L(tot('ganancia')), tot('ingresos') > 0 ? `Margen ${N(tot('ganancia') / tot('ingresos') * 100)}%` : ''],
        ['Más rentable', r[0] ? esc(r[0].nombre) : '—', r[0] ? 'Ganancia ' + L(r[0].ganancia) : ''],
        ['Menor margen', peor ? esc(peor.nombre) : '—', peor ? `Margen ${N(peor.margen)}%` : ''],
    ]);
    const top = r.slice(0, 10);
    grafica('Top 10 productos por ganancia', {
        type: 'bar', fmt: L, options: {indexAxis: 'y'},
        data: {labels: top.map(x => x.nombre.length > 32 ? x.nombre.slice(0, 31) + '…' : x.nombre),
               datasets: [{label: 'Ganancia', data: top.map(x => x.ganancia), backgroundColor: SERIES[0],
                           borderRadius: 4, borderSkipped: 'start', barThickness: 18}]},
    }, 'Ganancia = precio de venta (con descuentos) − costo, menos devoluciones. Productos sin precio de compra aparecen con 100% de margen.');
    tabla([
        {t: '#'}, {t: 'Producto'}, {t: 'Código'}, {t: 'Unidades', r: 1}, {t: 'Devueltas', r: 1},
        {t: 'Ingresos', r: 1}, {t: 'Ganancia', r: 1}, {t: 'Margen', r: 1}, {t: 'Stock', r: 1},
    ], r.map((x, i) => [i + 1, `<span class="font-semibold">${esc(x.nombre)}</span>`, esc(x.codigo || ''), N(x.unidades), N(x.unidades_devueltas),
        L(x.ingresos), `<span class="font-semibold">${L(x.ganancia)}</span>`, N(x.margen) + '%', N(x.stock)]));
}

// ---------- Puntaje ----------
function pintarPuntaje(res) {
    const r = res.ranking;
    reglasActuales = res.reglas;
    kpis([
        ['Primer lugar', r[0] ? esc(r[0].nombre) : '—', r[0] ? N(r[0].total) + ' pts' : ''],
        ['Segundo lugar', r[1] ? esc(r[1].nombre) : '—', r[1] ? N(r[1].total) + ' pts' : ''],
        ['Tercer lugar', r[2] ? esc(r[2].nombre) : '—', r[2] ? N(r[2].total) + ' pts' : ''],
        ['Puntos repartidos', N(r.reduce((a, x) => a + x.total, 0)), `${r.length} empleados con actividad`],
    ]);
    grafica('Ranking de puntos', {
        type: 'bar', fmt: v => N(v) + ' pts', options: {indexAxis: 'y'},
        data: {labels: r.map(x => x.nombre), datasets: [{label: 'Puntos', data: r.map(x => x.total), backgroundColor: SERIES[0],
               borderRadius: 4, borderSkipped: 'start', barThickness: 18}]},
    });
    const acciones = Object.keys(NOMBRES_ACCION);
    tabla([{t: '#'}, {t: 'Empleado'}, ...acciones.map(a => ({t: NOMBRES_ACCION[a], r: 1})), {t: 'Total', r: 1}],
        r.map((x, i) => [i + 1, `<span class="font-semibold">${esc(x.nombre)}</span>`,
            ...acciones.map(a => x.detalle[a] ? `${N(x.detalle[a].puntos)} <span class="text-slate-400 text-xs">(${x.detalle[a].veces})</span>` : '—'),
            `<span class="font-bold">${N(x.total)}</span>`]));
    document.getElementById('reglas-lista').innerHTML = res.reglas.map(g => `
        <label class="flex items-center gap-3 border border-slate-200 rounded-xl px-3 py-2">
            <input type="checkbox" class="regla-activa" data-accion="${esc(g.accion)}" ${+g.activo ? 'checked' : ''}>
            <span class="flex-1 text-sm">${esc(g.descripcion)}</span>
            <input type="number" step="0.5" class="regla-puntos w-20 border border-slate-200 rounded-lg px-2 py-1 text-right num" data-accion="${esc(g.accion)}" value="${+g.puntos}">
            <span class="text-xs text-slate-500">pts</span>
        </label>`).join('');
}
async function guardarReglas() {
    const reglas = reglasActuales.map(g => ({
        accion: g.accion,
        puntos: document.querySelector(`.regla-puntos[data-accion="${g.accion}"]`).value,
        activo: document.querySelector(`.regla-activa[data-accion="${g.accion}"]`).checked,
    }));
    const fd = new FormData(); fd.append('accion', 'guardar_reglas'); fd.append('reglas', JSON.stringify(reglas));
    const res = await (await fetch(API, {method: 'POST', body: fd})).json();
    alert(res.message);
}


// ---------- Cartera y mora ----------
function pintarCartera(res) {
    const r = res.resumen, c = res.contratos;
    const total = r.reduce((a, x) => a + x.saldo, 0);
    const enMora = r.filter((x, i) => i > 0).reduce((a, x) => a + x.saldo, 0);
    const vencido = r.reduce((a, x) => a + x.vencido, 0);
    const mas30 = r.slice(2).reduce((a, x) => a + x.saldo, 0);
    kpis([
        ['Cartera total por cobrar', L(total), `${N(c.length)} contratos activos`],
        ['Cartera en mora', L(enMora), total > 0 ? `${N(enMora / total * 100)}% de la cartera` : ''],
        ['Cuotas vencidas sin pagar', L(vencido), 'Lo que ya debió entrar'],
        ['Mora mayor a 30 días', L(mas30), total > 0 ? `${N(mas30 / total * 100)}% de la cartera (riesgo alto)` : ''],
    ]);
    grafica('Saldo por cobrar según días de atraso', {
        type: 'bar', fmt: L,
        data: {labels: r.map(x => x.rango), datasets: [{label: 'Saldo', data: r.map(x => x.saldo), backgroundColor: SERIES[0],
               borderRadius: 4, borderSkipped: 'start', maxBarThickness: 64}]},
    }, 'Foto al día de hoy. Cada contrato se clasifica por su cuota vencida más atrasada; el saldo es todo lo que le falta pagar.');
    tabla([
        {t: 'Días mora', r: 1}, {t: 'Cliente'}, {t: 'BP'}, {t: 'Teléfono'}, ...(HAY_EMPRESAS ? [{t: 'Empresa'}] : []),
        {t: 'Contrato'}, {t: 'Cuotas venc.', r: 1}, {t: 'Vencido', r: 1}, {t: 'Saldo total', r: 1},
    ], c.map(x => [
        x.dias_mora > 0 ? `<span class="font-bold ${x.dias_mora > 30 ? 'text-rose-700' : 'text-amber-700'}">${N(x.dias_mora)}</span>` : '<span class="text-slate-400">Al día</span>',
        `<span class="font-semibold">${esc(x.cliente)}</span>`, esc(x.codigo_bp), esc(x.telefono || ''), ...(HAY_EMPRESAS ? [esc(x.empresa)] : []),
        `#${x.contrato_id} <span class="text-slate-400 text-xs">${esc((x.descripcion || '').slice(0, 40))}</span>`,
        N(x.cuotas_vencidas), L(x.vencido), `<span class="font-semibold">${L(x.saldo)}</span>`]));
    tabla([{t: 'Rango de atraso'}, {t: 'Contratos', r: 1}, {t: 'Saldo', r: 1}, {t: '% de la cartera', r: 1}, {t: 'Vencido', r: 1}],
        r.map(x => [x.rango, N(x.contratos), L(x.saldo), total > 0 ? N(x.saldo / total * 100) + '%' : '0%', L(x.vencido)]), 'tabla2');
    document.getElementById('tabla2-titulo').textContent = 'Resumen por rango de atraso';
}

// ---------- Diferencias de caja ----------
function pintarCaja(res) {
    const c = res.cierres, p = res.por_cajero;
    const falt = c.filter(x => x.diferencia < 0).reduce((a, x) => a + x.diferencia, 0);
    const sobr = c.filter(x => x.diferencia > 0).reduce((a, x) => a + x.diferencia, 0);
    const conDif = c.filter(x => x.diferencia !== 0).length;
    kpis([
        ['Cierres en el periodo', N(c.length), `${N(conDif)} con diferencia`],
        ['Total faltante', L(falt), ''],
        ['Total sobrante', L(sobr), ''],
        ['Diferencia neta', L(falt + sobr), falt + sobr < 0 ? 'Falta dinero' : (falt + sobr > 0 ? 'Sobra dinero' : 'Cuadrado')],
    ]);
    grafica('Faltantes y sobrantes por cajero', {
        type: 'bar', fmt: L,
        data: {labels: p.map(x => x.nombre), datasets: [
            {label: 'Faltante', data: p.map(x => x.faltante), backgroundColor: SERIES[1], borderRadius: 4, maxBarThickness: 40},
            {label: 'Sobrante', data: p.map(x => x.sobrante), backgroundColor: SERIES[0], borderRadius: 4, maxBarThickness: 40},
        ]},
        options: {scales: {x: {stacked: true, grid: {color: 'transparent'}, ticks: {color: css('--text-secondary')}},
                           y: {stacked: true, grid: {color: css('--grid')}, ticks: {color: css('--text-secondary')}}}},
    }, 'La diferencia de cada cierre se asigna a todos los cajeros que tuvieron transacciones en ese turno.');
    tabla([
        {t: 'Fecha'}, {t: 'Responsable'}, {t: 'Cajeros del turno'}, ...(HAY_EMPRESAS ? [{t: 'Empresa'}] : []),
        {t: 'Transacc.', r: 1}, {t: 'Según sistema', r: 1}, {t: 'Contado', r: 1}, {t: 'Diferencia', r: 1}, {t: 'Efectivo / Tarjeta', r: 1},
    ], c.map(x => [
        esc(x.fecha), esc(x.responsable), esc(x.cajeros.join(', ')), ...(HAY_EMPRESAS ? [esc(x.empresa)] : []),
        N(x.transacciones), L(x.sistema), L(x.contado),
        `<span class="font-bold ${x.diferencia < 0 ? 'text-rose-700' : (x.diferencia > 0 ? 'text-amber-700' : 'text-slate-500')}">${L(x.diferencia)}</span>`,
        x.reconstruido ? '<span class="text-slate-400 text-xs">Cierre anterior (sin desglose)</span>' : `${L(x.dif_efectivo)} / ${L(x.dif_tarjeta)}`]));
    tabla([{t: 'Cajero'}, {t: 'Cierres', r: 1}, {t: 'Con diferencia', r: 1}, {t: 'Faltante', r: 1}, {t: 'Sobrante', r: 1}],
        p.map(x => [`<span class="font-semibold">${esc(x.nombre)}</span>`, N(x.cierres), N(x.con_diferencia), L(x.faltante), L(x.sobrante)]), 'tabla2');
    document.getElementById('tabla2-titulo').textContent = 'Resumen por cajero';
}

// ---------- Descuentos ----------
function pintarDescuentos(res) {
    const r = res.resumen;
    const lista = r.reduce((a, x) => a + x.precio_lista, 0), desc = r.reduce((a, x) => a + x.descuento, 0);
    const mayor = r[0];
    kpis([
        ['Total en descuentos', L(desc), lista > 0 ? `${N(desc / lista * 100)}% del precio de lista` : ''],
        ['Ventas con descuento', N(r.reduce((a, x) => a + x.ventas_con_descuento, 0)), `de ${N(r.reduce((a, x) => a + x.ventas, 0))} ventas`],
        ['Mayor % de descuento', mayor ? esc(mayor.nombre) : '—', mayor ? N(mayor.porcentaje) + '% de lo que vende' : ''],
        ['Ganancia después de descuentos', L(r.reduce((a, x) => a + x.ganancia, 0)), ''],
    ]);
    grafica('% de descuento sobre el precio de lista, por vendedor', {
        type: 'bar', fmt: v => N(v) + '%', options: {indexAxis: 'y'},
        data: {labels: r.map(x => x.nombre), datasets: [{label: '% descuento', data: r.map(x => x.porcentaje), backgroundColor: SERIES[0],
               borderRadius: 4, borderSkipped: 'start', barThickness: 18}]},
    }, 'Un % alto con mucha venta puede indicar que el vendedor está regalando margen para cerrar ventas.');
    tabla([{t: '#'}, {t: 'Vendedor'}, {t: 'Ventas', r: 1}, {t: 'Con descuento', r: 1}, {t: 'Precio de lista', r: 1},
           {t: 'Descuento', r: 1}, {t: '% desc.', r: 1}, {t: 'Ganancia', r: 1}],
        r.map((x, i) => [i + 1, `<span class="font-semibold">${esc(x.nombre)}</span>`, N(x.ventas), N(x.ventas_con_descuento),
            L(x.precio_lista), L(x.descuento), `<span class="font-semibold">${N(x.porcentaje)}%</span>`, L(x.ganancia)]));
    tabla([{t: 'Factura'}, {t: 'Fecha'}, {t: 'Vendedor'}, {t: 'Cliente'}, {t: 'Precio de lista', r: 1}, {t: 'Descuento', r: 1}, {t: '%', r: 1}],
        res.top_ventas.map(v => [esc(v.numero_factura || ('#' + v.id_transaccion)), esc(v.fecha_venta), esc(v.vendedor), esc(v.cliente_nombre),
            L(v.precio_lista), L(v.descuento), N(v.precio_lista > 0 ? v.descuento / v.precio_lista * 100 : 0) + '%']), 'tabla2');
    document.getElementById('tabla2-titulo').textContent = 'Ventas con más descuento';
}

// ---------- Imprimir ----------
function imprimir() {
    const nombreTab = document.querySelector('.tab-btn.activo').innerText.trim();
    const sel = id => document.getElementById(id);
    const partes = [];
    if (tab !== 'cartera') partes.push(`Del ${sel('f-desde').value} al ${sel('f-hasta').value}`);
    else partes.push('Saldo al ' + new Date().toLocaleDateString('es-HN'));
    if (HAY_EMPRESAS) {
        const emp = [...document.querySelectorAll('.chk-empresa:checked')].map(c => empresas[c.value]);
        partes.push('Empresas: ' + (emp.length ? emp.join(', ') : 'todas'));
    }
    if (sel('wrap-vendedor').style.display !== 'none' && sel('f-usuario').value)
        partes.push(sel('lbl-usuario').textContent + ': ' + sel('f-usuario').selectedOptions[0].text);
    partes.push('Generado: ' + new Date().toLocaleString('es-HN'));
    sel('ph-titulo').textContent = 'Reporte de ' + nombreTab;
    sel('ph-detalle').textContent = partes.join('  ·  ');
    window.print();
}

// ---------- Inicio ----------
document.querySelectorAll('.tab-btn').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('.tab-btn').forEach(x => x.classList.remove('activo'));
    b.classList.add('activo'); tab = b.dataset.tab; cargar();
}));
document.getElementById('f-rango').addEventListener('change', () => { aplicarRango(); cargar(); });
['f-desde', 'f-hasta'].forEach(id => document.getElementById(id).addEventListener('change', () => document.getElementById('f-rango').value = 'custom'));
['f-periodo', 'f-usuario'].forEach(id => document.getElementById(id).addEventListener('change', cargar));
document.getElementById('btn-aplicar').addEventListener('click', cargar);

(async () => {
    aplicarRango();
    const f = await (await fetch(API + '?accion=filtros')).json();
    if (f.success) {
        f.usuarios.forEach(u => usuarios[u.id] = u.nombre);
        document.getElementById('f-usuario').innerHTML += f.usuarios.map(u => `<option value="${u.id}">${esc(u.nombre)}</option>`).join('');
        f.empresas.forEach(e => { empresas[e.id] = e.nombre; colorPara('empresa_id', String(e.id)); });
        if (HAY_EMPRESAS) {
            document.getElementById('f-empresas').innerHTML = f.empresas.map(e =>
                `<label class="flex items-center gap-1.5"><input type="checkbox" class="chk-empresa" value="${e.id}" checked onchange="cargar()"> ${esc(e.nombre)}</label>`).join('');
        }
    }
    cargar();
})();
</script>
</body>
</html>
