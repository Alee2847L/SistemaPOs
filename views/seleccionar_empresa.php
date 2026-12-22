<?php
// views/seleccionar_empresa.php
// Lo incluye index.php cuando el cliente maneja varias empresas y el usuario
// todavía no ha elegido una. Requiere $empresas (de empresasDisponibles()).
if (!isset($empresas)) {
    header("Location: ../index.php");
    exit;
}
$empresas = $empresasUsuario ?? $empresas; // solo las empresas a las que puede entrar

$colores = [
    'blue'    => 'bg-blue-50 text-blue-600 group-hover:bg-blue-600',
    'purple'  => 'bg-purple-50 text-purple-600 group-hover:bg-purple-600',
    'emerald' => 'bg-emerald-50 text-emerald-600 group-hover:bg-emerald-600',
    'amber'   => 'bg-amber-50 text-amber-600 group-hover:bg-amber-600',
    'rose'    => 'bg-rose-50 text-rose-600 group-hover:bg-rose-600',
    'teal'    => 'bg-teal-50 text-teal-600 group-hover:bg-teal-600',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Seleccionar empresa</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>body { font-family: 'Inter', sans-serif; }</style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased min-h-screen flex flex-col">

    <header class="bg-white border-b border-slate-200 px-4 sm:px-8 py-3.5 flex justify-between items-center shadow-sm">
        <div class="flex items-center gap-3">
            <div class="bg-blue-600 text-white p-2 rounded-xl"><i class="fa-solid fa-building"></i></div>
            <span class="font-bold text-slate-900">Mis empresas</span>
        </div>
        <div class="flex items-center gap-3">
            <span class="text-sm text-slate-600 hidden sm:inline">
                Hola, <strong><?php echo htmlspecialchars($_SESSION['usuario_nombre'] ?? 'Usuario'); ?></strong>
            </span>
            <button onclick="cerrarSesion()" class="text-sm font-medium text-rose-600 bg-rose-50 hover:bg-rose-100 px-3 py-1.5 rounded-xl transition">
                <i class="fa-solid fa-power-off text-xs"></i> Cerrar Sesión
            </button>
        </div>
    </header>

    <main class="flex-1 w-full max-w-5xl mx-auto px-4 sm:px-8 py-10">
        <h1 class="text-2xl font-bold text-slate-900">¿Con qué empresa vas a trabajar?</h1>
        <p class="text-slate-500 text-sm mt-1 mb-8">Puedes cambiar de empresa en cualquier momento desde el menú superior.</p>

        <?php if (empty($empresas)): ?>
        <div class="bg-white border border-slate-200 rounded-2xl p-8 text-center text-slate-600">
            <i class="fa-solid fa-lock text-3xl text-slate-400 mb-3"></i>
            <p class="font-semibold">No tienes acceso a ninguna empresa.</p>
            <p class="text-sm text-slate-500">Pide a tu administrador que te dé permiso en Configuración &gt; Empleados &gt; Permisos.</p>
        </div>
        <?php endif; ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
            <?php foreach ($empresas as $e):
                $clase = $colores[$e['color']] ?? $colores['blue']; ?>
            <form method="POST" action="index.php">
                <input type="hidden" name="empresa_id" value="<?php echo (int)$e['id']; ?>">
                <button type="submit" class="group w-full text-left bg-white p-6 rounded-2xl border border-slate-200 shadow-sm hover:shadow-md hover:border-blue-400 transition flex flex-col gap-4">
                    <?php if (!empty($e['logo'])): ?>
                    <div class="h-36 w-full flex items-center justify-center bg-slate-50 rounded-xl p-3">
                        <img src="<?php echo htmlspecialchars($e['logo']); ?>" alt="Logo <?php echo htmlspecialchars($e['nombre']); ?>"
                             class="max-h-full max-w-full w-auto object-contain">
                    </div>
                    <?php else: ?>
                    <div class="w-14 h-14 rounded-xl flex items-center justify-center text-2xl transition group-hover:text-white <?php echo $clase; ?>">
                        <?php echo htmlspecialchars($e['icono'] ?: '🏢'); ?>
                    </div>
                    <?php endif; ?>
                    <div>
                        <h2 class="font-bold text-lg text-slate-900"><?php echo htmlspecialchars($e['nombre']); ?></h2>
                        <?php if (!empty($e['descripcion'])): ?>
                        <p class="text-sm text-slate-500"><?php echo htmlspecialchars($e['descripcion']); ?></p>
                        <?php endif; ?>
                    </div>
                </button>
            </form>
            <?php endforeach; ?>

            <?php if (esAdminSesion() && in_array('reportes', $_SESSION['modulos_plan'] ?? [])): ?>
            <!-- Reportes: compara todas las empresas, por eso también vive aquí -->
            <a href="views/reportes.php" class="group w-full text-left bg-white p-6 rounded-2xl border border-dashed border-indigo-300 shadow-sm hover:shadow-md hover:border-indigo-500 transition flex flex-col gap-4">
                <div class="h-36 w-full flex items-center justify-center bg-indigo-50 rounded-xl text-6xl">📊</div>
                <div>
                    <h2 class="font-bold text-lg text-slate-900">Reportes</h2>
                    <p class="text-sm text-slate-500">Vendedores, empresas, productos y puntaje</p>
                </div>
            </a>
            <?php endif; ?>

            <?php if (esAdminSesion()): ?>
            <a href="views/configuracion.php" class="group w-full text-left bg-white p-6 rounded-2xl border border-dashed border-slate-300 shadow-sm hover:shadow-md hover:border-slate-500 transition flex flex-col gap-4">
                <div class="h-36 w-full flex items-center justify-center bg-slate-100 rounded-xl text-6xl">⚙️</div>
                <div>
                    <h2 class="font-bold text-lg text-slate-900">Configuración</h2>
                    <p class="text-sm text-slate-500">Empleados y datos de facturación (CAI)</p>
                </div>
            </a>
            <?php endif; ?>
        </div>
    </main>

    <script>
        function cerrarSesion() {
            const fd = new FormData();
            fd.append('accion', 'logout');
            fetch('api/auth.php', { method: 'POST', body: fd })
                .finally(() => { window.location.href = 'views/login.php'; });
        }
    </script>
</body>
</html>
