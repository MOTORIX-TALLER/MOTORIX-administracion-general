<?php
session_start();

// Conexión a la base compartida MOTORIX (XAMPP por defecto)
$db_host = 'localhost';
$db_name = 'motorix';
$db_user = 'root';
$db_pass = '';

// Credenciales internas de administración general
const ADMIN_USER = 'admin';
const ADMIN_PASS = 'motorix123';

try {
    $pdo = new PDO(
        "mysql:host=$db_host;dbname=$db_name;charset=utf8mb4",
        $db_user,
        $db_pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (PDOException $e) {
    die("Error de conexión a la base de datos 'motorix': " . htmlspecialchars($e->getMessage()));
}

/**
 * Verifica existencia de tabla sin alterar estructuras existentes.
 */
function tablaExiste(PDO $pdo, string $tabla): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->execute([$tabla]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Verifica existencia de columna sin alterar estructuras existentes.
 */
function columnaExiste(PDO $pdo, string $tabla, string $columna): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->execute([$tabla, $columna]);
    return (int)$stmt->fetchColumn() > 0;
}

function fmtMoney(float $monto): string {
    return '$' . number_format($monto, 2, ',', '.');
}

function fmtMoneyInt(float $monto): string {
    return '$' . number_format($monto, 0, ',', '.');
}

function fmtFecha(?string $fecha, bool $conHora = false): string {
    if (!$fecha) {
        return '—';
    }
    $ts = strtotime($fecha);
    if ($ts === false) {
        return htmlspecialchars($fecha);
    }
    return $conHora ? date('d/m/Y H:i', $ts) : date('d/m/Y', $ts);
}

$tablas_requeridas = [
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
];
$estado_tablas = [];
foreach ($tablas_requeridas as $t) {
    $estado_tablas[$t] = tablaExiste($pdo, $t);
}

$esta_autenticado = !empty($_SESSION['motorix_admin_auth']);
$mensaje = '';
$tipo_mensaje = '';

// Manejo de autenticación POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'login') {
        $usuario = trim($_POST['usuario'] ?? '');
        $clave = $_POST['password'] ?? '';
        if ($usuario === ADMIN_USER && $clave === ADMIN_PASS) {
            session_regenerate_id(true);
            $_SESSION['motorix_admin_auth'] = true;
            $_SESSION['motorix_admin_user'] = $usuario;
            header("Location: index.php");
            exit;
        } else {
            $mensaje = "Usuario o contraseña incorrectos.";
            $tipo_mensaje = "error";
        }
    } elseif ($accion === 'logout') {
        unset($_SESSION['motorix_admin_auth'], $_SESSION['motorix_admin_user']);
        session_regenerate_id(true);
        header("Location: index.php");
        exit;
    }
}

// Sección activa y filtros globales
$secciones_validas = ['dashboard', 'clientes', 'garage', 'inventario', 'ventas', 'control'];
$seccion = isset($_GET['seccion']) ? trim($_GET['seccion']) : 'dashboard';
if (!in_array($seccion, $secciones_validas, true)) {
    $seccion = 'dashboard';
}

// Filtro para excluir o incluir registros de demostración (es_demo = 1)
$incluir_demo = isset($_GET['demo']) ? ($_GET['demo'] === '1') : true;
$demo_param = $incluir_demo ? '1' : '0';
$buscar = isset($_GET['buscar']) ? trim($_GET['buscar']) : '';
$f_estado = isset($_GET['estado']) ? trim($_GET['estado']) : 'Todos';
$f_tipo = isset($_GET['tipo']) ? trim($_GET['tipo']) : 'Todos';
$f_desde = isset($_GET['desde']) ? trim($_GET['desde']) : '';
$f_hasta = isset($_GET['hasta']) ? trim($_GET['hasta']) : '';
$ficha_cliente_id = isset($_GET['cliente_id']) ? (int)$_GET['cliente_id'] : 0;

if ($f_desde !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $f_desde)) {
    $f_desde = '';
}
if ($f_hasta !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $f_hasta)) {
    $f_hasta = '';
}

// Estructuras de datos para vistas
$kpi = [
    'clientes_total' => 0,
    'clientes_activos' => 0,
    'clientes_inactivos' => 0,
    'clientes_30d' => 0,
    'vehiculos_total' => 0,
    'ot_total' => 0,
    'ot_activas' => 0,
    'ot_finalizadas' => 0,
    'ot_estimado' => 0.0,
    'ot_final' => 0.0,
    'turnos_total' => 0,
    'turnos_programados' => 0,
    'detail_total' => 0,
    'detail_pendientes' => 0,
    'detail_sin_vincular' => 0,
    'prod_total' => 0,
    'prod_activos' => 0,
    'prod_unidades' => 0,
    'prod_stock_bajo' => 0,
    'prod_sin_stock' => 0,
    'prod_val_compra' => 0.0,
    'prod_val_venta' => 0.0,
    'mov_total' => 0,
    'ventas_hoy' => 0.0,
    'ventas_mes' => 0.0,
    'ventas_total' => 0.0,
    'ventas_confirmadas' => 0,
    'ventas_canceladas' => 0,
    'pedidos_total' => 0,
    'pedidos_pendientes' => 0,
    'pedidos_convertidos' => 0
];

$ot_por_estado = [];
$detail_por_servicio = [];
$inv_por_categoria = [];
$ventas_por_metodo = [];
$top_productos = [];
$ultimos_movimientos = [];
$ultimas_ventas = [];
$ultimas_ordenes = [];

// Datos específicos por pestaña
$lista_clientes = [];
$lista_vehiculos = [];
$ficha_cliente = null;
$ficha_vehiculos = [];
$ficha_ordenes = [];
$ficha_turnos = [];
$ficha_detail = [];
$ficha_ventas = [];
$ficha_pedidos = [];

$lista_ordenes = [];
$lista_turnos = [];
$lista_detail = [];
$lista_productos = [];
$lista_movimientos = [];
$lista_ventas = [];
$lista_pedidos = [];

$control_detail_sin_cliente = [];
$control_ventas_sin_restituir = [];
$control_productos_criticos = [];
$control_pedidos_sin_venta = [];

if ($esta_autenticado) {
    $cond_demo = $incluir_demo ? '' : ' AND es_demo = 0 ';
    $where_demo = $incluir_demo ? '' : ' WHERE es_demo = 0 ';

    // --- KPIs CLIENTES ---
    if ($estado_tablas['clientes']) {
        $has_estado_cli = columnaExiste($pdo, 'clientes', 'estado');
        $has_fecha_reg = columnaExiste($pdo, 'clientes', 'fecha_registro');
        $expr_fecha = $has_fecha_reg ? "COALESCE(fecha_registro, DATE(creado_en))" : "DATE(creado_en)";
        $expr_act = $has_estado_cli ? "SUM(CASE WHEN estado = 'Activo' THEN 1 ELSE 0 END)" : "COUNT(*)";
        $expr_ina = $has_estado_cli ? "SUM(CASE WHEN estado = 'Inactivo' THEN 1 ELSE 0 END)" : "0";

        $r = $pdo->query("SELECT
            COUNT(*) AS total,
            $expr_act AS activos,
            $expr_ina AS inactivos,
            SUM(CASE WHEN $expr_fecha >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS recientes
            FROM clientes")->fetch();
        $kpi['clientes_total'] = (int)($r['total'] ?? 0);
        $kpi['clientes_activos'] = (int)($r['activos'] ?? 0);
        $kpi['clientes_inactivos'] = (int)($r['inactivos'] ?? 0);
        $kpi['clientes_30d'] = (int)($r['recientes'] ?? 0);
    }

    // --- KPIs VEHÍCULOS ---
    if ($estado_tablas['vehiculos']) {
        $kpi['vehiculos_total'] = (int)$pdo->query("SELECT COUNT(*) FROM vehiculos")->fetchColumn();
    }

    // --- KPIs ÓRDENES DE TRABAJO ---
    if ($estado_tablas['ordenes_trabajo']) {
        $r = $pdo->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN estado IN ('Pendiente', 'En diagnóstico', 'En reparación', 'Esperando repuestos') THEN 1 ELSE 0 END) AS activas,
            SUM(CASE WHEN estado IN ('Finalizada', 'Entregada') THEN 1 ELSE 0 END) AS finalizadas,
            COALESCE(SUM(costo_estimado), 0) AS estimado,
            COALESCE(SUM(costo_final), 0) AS final_total
            FROM ordenes_trabajo")->fetch();
        $kpi['ot_total'] = (int)($r['total'] ?? 0);
        $kpi['ot_activas'] = (int)($r['activas'] ?? 0);
        $kpi['ot_finalizadas'] = (int)($r['finalizadas'] ?? 0);
        $kpi['ot_estimado'] = (float)($r['estimado'] ?? 0);
        $kpi['ot_final'] = (float)($r['final_total'] ?? 0);

        $ot_por_estado = $pdo->query("SELECT estado, COUNT(*) AS cant, COALESCE(SUM(costo_estimado), 0) AS est, COALESCE(SUM(costo_final), 0) AS fin
            FROM ordenes_trabajo
            GROUP BY estado
            ORDER BY cant DESC")->fetchAll();
    }

    // --- KPIs TURNOS GARAGE ---
    if ($estado_tablas['turnos']) {
        $r = $pdo->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN estado_turno = 'Programado' THEN 1 ELSE 0 END) AS prog
            FROM turnos")->fetch();
        $kpi['turnos_total'] = (int)($r['total'] ?? 0);
        $kpi['turnos_programados'] = (int)($r['prog'] ?? 0);
    }

    // --- KPIs SOLICITUDES DETAIL ---
    if ($estado_tablas['solicitudes_detail']) {
        $r = $pdo->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN estado IN ('Pendiente de revisión', 'Aceptado', 'Reprogramado') THEN 1 ELSE 0 END) AS pend,
            SUM(CASE WHEN cliente_id IS NULL THEN 1 ELSE 0 END) AS sin_vinc
            FROM solicitudes_detail")->fetch();
        $kpi['detail_total'] = (int)($r['total'] ?? 0);
        $kpi['detail_pendientes'] = (int)($r['pend'] ?? 0);
        $kpi['detail_sin_vincular'] = (int)($r['sin_vinc'] ?? 0);

        $detail_por_servicio = $pdo->query("SELECT servicio, COUNT(*) AS cant
            FROM solicitudes_detail
            GROUP BY servicio
            ORDER BY cant DESC")->fetchAll();
    }

    // --- KPIs INVENTARIO ---
    if ($estado_tablas['productos_inventario']) {
        $r = $pdo->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN estado = 'Activo' THEN 1 ELSE 0 END) AS activos,
            COALESCE(SUM(cantidad_disponible), 0) AS unidades,
            SUM(CASE WHEN cantidad_disponible > 0 AND cantidad_disponible <= stock_minimo THEN 1 ELSE 0 END) AS stock_bajo,
            SUM(CASE WHEN cantidad_disponible = 0 THEN 1 ELSE 0 END) AS sin_stock,
            COALESCE(SUM(cantidad_disponible * precio_compra), 0) AS val_compra,
            COALESCE(SUM(cantidad_disponible * precio_venta), 0) AS val_venta
            FROM productos_inventario
            $where_demo")->fetch();
        $kpi['prod_total'] = (int)($r['total'] ?? 0);
        $kpi['prod_activos'] = (int)($r['activos'] ?? 0);
        $kpi['prod_unidades'] = (int)($r['unidades'] ?? 0);
        $kpi['prod_stock_bajo'] = (int)($r['stock_bajo'] ?? 0);
        $kpi['prod_sin_stock'] = (int)($r['sin_stock'] ?? 0);
        $kpi['prod_val_compra'] = (float)($r['val_compra'] ?? 0);
        $kpi['prod_val_venta'] = (float)($r['val_venta'] ?? 0);

        $inv_por_categoria = $pdo->query("SELECT
            categoria,
            COUNT(*) AS cant_sku,
            COALESCE(SUM(cantidad_disponible), 0) AS unidades,
            COALESCE(SUM(cantidad_disponible * precio_venta), 0) AS valor
            FROM productos_inventario
            $where_demo
            GROUP BY categoria
            ORDER BY unidades DESC")->fetchAll();
    }

    // --- KPIs MOVIMIENTOS ---
    if ($estado_tablas['movimientos_inventario']) {
        $kpi['mov_total'] = (int)$pdo->query("SELECT COUNT(*) FROM movimientos_inventario $where_demo")->fetchColumn();
    }

    // --- KPIs VENTAS Y PEDIDOS ---
    if ($estado_tablas['ventas_parts']) {
        $kpi['ventas_hoy'] = (float)$pdo->query("SELECT COALESCE(SUM(total), 0)
            FROM ventas_parts
            WHERE estado = 'Confirmada' AND DATE(fecha_hora) = CURDATE() $cond_demo")->fetchColumn();

        $kpi['ventas_mes'] = (float)$pdo->query("SELECT COALESCE(SUM(total), 0)
            FROM ventas_parts
            WHERE estado = 'Confirmada'
              AND YEAR(fecha_hora) = YEAR(CURDATE())
              AND MONTH(fecha_hora) = MONTH(CURDATE()) $cond_demo")->fetchColumn();

        $rv = $pdo->query("SELECT
            COALESCE(SUM(CASE WHEN estado = 'Confirmada' THEN total ELSE 0 END), 0) AS total_ok,
            SUM(CASE WHEN estado = 'Confirmada' THEN 1 ELSE 0 END) AS cant_ok,
            SUM(CASE WHEN estado = 'Cancelada' THEN 1 ELSE 0 END) AS cant_canc
            FROM ventas_parts
            WHERE 1=1 $cond_demo")->fetch();
        $kpi['ventas_total'] = (float)($rv['total_ok'] ?? 0);
        $kpi['ventas_confirmadas'] = (int)($rv['cant_ok'] ?? 0);
        $kpi['ventas_canceladas'] = (int)($rv['cant_canc'] ?? 0);

        $ventas_por_metodo = $pdo->query("SELECT metodo_pago, COUNT(*) AS cant, COALESCE(SUM(total), 0) AS monto
            FROM ventas_parts
            WHERE estado = 'Confirmada' $cond_demo
            GROUP BY metodo_pago
            ORDER BY monto DESC")->fetchAll();

        if ($estado_tablas['venta_items'] && $estado_tablas['productos_inventario']) {
            $top_productos = $pdo->query("SELECT p.sku, p.nombre, SUM(vi.cantidad) AS unidades, SUM(vi.subtotal) AS monto
                FROM venta_items vi
                INNER JOIN ventas_parts vp ON vi.venta_id = vp.id
                INNER JOIN productos_inventario p ON vi.producto_id = p.id
                WHERE vp.estado = 'Confirmada' " . ($incluir_demo ? '' : ' AND vp.es_demo = 0 ') . "
                GROUP BY p.id, p.sku, p.nombre
                ORDER BY unidades DESC, monto DESC
                LIMIT 6")->fetchAll();
        }
    }

    if ($estado_tablas['pedidos_parts']) {
        $rp = $pdo->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN estado IN ('Pendiente', 'En preparación', 'Listo para retirar') THEN 1 ELSE 0 END) AS pend,
            SUM(CASE WHEN venta_id IS NOT NULL THEN 1 ELSE 0 END) AS conv
            FROM pedidos_parts
            WHERE 1=1 $cond_demo")->fetch();
        $kpi['pedidos_total'] = (int)($rp['total'] ?? 0);
        $kpi['pedidos_pendientes'] = (int)($rp['pend'] ?? 0);
        $kpi['pedidos_convertidos'] = (int)($rp['conv'] ?? 0);
    }

    // ==================== DATOS POR SECCIÓN ====================
    if ($seccion === 'dashboard') {
        if ($estado_tablas['ordenes_trabajo']) {
            $ultimas_ordenes = $pdo->query("SELECT ot.numero_orden, ot.fecha_ingreso, ot.estado, ot.costo_estimado, ot.costo_final,
                c.nombre_completo, v.patente, v.marca, v.modelo
                FROM ordenes_trabajo ot
                LEFT JOIN clientes c ON ot.cliente_id = c.id
                LEFT JOIN vehiculos v ON ot.vehiculo_id = v.id
                ORDER BY ot.fecha_ingreso DESC
                LIMIT 5")->fetchAll();
        }
        if ($estado_tablas['ventas_parts']) {
            $ultimas_ventas = $pdo->query("SELECT vp.numero_venta, vp.fecha_hora, vp.total, vp.metodo_pago, vp.estado, vp.es_demo,
                COALESCE(c.nombre_completo, vp.cliente_ocasional_nombre, 'Cliente ocasional') AS cliente_nombre
                FROM ventas_parts vp
                LEFT JOIN clientes c ON vp.cliente_id = c.id
                WHERE 1=1 " . ($incluir_demo ? '' : ' AND vp.es_demo = 0 ') . "
                ORDER BY vp.fecha_hora DESC, vp.id DESC
                LIMIT 5")->fetchAll();
        }
        if ($estado_tablas['movimientos_inventario'] && $estado_tablas['productos_inventario']) {
            $ultimos_movimientos = $pdo->query("SELECT m.codigo_movimiento, m.tipo_movimiento, m.cantidad, m.stock_anterior, m.stock_posterior,
                m.fecha_hora, m.es_demo, p.sku, p.nombre
                FROM movimientos_inventario m
                INNER JOIN productos_inventario p ON m.producto_id = p.id
                WHERE 1=1 " . ($incluir_demo ? '' : ' AND m.es_demo = 0 ') . "
                ORDER BY m.fecha_hora DESC, m.id DESC
                LIMIT 6")->fetchAll();
        }
    }

    if ($seccion === 'clientes') {
        if ($estado_tablas['clientes']) {
            $cond = [];
            $params = [];
            if ($buscar !== '') {
                $cond[] = "(c.nombre_completo LIKE ? OR c.documento LIKE ? OR c.email LIKE ? OR c.telefono LIKE ?)";
                $lk = "%$buscar%";
                $params = [$lk, $lk, $lk, $lk];
            }
            if ($f_estado !== 'Todos' && columnaExiste($pdo, 'clientes', 'estado')) {
                $cond[] = "c.estado = ?";
                $params[] = $f_estado;
            }
            $w = $cond ? 'WHERE ' . implode(' AND ', $cond) : '';
            $sub_veh = $estado_tablas['vehiculos'] ? "(SELECT COUNT(*) FROM vehiculos v WHERE v.cliente_id = c.id)" : "0";
            $sub_ot = $estado_tablas['ordenes_trabajo'] ? "(SELECT COUNT(*) FROM ordenes_trabajo ot WHERE ot.cliente_id = c.id)" : "0";
            $sub_tur = $estado_tablas['turnos'] ? "(SELECT COUNT(*) FROM turnos t WHERE t.cliente_id = c.id)" : "0";
            $sub_det = $estado_tablas['solicitudes_detail'] ? "(SELECT COUNT(*) FROM solicitudes_detail sd WHERE sd.cliente_id = c.id)" : "0";
            $sub_vta = $estado_tablas['ventas_parts'] ? "(SELECT COUNT(*) FROM ventas_parts vp WHERE vp.cliente_id = c.id AND vp.estado = 'Confirmada')" : "0";
            $sub_ped = $estado_tablas['pedidos_parts'] ? "(SELECT COUNT(*) FROM pedidos_parts pp WHERE pp.cliente_id = c.id)" : "0";

            $stmt = $pdo->prepare("SELECT c.*,
                $sub_veh AS cant_vehiculos,
                $sub_ot AS cant_ordenes,
                $sub_tur AS cant_turnos,
                $sub_det AS cant_detail,
                $sub_vta AS cant_ventas,
                $sub_ped AS cant_pedidos
                FROM clientes c
                $w
                ORDER BY c.id DESC");
            $stmt->execute($params);
            $lista_clientes = $stmt->fetchAll();

            if ($ficha_cliente_id > 0) {
                $stF = $pdo->prepare("SELECT * FROM clientes WHERE id = ?");
                $stF->execute([$ficha_cliente_id]);
                $ficha_cliente = $stF->fetch();

                if ($ficha_cliente) {
                    if ($estado_tablas['vehiculos']) {
                        $s = $pdo->prepare("SELECT * FROM vehiculos WHERE cliente_id = ? ORDER BY id DESC");
                        $s->execute([$ficha_cliente_id]);
                        $ficha_vehiculos = $s->fetchAll();
                    }
                    if ($estado_tablas['ordenes_trabajo']) {
                        $s = $pdo->prepare("SELECT ot.*, v.patente, v.marca, v.modelo
                            FROM ordenes_trabajo ot
                            LEFT JOIN vehiculos v ON ot.vehiculo_id = v.id
                            WHERE ot.cliente_id = ?
                            ORDER BY ot.fecha_ingreso DESC");
                        $s->execute([$ficha_cliente_id]);
                        $ficha_ordenes = $s->fetchAll();
                    }
                    if ($estado_tablas['turnos']) {
                        $s = $pdo->prepare("SELECT t.*, v.patente FROM turnos t LEFT JOIN vehiculos v ON t.vehiculo_id = v.id WHERE t.cliente_id = ? ORDER BY t.fecha_turno DESC");
                        $s->execute([$ficha_cliente_id]);
                        $ficha_turnos = $s->fetchAll();
                    }
                    if ($estado_tablas['solicitudes_detail']) {
                        $s = $pdo->prepare("SELECT * FROM solicitudes_detail WHERE cliente_id = ? ORDER BY fecha_preferida DESC");
                        $s->execute([$ficha_cliente_id]);
                        $ficha_detail = $s->fetchAll();
                    }
                    if ($estado_tablas['ventas_parts']) {
                        $s = $pdo->prepare("SELECT * FROM ventas_parts WHERE cliente_id = ? ORDER BY fecha_hora DESC");
                        $s->execute([$ficha_cliente_id]);
                        $ficha_ventas = $s->fetchAll();
                    }
                    if ($estado_tablas['pedidos_parts']) {
                        $s = $pdo->prepare("SELECT * FROM pedidos_parts WHERE cliente_id = ? ORDER BY fecha_pedido DESC");
                        $s->execute([$ficha_cliente_id]);
                        $ficha_pedidos = $s->fetchAll();
                    }
                }
            }
        }
        if ($estado_tablas['vehiculos']) {
            $lista_vehiculos = $pdo->query("SELECT v.*, c.nombre_completo AS cliente_nombre, c.documento AS cliente_doc
                FROM vehiculos v
                LEFT JOIN clientes c ON v.cliente_id = c.id
                ORDER BY v.id DESC")->fetchAll();
        }
    }

    if ($seccion === 'garage') {
        if ($estado_tablas['ordenes_trabajo']) {
            $cond = [];
            $params = [];
            if ($buscar !== '') {
                $cond[] = "(ot.numero_orden LIKE ? OR c.nombre_completo LIKE ? OR v.patente LIKE ? OR ot.problema_informado LIKE ?)";
                $lk = "%$buscar%";
                $params = [$lk, $lk, $lk, $lk];
            }
            if ($f_estado !== 'Todos') {
                $cond[] = "ot.estado = ?";
                $params[] = $f_estado;
            }
            $w = $cond ? 'WHERE ' . implode(' AND ', $cond) : '';
            $stmt = $pdo->prepare("SELECT ot.*, c.nombre_completo, v.patente, v.marca, v.modelo
                FROM ordenes_trabajo ot
                LEFT JOIN clientes c ON ot.cliente_id = c.id
                LEFT JOIN vehiculos v ON ot.vehiculo_id = v.id
                $w
                ORDER BY ot.fecha_ingreso DESC");
            $stmt->execute($params);
            $lista_ordenes = $stmt->fetchAll();
        }
        if ($estado_tablas['turnos']) {
            $lista_turnos = $pdo->query("SELECT t.*, c.nombre_completo, v.patente, v.marca, v.modelo
                FROM turnos t
                LEFT JOIN clientes c ON t.cliente_id = c.id
                LEFT JOIN vehiculos v ON t.vehiculo_id = v.id
                ORDER BY t.fecha_turno DESC")->fetchAll();
        }
        if ($estado_tablas['solicitudes_detail']) {
            $lista_detail = $pdo->query("SELECT sd.*, c.nombre_completo AS cliente_reg_nombre
                FROM solicitudes_detail sd
                LEFT JOIN clientes c ON sd.cliente_id = c.id
                ORDER BY sd.fecha_preferida DESC, sd.id DESC")->fetchAll();
        }
    }

    if ($seccion === 'inventario') {
        if ($estado_tablas['productos_inventario']) {
            $cond = [];
            $params = [];
            if (!$incluir_demo) {
                $cond[] = "p.es_demo = 0";
            }
            if ($buscar !== '') {
                $cond[] = "(p.sku LIKE ? OR p.nombre LIKE ? OR p.marca LIKE ? OR p.categoria LIKE ?)";
                $lk = "%$buscar%";
                $params = [$lk, $lk, $lk, $lk];
            }
            if ($f_estado === 'Stock bajo') {
                $cond[] = "p.cantidad_disponible > 0 AND p.cantidad_disponible <= p.stock_minimo";
            } elseif ($f_estado === 'Sin stock') {
                $cond[] = "p.cantidad_disponible = 0";
            } elseif (in_array($f_estado, ['Activo', 'Inactivo'], true)) {
                $cond[] = "p.estado = ?";
                $params[] = $f_estado;
            }
            $w = $cond ? 'WHERE ' . implode(' AND ', $cond) : '';
            $stmt = $pdo->prepare("SELECT p.* FROM productos_inventario p $w ORDER BY p.cantidad_disponible ASC, p.nombre ASC");
            $stmt->execute($params);
            $lista_productos = $stmt->fetchAll();
        }
        if ($estado_tablas['movimientos_inventario'] && $estado_tablas['productos_inventario']) {
            $condM = [];
            $paramsM = [];
            if (!$incluir_demo) {
                $condM[] = "m.es_demo = 0";
            }
            if ($f_tipo !== 'Todos') {
                $condM[] = "m.tipo_movimiento = ?";
                $paramsM[] = $f_tipo;
            }
            if ($f_desde !== '') {
                $condM[] = "DATE(m.fecha_hora) >= ?";
                $paramsM[] = $f_desde;
            }
            if ($f_hasta !== '') {
                $condM[] = "DATE(m.fecha_hora) <= ?";
                $paramsM[] = $f_hasta;
            }
            $wM = $condM ? 'WHERE ' . implode(' AND ', $condM) : '';
            $stmtM = $pdo->prepare("SELECT m.*, p.sku, p.nombre AS prod_nombre,
                ot.numero_orden, vp.numero_venta
                FROM movimientos_inventario m
                INNER JOIN productos_inventario p ON m.producto_id = p.id
                LEFT JOIN ordenes_trabajo ot ON m.orden_trabajo_id = ot.id
                LEFT JOIN ventas_parts vp ON m.venta_id = vp.id
                $wM
                ORDER BY m.fecha_hora DESC, m.id DESC
                LIMIT 120");
            $stmtM->execute($paramsM);
            $lista_movimientos = $stmtM->fetchAll();
        }
    }

    if ($seccion === 'ventas') {
        if ($estado_tablas['ventas_parts']) {
            $condV = [];
            $paramsV = [];
            if (!$incluir_demo) {
                $condV[] = "vp.es_demo = 0";
            }
            if ($buscar !== '') {
                $condV[] = "(vp.numero_venta LIKE ? OR c.nombre_completo LIKE ? OR vp.cliente_ocasional_nombre LIKE ? OR vp.cliente_ocasional_doc LIKE ?)";
                $lk = "%$buscar%";
                $paramsV = [$lk, $lk, $lk, $lk];
            }
            if (in_array($f_estado, ['Confirmada', 'Cancelada'], true)) {
                $condV[] = "vp.estado = ?";
                $paramsV[] = $f_estado;
            }
            if ($f_desde !== '') {
                $condV[] = "DATE(vp.fecha_hora) >= ?";
                $paramsV[] = $f_desde;
            }
            if ($f_hasta !== '') {
                $condV[] = "DATE(vp.fecha_hora) <= ?";
                $paramsV[] = $f_hasta;
            }
            $wV = $condV ? 'WHERE ' . implode(' AND ', $condV) : '';
            $stmtV = $pdo->prepare("SELECT vp.*,
                COALESCE(c.nombre_completo, vp.cliente_ocasional_nombre, 'Cliente ocasional') AS cliente_nombre,
                COALESCE(c.documento, vp.cliente_ocasional_doc, '—') AS cliente_doc,
                (SELECT COUNT(*) FROM venta_items vi WHERE vi.venta_id = vp.id) AS cant_items
                FROM ventas_parts vp
                LEFT JOIN clientes c ON vp.cliente_id = c.id
                $wV
                ORDER BY vp.fecha_hora DESC, vp.id DESC");
            $stmtV->execute($paramsV);
            $lista_ventas = $stmtV->fetchAll();
        }
        if ($estado_tablas['pedidos_parts']) {
            $lista_pedidos = $pdo->query("SELECT pp.*,
                COALESCE(c.nombre_completo, pp.cliente_ocasional_nombre, 'Cliente ocasional') AS cliente_nombre,
                vp.numero_venta,
                (SELECT COUNT(*) FROM pedido_items pi WHERE pi.pedido_id = pp.id) AS cant_items
                FROM pedidos_parts pp
                LEFT JOIN clientes c ON pp.cliente_id = c.id
                LEFT JOIN ventas_parts vp ON pp.venta_id = vp.id
                WHERE 1=1 " . ($incluir_demo ? '' : ' AND pp.es_demo = 0 ') . "
                ORDER BY pp.fecha_pedido DESC, pp.id DESC")->fetchAll();
        }
    }

    if ($seccion === 'control') {
        if ($estado_tablas['solicitudes_detail']) {
            $control_detail_sin_cliente = $pdo->query("SELECT id, numero_solicitud, documento_cliente, nombre_cliente, patente_solicitada, servicio, fecha_preferida, estado
                FROM solicitudes_detail
                WHERE cliente_id IS NULL
                ORDER BY fecha_preferida DESC")->fetchAll();
        }
        if ($estado_tablas['ventas_parts']) {
            $control_ventas_sin_restituir = $pdo->query("SELECT id, numero_venta, fecha_hora, total, stock_descontado, stock_restituido, es_demo
                FROM ventas_parts
                WHERE estado = 'Cancelada' AND stock_descontado = 1 AND stock_restituido = 0
                ORDER BY fecha_hora DESC")->fetchAll();
        }
        if ($estado_tablas['productos_inventario']) {
            $control_productos_criticos = $pdo->query("SELECT id, sku, nombre, categoria, cantidad_disponible, stock_minimo, estado, es_demo
                FROM productos_inventario
                WHERE cantidad_disponible <= stock_minimo " . ($incluir_demo ? '' : ' AND es_demo = 0 ') . "
                ORDER BY cantidad_disponible ASC, nombre ASC")->fetchAll();
        }
        if ($estado_tablas['pedidos_parts']) {
            $control_pedidos_sin_venta = $pdo->query("SELECT pp.id, pp.numero_pedido, pp.fecha_pedido, pp.total, pp.estado, pp.es_demo,
                COALESCE(c.nombre_completo, pp.cliente_ocasional_nombre, 'Cliente ocasional') AS cliente_nombre
                FROM pedidos_parts pp
                LEFT JOIN clientes c ON pp.cliente_id = c.id
                WHERE pp.venta_id IS NULL AND pp.estado IN ('Pendiente', 'En preparación', 'Listo para retirar') " . ($incluir_demo ? '' : ' AND pp.es_demo = 0 ') . "
                ORDER BY pp.fecha_pedido ASC")->fetchAll();
        }
    }
}

$titulos_seccion = [
    'dashboard'  => ['Resumen Ejecutivo', 'Indicadores consolidados de todo el ecosistema MOTORIX'],
    'clientes'   => ['Clientes y Vehículos', 'Consulta unificada de titulares, parque automotor y operaciones asociadas'],
    'garage'     => ['Taller y Detail', 'Supervisión de órdenes de trabajo, turnos de Garage y solicitudes de Detail'],
    'inventario' => ['Inventario y Movimientos', 'Control de existencias, alertas de stock y auditoría de movimientos'],
    'ventas'     => ['Ventas y Pedidos', 'Supervisión comercial de MOTORIX Parts con totales e ítems'],
    'control'    => ['Control de Consistencia', 'Herramientas de auditoría en solo lectura para detectar desvíos']
];
$titulo_actual = $titulos_seccion[$seccion][0];
$subtitulo_actual = $titulos_seccion[$seccion][1];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MOTORIX — Administración General y Estadísticas</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>

<?php if (!$esta_autenticado): ?>
    <!-- ==================== ACCESO ADMINISTRATIVO ==================== -->
    <div class="login-wrapper">
        <div class="login-card">
            <div class="card-header">
                <h2>MOTORIX — Administración General</h2>
            </div>
            <div class="card-body">
                <?php if ($mensaje !== ''): ?>
                    <div class="alert alert-error"><?= htmlspecialchars($mensaje) ?></div>
                <?php endif; ?>

                <div class="login-hint">
                    Acceso exclusivo del personal MOTORIX (XAMPP): usuario <strong>admin</strong> / contraseña <strong>motorix123</strong>
                </div>

                <form method="POST" action="index.php">
                    <input type="hidden" name="accion" value="login">
                    <div class="form-grid" style="grid-template-columns:1fr;">
                        <div class="form-group">
                            <label for="usuario">Usuario</label>
                            <input type="text" name="usuario" id="usuario" class="control" required autofocus>
                        </div>
                        <div class="form-group">
                            <label for="password">Contraseña</label>
                            <input type="password" name="password" id="password" class="control" required>
                        </div>
                    </div>
                    <div class="form-footer">
                        <button type="submit" class="btn btn-primary" style="width:100%;">Ingresar al Centro de Control</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php else: ?>
    <!-- ==================== PANEL CENTRAL MOTORIX ==================== -->
    <div class="layout">
        <aside class="sidebar">
            <div class="sidebar-header">
                <span class="sidebar-eyebrow">Ecosistema MOTORIX</span>
                <h2>Admin General</h2>
                <p>Garage · Detail · Parts</p>
            </div>

            <nav class="sidebar-nav">
                <a href="index.php?seccion=dashboard&demo=<?= $demo_param ?>" class="nav-link <?= $seccion === 'dashboard' ? 'active' : '' ?>">
                    <span>&#9632;</span> Resumen Ejecutivo
                </a>
                <a href="index.php?seccion=clientes&demo=<?= $demo_param ?>" class="nav-link <?= $seccion === 'clientes' ? 'active' : '' ?>">
                    <span>&#9787;</span> Clientes y Vehículos
                </a>
                <a href="index.php?seccion=garage&demo=<?= $demo_param ?>" class="nav-link <?= $seccion === 'garage' ? 'active' : '' ?>">
                    <span>&#9881;</span> Taller y Detail
                </a>
                <a href="index.php?seccion=inventario&demo=<?= $demo_param ?>" class="nav-link <?= $seccion === 'inventario' ? 'active' : '' ?>">
                    <span>&#9776;</span> Inventario y Stock
                </a>
                <a href="index.php?seccion=ventas&demo=<?= $demo_param ?>" class="nav-link <?= $seccion === 'ventas' ? 'active' : '' ?>">
                    <span>&#36;</span> Ventas y Pedidos
                </a>
                <a href="index.php?seccion=control&demo=<?= $demo_param ?>" class="nav-link <?= $seccion === 'control' ? 'active' : '' ?>">
                    <span>&#9888;</span> Control y Auditoría
                </a>
            </nav>

            <div class="sidebar-footer">
                MOTORIX · Panel Central v1.0<br>
                Base compartida: <strong>motorix</strong>
            </div>
        </aside>

        <div class="main-area">
            <header class="topbar">
                <div>
                    <h1><?= htmlspecialchars($titulo_actual) ?></h1>
                    <p><?= htmlspecialchars($subtitulo_actual) ?></p>
                </div>

                <div class="topbar-actions">
                    <div class="demo-toggle" title="Filtrar registros marcados con es_demo = 1 en Parts">
                        <span>Datos DEMO:</span>
                        <a href="index.php?seccion=<?= urlencode($seccion) ?>&demo=1" class="btn btn-sm <?= $incluir_demo ? 'btn-primary' : 'btn-secondary' ?>">Incluir</a>
                        <a href="index.php?seccion=<?= urlencode($seccion) ?>&demo=0" class="btn btn-sm <?= !$incluir_demo ? 'btn-primary' : 'btn-secondary' ?>">Ocultar</a>
                    </div>
                    <button type="button" class="btn btn-sky btn-sm" onclick="window.print()">Imprimir Vista</button>
                    <form method="POST" action="index.php" style="display:inline;">
                        <input type="hidden" name="accion" value="logout">
                        <button type="submit" class="btn btn-danger btn-sm">Cerrar Sesión</button>
                    </form>
                </div>
            </header>

            <main class="container">
                <?php if (!$incluir_demo): ?>
                    <div class="alert alert-info">
                        Mostrando únicamente registros reales (excluyendo filas marcadas con <code>es_demo = 1</code> en Inventario, Movimientos, Pedidos y Ventas).
                    </div>
                <?php endif; ?>

                <?php if ($seccion === 'dashboard'): ?>
                    <!-- ==================== RESUMEN EJECUTIVO ==================== -->
                    <section class="stats-grid">
                        <div class="stat-card navy">
                            <div class="stat-label">Clientes Registrados</div>
                            <div class="stat-value"><?= $kpi['clientes_total'] ?></div>
                            <div class="stat-sub"><?= $kpi['clientes_activos'] ?> activos · <?= $kpi['clientes_30d'] ?> nuevos (30 días)</div>
                        </div>

                        <div class="stat-card blue">
                            <div class="stat-label">Vehículos Administrados</div>
                            <div class="stat-value"><?= $kpi['vehiculos_total'] ?></div>
                            <div class="stat-sub">Parque automotor registrado</div>
                        </div>

                        <div class="stat-card sky">
                            <div class="stat-label">Órdenes de Trabajo</div>
                            <div class="stat-value"><?= $kpi['ot_total'] ?></div>
                            <div class="stat-sub"><?= $kpi['ot_activas'] ?> activas · <?= $kpi['ot_finalizadas'] ?> finalizadas/entregadas</div>
                        </div>

                        <div class="stat-card blue">
                            <div class="stat-label">Turnos y Detail</div>
                            <div class="stat-value"><?= $kpi['turnos_total'] + $kpi['detail_total'] ?></div>
                            <div class="stat-sub"><?= $kpi['turnos_programados'] ?> Garage prog. · <?= $kpi['detail_pendientes'] ?> Detail pendientes</div>
                        </div>

                        <div class="stat-card <?= ($kpi['prod_sin_stock'] > 0 || $kpi['prod_stock_bajo'] > 0) ? 'warn' : 'success' ?>">
                            <div class="stat-label">Inventario Disponible</div>
                            <div class="stat-value"><?= number_format($kpi['prod_unidades'], 0, ',', '.') ?> u.</div>
                            <div class="stat-sub"><?= $kpi['prod_stock_bajo'] ?> bajo mínimo · <?= $kpi['prod_sin_stock'] ?> sin stock</div>
                        </div>

                        <div class="stat-card success">
                            <div class="stat-label">Ventas del Mes</div>
                            <div class="stat-value"><?= fmtMoneyInt($kpi['ventas_mes']) ?></div>
                            <div class="stat-sub">Hoy: <?= fmtMoneyInt($kpi['ventas_hoy']) ?> · Pedidos pend.: <?= $kpi['pedidos_pendientes'] ?></div>
                        </div>
                    </section>

                    <section class="two-col">
                        <!-- Distribución OT -->
                        <div class="card">
                            <div class="card-header">
                                <h2>Órdenes de Trabajo por Estado</h2>
                                <span class="header-meta">Estimado: <?= fmtMoneyInt($kpi['ot_estimado']) ?></span>
                            </div>
                            <div class="card-body">
                                <?php if (empty($ot_por_estado)): ?>
                                    <p class="empty-msg">Sin órdenes de trabajo registradas.</p>
                                <?php else: ?>
                                    <div class="bar-chart">
                                        <?php
                                        $maxOt = max(array_column($ot_por_estado, 'cant')) ?: 1;
                                        foreach ($ot_por_estado as $row):
                                            $pct = round(((int)$row['cant'] / $maxOt) * 100);
                                        ?>
                                            <div class="bar-row">
                                                <div class="bar-label">
                                                    <span><?= htmlspecialchars($row['estado']) ?></span>
                                                    <strong><?= (int)$row['cant'] ?></strong>
                                                </div>
                                                <div class="bar-track">
                                                    <div class="bar-fill" style="width:<?= $pct ?>%;"></div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Distribución Ventas por método de pago -->
                        <div class="card">
                            <div class="card-header">
                                <h2>Ventas por Método de Pago</h2>
                                <span class="header-meta">Total OK: <?= fmtMoneyInt($kpi['ventas_total']) ?></span>
                            </div>
                            <div class="card-body">
                                <?php if (empty($ventas_por_metodo)): ?>
                                    <p class="empty-msg">Sin ventas confirmadas para el filtro actual.</p>
                                <?php else: ?>
                                    <div class="bar-chart">
                                        <?php
                                        $maxM = max(array_column($ventas_por_metodo, 'monto')) ?: 1;
                                        foreach ($ventas_por_metodo as $pm):
                                            $pct = round(((float)$pm['monto'] / $maxM) * 100);
                                        ?>
                                            <div class="bar-row">
                                                <div class="bar-label">
                                                    <span><?= htmlspecialchars($pm['metodo_pago']) ?> (<?= (int)$pm['cant'] ?>)</span>
                                                    <strong><?= fmtMoneyInt((float)$pm['monto']) ?></strong>
                                                </div>
                                                <div class="bar-track">
                                                    <div class="bar-fill sky" style="width:<?= $pct ?>%;"></div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>

                    <section class="two-col">
                        <!-- Top Productos Vendidos -->
                        <div class="card">
                            <div class="card-header">
                                <h2>Productos Más Vendidos (MOTORIX Parts)</h2>
                            </div>
                            <div class="card-body">
                                <?php if (empty($top_productos)): ?>
                                    <p class="empty-msg">Sin ventas confirmadas aún.</p>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th>SKU</th>
                                                    <th>Producto</th>
                                                    <th>Unid.</th>
                                                    <th>Monto</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($top_productos as $tp): ?>
                                                    <tr>
                                                        <td><span class="code-tag"><?= htmlspecialchars($tp['sku']) ?></span></td>
                                                        <td><?= htmlspecialchars($tp['nombre']) ?></td>
                                                        <td><strong><?= (int)$tp['unidades'] ?></strong></td>
                                                        <td><?= fmtMoneyInt((float)$tp['monto']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Inventario por categoría -->
                        <div class="card">
                            <div class="card-header">
                                <h2>Valuación de Inventario</h2>
                                <span class="header-meta">Venta: <?= fmtMoneyInt($kpi['prod_val_venta']) ?></span>
                            </div>
                            <div class="card-body">
                                <?php if (empty($inv_por_categoria)): ?>
                                    <p class="empty-msg">Sin productos en inventario para el filtro actual.</p>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th>Categoría</th>
                                                    <th>SKUs</th>
                                                    <th>Unid.</th>
                                                    <th>Val. Venta</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($inv_por_categoria as $cat): ?>
                                                    <tr>
                                                        <td><?= htmlspecialchars($cat['categoria']) ?></td>
                                                        <td><?= (int)$cat['cant_sku'] ?></td>
                                                        <td><strong><?= (int)$cat['unidades'] ?></strong></td>
                                                        <td><?= fmtMoneyInt((float)$cat['valor']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>

                    <section class="two-col">
                        <!-- Últimas órdenes -->
                        <div class="card">
                            <div class="card-header">
                                <h2>Últimas Órdenes de Trabajo</h2>
                                <a href="index.php?seccion=garage&demo=<?= $demo_param ?>" class="btn btn-sky btn-sm">Ver todas</a>
                            </div>
                            <div class="card-body">
                                <div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>N° Orden</th>
                                                <th>Cliente / Vehículo</th>
                                                <th>Estado</th>
                                                <th>Costo</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($ultimas_ordenes)): ?>
                                                <tr><td colspan="4" class="empty-msg">Sin órdenes registradas.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($ultimas_ordenes as $uo): ?>
                                                    <tr>
                                                        <td><span class="code-tag"><?= htmlspecialchars($uo['numero_orden']) ?></span></td>
                                                        <td>
                                                            <strong><?= htmlspecialchars($uo['nombre_completo'] ?? '—') ?></strong>
                                                            <span class="muted"><?= htmlspecialchars(($uo['patente'] ?? '') . ' · ' . ($uo['marca'] ?? '') . ' ' . ($uo['modelo'] ?? '')) ?></span>
                                                        </td>
                                                        <td><span class="badge b-info"><?= htmlspecialchars($uo['estado']) ?></span></td>
                                                        <td><?= fmtMoneyInt((float)$uo['costo_final'] > 0 ? (float)$uo['costo_final'] : (float)$uo['costo_estimado']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <!-- Últimas ventas -->
                        <div class="card">
                            <div class="card-header">
                                <h2>Últimas Ventas Confirmadas / Recientes</h2>
                                <a href="index.php?seccion=ventas&demo=<?= $demo_param ?>" class="btn btn-sky btn-sm">Ver todas</a>
                            </div>
                            <div class="card-body">
                                <div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>N° Venta</th>
                                                <th>Cliente</th>
                                                <th>Total</th>
                                                <th>Estado</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($ultimas_ventas)): ?>
                                                <tr><td colspan="4" class="empty-msg">Sin ventas registradas.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($ultimas_ventas as $uv): ?>
                                                    <tr>
                                                        <td>
                                                            <span class="code-tag"><?= htmlspecialchars($uv['numero_venta']) ?></span>
                                                            <?php if ((int)$uv['es_demo'] === 1): ?><span class="demo-pill">DEMO</span><?php endif; ?>
                                                        </td>
                                                        <td>
                                                            <?= htmlspecialchars($uv['cliente_nombre']) ?>
                                                            <span class="muted"><?= fmtFecha($uv['fecha_hora'], true) ?> · <?= htmlspecialchars($uv['metodo_pago']) ?></span>
                                                        </td>
                                                        <td><strong><?= fmtMoneyInt((float)$uv['total']) ?></strong></td>
                                                        <td><span class="badge <?= $uv['estado'] === 'Confirmada' ? 'b-ok' : 'b-out' ?>"><?= htmlspecialchars($uv['estado']) ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- Últimos movimientos de stock -->
                    <section class="card">
                        <div class="card-header">
                            <h2>Últimos Movimientos de Stock</h2>
                            <a href="index.php?seccion=inventario&demo=<?= $demo_param ?>" class="btn btn-sky btn-sm">Ir a Inventario</a>
                        </div>
                        <div class="card-body">
                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Código</th>
                                            <th>Fecha</th>
                                            <th>Producto</th>
                                            <th>Tipo</th>
                                            <th>Cant.</th>
                                            <th>Stock Ant. → Post.</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($ultimos_movimientos)): ?>
                                            <tr><td colspan="6" class="empty-msg">Sin movimientos de inventario.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($ultimos_movimientos as $um): ?>
                                                <tr>
                                                    <td>
                                                        <span class="code-tag"><?= htmlspecialchars($um['codigo_movimiento']) ?></span>
                                                        <?php if ((int)$um['es_demo'] === 1): ?><span class="demo-pill">DEMO</span><?php endif; ?>
                                                    </td>
                                                    <td><?= fmtFecha($um['fecha_hora'], true) ?></td>
                                                    <td><strong><?= htmlspecialchars($um['sku']) ?></strong> · <?= htmlspecialchars($um['nombre']) ?></td>
                                                    <td><span class="badge b-neutral"><?= htmlspecialchars($um['tipo_movimiento']) ?></span></td>
                                                    <td><strong><?= (int)$um['cantidad'] ?></strong></td>
                                                    <td><?= (int)$um['stock_anterior'] ?> → <strong><?= (int)$um['stock_posterior'] ?></strong></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                <?php elseif ($seccion === 'clientes'): ?>
                    <!-- ==================== CLIENTES Y VEHÍCULOS ==================== -->
                    <?php if ($ficha_cliente): ?>
                        <section class="card" id="ficha-cliente">
                            <div class="card-header">
                                <h2>Ficha Integral — <?= htmlspecialchars($ficha_cliente['nombre_completo']) ?> (ID #<?= (int)$ficha_cliente['id'] ?>)</h2>
                                <a href="index.php?seccion=clientes&demo=<?= $demo_param ?>" class="btn btn-secondary btn-sm">Cerrar Ficha</a>
                            </div>
                            <div class="card-body">
                                <div class="info-grid">
                                    <div class="info-box"><strong>DNI / CUIT</strong><span><?= htmlspecialchars($ficha_cliente['documento'] ?: '—') ?></span></div>
                                    <div class="info-box"><strong>Teléfono</strong><span><?= htmlspecialchars($ficha_cliente['telefono'] ?: '—') ?></span></div>
                                    <div class="info-box"><strong>Correo</strong><span><?= htmlspecialchars($ficha_cliente['email'] ?: '—') ?></span></div>
                                    <div class="info-box"><strong>Domicilio</strong><span><?= htmlspecialchars($ficha_cliente['domicilio'] ?? '—') ?></span></div>
                                    <div class="info-box"><strong>Estado</strong><span class="badge <?= ($ficha_cliente['estado'] ?? 'Activo') === 'Activo' ? 'b-ok' : 'b-neutral' ?>"><?= htmlspecialchars($ficha_cliente['estado'] ?? 'Activo') ?></span></div>
                                    <div class="info-box"><strong>Vehículos / OT / Ventas</strong><span><?= count($ficha_vehiculos) ?> veh. · <?= count($ficha_ordenes) ?> OT · <?= count($ficha_ventas) ?> vta.</span></div>
                                </div>

                                <div class="two-col" style="margin-top:1.25rem; margin-bottom:0;">
                                    <div>
                                        <h3 class="sub-heading">Vehículos (<?= count($ficha_vehiculos) ?>)</h3>
                                        <?php if (empty($ficha_vehiculos)): ?>
                                            <p class="empty-msg">Sin vehículos registrados.</p>
                                        <?php else: ?>
                                            <ul class="compact-list">
                                                <?php foreach ($ficha_vehiculos as $fv): ?>
                                                    <li><span class="code-tag"><?= htmlspecialchars($fv['patente']) ?></span> <?= htmlspecialchars($fv['marca'] . ' ' . $fv['modelo'] . ' (' . $fv['anio'] . ')') ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <h3 class="sub-heading">Compras y Pedidos Parts (<?= count($ficha_ventas) ?> / <?= count($ficha_pedidos) ?>)</h3>
                                        <?php if (empty($ficha_ventas) && empty($ficha_pedidos)): ?>
                                            <p class="empty-msg">Sin operaciones en MOTORIX Parts.</p>
                                        <?php else: ?>
                                            <ul class="compact-list">
                                                <?php foreach ($ficha_ventas as $fv): ?>
                                                    <li><span class="code-tag"><?= htmlspecialchars($fv['numero_venta']) ?></span> <?= fmtMoney($fv['total']) ?> — <?= htmlspecialchars($fv['estado']) ?></li>
                                                <?php endforeach; ?>
                                                <?php foreach ($ficha_pedidos as $fp): ?>
                                                    <li><span class="code-tag"><?= htmlspecialchars($fp['numero_pedido']) ?></span> <?= fmtMoney($fp['total']) ?> — Pedido <?= htmlspecialchars($fp['estado']) ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </section>
                    <?php endif; ?>

                    <section class="card">
                        <div class="card-header">
                            <h2>Clientes Registrados (<?= count($lista_clientes) ?>)</h2>
                        </div>
                        <div class="card-body">
                            <form method="GET" action="index.php" class="filter-bar">
                                <input type="hidden" name="seccion" value="clientes">
                                <input type="hidden" name="demo" value="<?= $demo_param ?>">
                                <input type="text" name="buscar" class="control search-box" placeholder="Buscar por nombre, documento, email o teléfono..." value="<?= htmlspecialchars($buscar) ?>">
                                <select name="estado" class="control" onchange="this.form.submit()">
                                    <option value="Todos" <?= $f_estado === 'Todos' ? 'selected' : '' ?>>Todos los estados</option>
                                    <option value="Activo" <?= $f_estado === 'Activo' ? 'selected' : '' ?>>Activo</option>
                                    <option value="Inactivo" <?= $f_estado === 'Inactivo' ? 'selected' : '' ?>>Inactivo</option>
                                </select>
                                <button type="submit" class="btn btn-primary">Filtrar</button>
                                <a href="index.php?seccion=clientes&demo=<?= $demo_param ?>" class="btn btn-secondary">Limpiar</a>
                            </form>

                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>ID / Documento</th>
                                            <th>Nombre / Razón Social</th>
                                            <th>Contacto</th>
                                            <th>Garage</th>
                                            <th>Detail</th>
                                            <th>Parts</th>
                                            <th>Estado</th>
                                            <th>Acción</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($lista_clientes)): ?>
                                            <tr><td colspan="8" class="empty-msg">No se encontraron clientes.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($lista_clientes as $c): ?>
                                                <tr>
                                                    <td>
                                                        <span class="code-tag"><?= htmlspecialchars($c['documento'] ?: 'S/D') ?></span>
                                                        <span class="muted">ID #<?= (int)$c['id'] ?></span>
                                                    </td>
                                                    <td><strong><?= htmlspecialchars($c['nombre_completo']) ?></strong></td>
                                                    <td>
                                                        <span><?= htmlspecialchars($c['telefono'] ?: '—') ?></span>
                                                        <span class="muted"><?= htmlspecialchars($c['email'] ?: '—') ?></span>
                                                    </td>
                                                    <td><?= (int)$c['cant_vehiculos'] ?> veh. · <?= (int)$c['cant_ordenes'] ?> OT</td>
                                                    <td><?= (int)$c['cant_detail'] ?> sol.</td>
                                                    <td><?= (int)$c['cant_ventas'] ?> vta. · <?= (int)$c['cant_pedidos'] ?> ped.</td>
                                                    <td><span class="badge <?= ($c['estado'] ?? 'Activo') === 'Activo' ? 'b-ok' : 'b-neutral' ?>"><?= htmlspecialchars($c['estado'] ?? 'Activo') ?></span></td>
                                                    <td><a href="index.php?seccion=clientes&cliente_id=<?= (int)$c['id'] ?>&demo=<?= $demo_param ?>#ficha-cliente" class="btn btn-sky btn-sm">Ver Ficha</a></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                    <section class="card">
                        <div class="card-header">
                            <h2>Parque Automotor Registrado (<?= count($lista_vehiculos) ?>)</h2>
                        </div>
                        <div class="card-body">
                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Patente</th>
                                            <th>Marca y Modelo</th>
                                            <th>Año / Color</th>
                                            <th>Tipo / Km</th>
                                            <th>Titular</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($lista_vehiculos)): ?>
                                            <tr><td colspan="5" class="empty-msg">Sin vehículos registrados.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($lista_vehiculos as $v): ?>
                                                <tr>
                                                    <td><span class="code-tag"><?= htmlspecialchars($v['patente']) ?></span></td>
                                                    <td><strong><?= htmlspecialchars($v['marca'] . ' ' . $v['modelo']) ?></strong></td>
                                                    <td><?= (int)$v['anio'] ?> · <?= htmlspecialchars($v['color']) ?></td>
                                                    <td><?= htmlspecialchars($v['tipo_vehiculo'] ?? 'Auto') ?> · <?= number_format((int)($v['kilometraje'] ?? 0), 0, ',', '.') ?> km</td>
                                                    <td><?= htmlspecialchars($v['cliente_nombre'] ?? '—') ?> <span class="muted">Doc: <?= htmlspecialchars($v['cliente_doc'] ?? '—') ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                <?php elseif ($seccion === 'garage'): ?>
                    <!-- ==================== TALLER Y DETAIL ==================== -->
                    <section class="card">
                        <div class="card-header">
                            <h2>Órdenes de Trabajo — MOTORIX Garage (<?= count($lista_ordenes) ?>)</h2>
                        </div>
                        <div class="card-body">
                            <form method="GET" action="index.php" class="filter-bar">
                                <input type="hidden" name="seccion" value="garage">
                                <input type="hidden" name="demo" value="<?= $demo_param ?>">
                                <input type="text" name="buscar" class="control search-box" placeholder="N° orden, cliente, patente o problema..." value="<?= htmlspecialchars($buscar) ?>">
                                <select name="estado" class="control" onchange="this.form.submit()">
                                    <option value="Todos" <?= $f_estado === 'Todos' ? 'selected' : '' ?>>Todos los estados</option>
                                    <?php foreach (['Pendiente', 'En diagnóstico', 'En reparación', 'Esperando repuestos', 'Finalizada', 'Entregada'] as $est): ?>
                                        <option value="<?= htmlspecialchars($est) ?>" <?= $f_estado === $est ? 'selected' : '' ?>><?= htmlspecialchars($est) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-primary">Filtrar</button>
                                <a href="index.php?seccion=garage&demo=<?= $demo_param ?>" class="btn btn-secondary">Limpiar</a>
                            </form>

                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>N° Orden / Fecha</th>
                                            <th>Cliente / Vehículo</th>
                                            <th>Problema / Diagnóstico</th>
                                            <th>Estimado / Final</th>
                                            <th>Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($lista_ordenes)): ?>
                                            <tr><td colspan="5" class="empty-msg">No se encontraron órdenes de trabajo.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($lista_ordenes as $ot): ?>
                                                <tr>
                                                    <td>
                                                        <span class="code-tag"><?= htmlspecialchars($ot['numero_orden']) ?></span>
                                                        <span class="muted"><?= fmtFecha($ot['fecha_ingreso'], true) ?></span>
                                                    </td>
                                                    <td>
                                                        <strong><?= htmlspecialchars($ot['nombre_completo'] ?? '—') ?></strong>
                                                        <span class="muted"><?= htmlspecialchars(($ot['patente'] ?? '') . ' · ' . ($ot['marca'] ?? '') . ' ' . ($ot['modelo'] ?? '')) ?></span>
                                                    </td>
                                                    <td>
                                                        <?= htmlspecialchars($ot['problema_informado']) ?>
                                                        <?php if (!empty($ot['repuestos_utilizados'])): ?>
                                                            <span class="muted">Repuestos (texto): <?= htmlspecialchars($ot['repuestos_utilizados']) ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        Est: <?= fmtMoney((float)$ot['costo_estimado']) ?>
                                                        <span class="muted">Fin: <strong><?= fmtMoney((float)$ot['costo_final']) ?></strong></span>
                                                    </td>
                                                    <td><span class="badge <?= in_array($ot['estado'], ['Finalizada', 'Entregada'], true) ? 'b-ok' : 'b-warn' ?>"><?= htmlspecialchars($ot['estado']) ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                    <section class="two-col">
                        <div class="card">
                            <div class="card-header">
                                <h2>Turnos — MOTORIX Garage (<?= count($lista_turnos) ?>)</h2>
                            </div>
                            <div class="card-body">
                                <div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>Fecha</th>
                                                <th>Cliente / Patente</th>
                                                <th>Motivo</th>
                                                <th>Estado</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($lista_turnos)): ?>
                                                <tr><td colspan="4" class="empty-msg">Sin turnos de Garage.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($lista_turnos as $t): ?>
                                                    <tr>
                                                        <td><?= fmtFecha($t['fecha_turno'], true) ?></td>
                                                        <td><strong><?= htmlspecialchars($t['nombre_completo'] ?? '—') ?></strong> <span class="muted"><?= htmlspecialchars($t['patente'] ?? '') ?></span></td>
                                                        <td><?= htmlspecialchars($t['motivo']) ?></td>
                                                        <td><span class="badge <?= $t['estado_turno'] === 'Atendido' ? 'b-ok' : ($t['estado_turno'] === 'Cancelado' ? 'b-out' : 'b-info') ?>"><?= htmlspecialchars($t['estado_turno']) ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h2>Solicitudes — MOTORIX Detail (<?= count($lista_detail) ?>)</h2>
                            </div>
                            <div class="card-body">
                                <div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>Código / Fecha</th>
                                                <th>Cliente / Patente</th>
                                                <th>Servicio</th>
                                                <th>Estado</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($lista_detail)): ?>
                                                <tr><td colspan="4" class="empty-msg">Sin solicitudes de Detail.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($lista_detail as $sd): ?>
                                                    <tr>
                                                        <td>
                                                            <span class="code-tag"><?= htmlspecialchars($sd['numero_solicitud']) ?></span>
                                                            <span class="muted"><?= fmtFecha($sd['fecha_preferida']) ?> · <?= htmlspecialchars($sd['horario_preferido']) ?></span>
                                                        </td>
                                                        <td>
                                                            <strong><?= htmlspecialchars($sd['cliente_reg_nombre'] ?: $sd['nombre_cliente']) ?></strong>
                                                            <?php if (empty($sd['cliente_id'])): ?><span class="badge b-warn" style="margin-left:4px;">Sin vincular</span><?php endif; ?>
                                                            <span class="muted"><?= htmlspecialchars($sd['patente_solicitada']) ?></span>
                                                        </td>
                                                        <td><?= htmlspecialchars($sd['servicio']) ?></td>
                                                        <td><span class="badge <?= in_array($sd['estado'], ['Aceptado', 'Finalizado'], true) ? 'b-ok' : (in_array($sd['estado'], ['Rechazado', 'Cancelado'], true) ? 'b-out' : 'b-warn') ?>"><?= htmlspecialchars($sd['estado']) ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </section>

                <?php elseif ($seccion === 'inventario'): ?>
                    <!-- ==================== INVENTARIO Y MOVIMIENTOS ==================== -->
                    <section class="card">
                        <div class="card-header">
                            <h2>Inventario de Productos — MOTORIX Parts (<?= count($lista_productos) ?>)</h2>
                            <span class="header-meta">Valuación Compra: <?= fmtMoneyInt($kpi['prod_val_compra']) ?> · Venta: <?= fmtMoneyInt($kpi['prod_val_venta']) ?></span>
                        </div>
                        <div class="card-body">
                            <form method="GET" action="index.php" class="filter-bar">
                                <input type="hidden" name="seccion" value="inventario">
                                <input type="hidden" name="demo" value="<?= $demo_param ?>">
                                <input type="text" name="buscar" class="control search-box" placeholder="SKU, nombre, marca o categoría..." value="<?= htmlspecialchars($buscar) ?>">
                                <select name="estado" class="control" onchange="this.form.submit()">
                                    <option value="Todos" <?= $f_estado === 'Todos' ? 'selected' : '' ?>>Todos</option>
                                    <option value="Stock bajo" <?= $f_estado === 'Stock bajo' ? 'selected' : '' ?>>Stock bajo</option>
                                    <option value="Sin stock" <?= $f_estado === 'Sin stock' ? 'selected' : '' ?>>Sin stock</option>
                                    <option value="Activo" <?= $f_estado === 'Activo' ? 'selected' : '' ?>>Activo</option>
                                    <option value="Inactivo" <?= $f_estado === 'Inactivo' ? 'selected' : '' ?>>Inactivo</option>
                                </select>
                                <button type="submit" class="btn btn-primary">Filtrar</button>
                                <a href="index.php?seccion=inventario&demo=<?= $demo_param ?>" class="btn btn-secondary">Limpiar</a>
                            </form>

                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>SKU</th>
                                            <th>Producto / Marca</th>
                                            <th>Categoría</th>
                                            <th>Stock / Mín.</th>
                                            <th>P. Compra / Venta</th>
                                            <th>Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($lista_productos)): ?>
                                            <tr><td colspan="6" class="empty-msg">No se encontraron productos.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($lista_productos as $p):
                                                $st = (int)$p['cantidad_disponible'];
                                                $min = (int)$p['stock_minimo'];
                                                $cls = $st === 0 ? 'b-out' : ($st <= $min ? 'b-warn' : 'b-ok');
                                                $lbl = $st === 0 ? 'Sin stock' : ($st <= $min ? 'Stock bajo' : 'OK');
                                            ?>
                                                <tr>
                                                    <td>
                                                        <span class="code-tag"><?= htmlspecialchars($p['sku']) ?></span>
                                                        <?php if ((int)$p['es_demo'] === 1): ?><span class="demo-pill">DEMO</span><?php endif; ?>
                                                    </td>
                                                    <td><strong><?= htmlspecialchars($p['nombre']) ?></strong> <span class="muted"><?= htmlspecialchars($p['marca']) ?> · <?= htmlspecialchars($p['ubicacion_deposito']) ?></span></td>
                                                    <td><?= htmlspecialchars($p['categoria']) ?></td>
                                                    <td><strong><?= $st ?></strong> / <?= $min ?></td>
                                                    <td><?= fmtMoneyInt((float)$p['precio_compra']) ?> / <strong><?= fmtMoneyInt((float)$p['precio_venta']) ?></strong></td>
                                                    <td><span class="badge <?= $cls ?>"><?= $lbl ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                    <section class="card">
                        <div class="card-header">
                            <h2>Historial de Movimientos de Stock (<?= count($lista_movimientos) ?>)</h2>
                        </div>
                        <div class="card-body">
                            <form method="GET" action="index.php" class="filter-bar">
                                <input type="hidden" name="seccion" value="inventario">
                                <input type="hidden" name="demo" value="<?= $demo_param ?>">
                                <select name="tipo" class="control">
                                    <option value="Todos" <?= $f_tipo === 'Todos' ? 'selected' : '' ?>>Todos los tipos</option>
                                    <?php foreach (['Ingreso de mercadería', 'Egreso manual', 'Ajuste de inventario', 'Salida por venta', 'Consumo interno'] as $tm): ?>
                                        <option value="<?= htmlspecialchars($tm) ?>" <?= $f_tipo === $tm ? 'selected' : '' ?>><?= htmlspecialchars($tm) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="date" name="desde" class="control" value="<?= htmlspecialchars($f_desde) ?>" title="Desde">
                                <input type="date" name="hasta" class="control" value="<?= htmlspecialchars($f_hasta) ?>" title="Hasta">
                                <button type="submit" class="btn btn-primary">Filtrar Movimientos</button>
                            </form>

                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Código / Fecha</th>
                                            <th>Producto</th>
                                            <th>Tipo</th>
                                            <th>Cant.</th>
                                            <th>Ant. → Post.</th>
                                            <th>Referencia / Motivo</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($lista_movimientos)): ?>
                                            <tr><td colspan="6" class="empty-msg">Sin movimientos para el filtro indicado.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($lista_movimientos as $m): ?>
                                                <tr>
                                                    <td>
                                                        <span class="code-tag"><?= htmlspecialchars($m['codigo_movimiento']) ?></span>
                                                        <?php if ((int)$m['es_demo'] === 1): ?><span class="demo-pill">DEMO</span><?php endif; ?>
                                                        <span class="muted"><?= fmtFecha($m['fecha_hora'], true) ?></span>
                                                    </td>
                                                    <td><strong><?= htmlspecialchars($m['sku']) ?></strong> <span class="muted"><?= htmlspecialchars($m['prod_nombre']) ?></span></td>
                                                    <td><span class="badge b-neutral"><?= htmlspecialchars($m['tipo_movimiento']) ?></span></td>
                                                    <td><strong><?= (int)$m['cantidad'] ?></strong></td>
                                                    <td><?= (int)$m['stock_anterior'] ?> → <strong><?= (int)$m['stock_posterior'] ?></strong></td>
                                                    <td>
                                                        <?php if (!empty($m['numero_venta'])): ?><span class="code-tag"><?= htmlspecialchars($m['numero_venta']) ?></span><?php endif; ?>
                                                        <?php if (!empty($m['numero_orden'])): ?><span class="code-tag"><?= htmlspecialchars($m['numero_orden']) ?></span><?php endif; ?>
                                                        <span class="muted"><?= htmlspecialchars($m['motivo'] ?: ($m['referencia_externa'] ?: '—')) ?></span>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                <?php elseif ($seccion === 'ventas'): ?>
                    <!-- ==================== VENTAS Y PEDIDOS ==================== -->
                    <section class="stats-grid">
                        <div class="stat-card success">
                            <div class="stat-label">Ventas de Hoy</div>
                            <div class="stat-value"><?= fmtMoneyInt($kpi['ventas_hoy']) ?></div>
                        </div>
                        <div class="stat-card navy">
                            <div class="stat-label">Ventas del Mes</div>
                            <div class="stat-value"><?= fmtMoneyInt($kpi['ventas_mes']) ?></div>
                        </div>
                        <div class="stat-card blue">
                            <div class="stat-label">Ventas Confirmadas</div>
                            <div class="stat-value"><?= $kpi['ventas_confirmadas'] ?></div>
                            <div class="stat-sub">Canceladas: <?= $kpi['ventas_canceladas'] ?></div>
                        </div>
                        <div class="stat-card warn">
                            <div class="stat-label">Pedidos Pendientes</div>
                            <div class="stat-value"><?= $kpi['pedidos_pendientes'] ?></div>
                            <div class="stat-sub">Convertidos: <?= $kpi['pedidos_convertidos'] ?></div>
                        </div>
                    </section>

                    <section class="card">
                        <div class="card-header">
                            <h2>Historial de Ventas — MOTORIX Parts (<?= count($lista_ventas) ?>)</h2>
                        </div>
                        <div class="card-body">
                            <form method="GET" action="index.php" class="filter-bar">
                                <input type="hidden" name="seccion" value="ventas">
                                <input type="hidden" name="demo" value="<?= $demo_param ?>">
                                <input type="text" name="buscar" class="control search-box" placeholder="N° venta, cliente o documento..." value="<?= htmlspecialchars($buscar) ?>">
                                <select name="estado" class="control" onchange="this.form.submit()">
                                    <option value="Todos" <?= $f_estado === 'Todos' ? 'selected' : '' ?>>Todos los estados</option>
                                    <option value="Confirmada" <?= $f_estado === 'Confirmada' ? 'selected' : '' ?>>Confirmada</option>
                                    <option value="Cancelada" <?= $f_estado === 'Cancelada' ? 'selected' : '' ?>>Cancelada</option>
                                </select>
                                <input type="date" name="desde" class="control" value="<?= htmlspecialchars($f_desde) ?>" title="Desde">
                                <input type="date" name="hasta" class="control" value="<?= htmlspecialchars($f_hasta) ?>" title="Hasta">
                                <button type="submit" class="btn btn-primary">Filtrar</button>
                                <a href="index.php?seccion=ventas&demo=<?= $demo_param ?>" class="btn btn-secondary">Limpiar</a>
                            </form>

                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>N° Venta / Fecha</th>
                                            <th>Cliente</th>
                                            <th>Pago / Ítems</th>
                                            <th>Descuento / Total</th>
                                            <th>Stock</th>
                                            <th>Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($lista_ventas)): ?>
                                            <tr><td colspan="6" class="empty-msg">No se encontraron ventas.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($lista_ventas as $v): ?>
                                                <tr>
                                                    <td>
                                                        <span class="code-tag"><?= htmlspecialchars($v['numero_venta']) ?></span>
                                                        <?php if ((int)$v['es_demo'] === 1): ?><span class="demo-pill">DEMO</span><?php endif; ?>
                                                        <span class="muted"><?= fmtFecha($v['fecha_hora'], true) ?></span>
                                                    </td>
                                                    <td><strong><?= htmlspecialchars($v['cliente_nombre']) ?></strong> <span class="muted">Doc: <?= htmlspecialchars($v['cliente_doc']) ?></span></td>
                                                    <td><?= htmlspecialchars($v['metodo_pago']) ?> <span class="muted"><?= (int)$v['cant_items'] ?> ítem(s)</span></td>
                                                    <td><span class="muted">Desc: <?= fmtMoney((float)$v['descuento']) ?></span><strong><?= fmtMoney((float)$v['total']) ?></strong></td>
                                                    <td>
                                                        <?php if ((int)$v['stock_restituido'] === 1): ?>
                                                            <span class="badge b-info">Restituido</span>
                                                        <?php elseif ((int)$v['stock_descontado'] === 1): ?>
                                                            <span class="badge b-ok">Descontado</span>
                                                        <?php else: ?>
                                                            <span class="badge b-neutral">No desc.</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><span class="badge <?= $v['estado'] === 'Confirmada' ? 'b-ok' : 'b-out' ?>"><?= htmlspecialchars($v['estado']) ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                    <section class="card">
                        <div class="card-header">
                            <h2>Pedidos Registrados — MOTORIX Parts (<?= count($lista_pedidos) ?>)</h2>
                        </div>
                        <div class="card-body">
                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>N° Pedido / Fecha</th>
                                            <th>Cliente</th>
                                            <th>Ítems / Total</th>
                                            <th>Venta Asociada</th>
                                            <th>Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($lista_pedidos)): ?>
                                            <tr><td colspan="5" class="empty-msg">Sin pedidos registrados.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($lista_pedidos as $pp): ?>
                                                <tr>
                                                    <td>
                                                        <span class="code-tag"><?= htmlspecialchars($pp['numero_pedido']) ?></span>
                                                        <?php if ((int)$pp['es_demo'] === 1): ?><span class="demo-pill">DEMO</span><?php endif; ?>
                                                        <span class="muted"><?= fmtFecha($pp['fecha_pedido'], true) ?></span>
                                                    </td>
                                                    <td><?= htmlspecialchars($pp['cliente_nombre']) ?></td>
                                                    <td><strong><?= fmtMoney((float)$pp['total']) ?></strong> <span class="muted"><?= (int)$pp['cant_items'] ?> ítem(s)</span></td>
                                                    <td><?= !empty($pp['numero_venta']) ? '<span class="code-tag">' . htmlspecialchars($pp['numero_venta']) . '</span>' : '<span class="muted">Sin convertir</span>' ?></td>
                                                    <td><span class="badge <?= $pp['estado'] === 'Entregado' ? 'b-ok' : ($pp['estado'] === 'Cancelado' ? 'b-out' : 'b-warn') ?>"><?= htmlspecialchars($pp['estado']) ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                <?php elseif ($seccion === 'control'): ?>
                    <!-- ==================== CONTROL Y AUDITORÍA ==================== -->
                    <section class="card">
                        <div class="card-header">
                            <h2>Estado de Tablas en la Base Compartida <code>motorix</code></h2>
                        </div>
                        <div class="card-body">
                            <div class="chip-list">
                                <?php foreach ($estado_tablas as $nombreTabla => $existe): ?>
                                    <span class="badge <?= $existe ? 'b-ok' : 'b-out' ?>">
                                        <?= htmlspecialchars($nombreTabla) ?>: <?= $existe ? 'OK' : 'Faltante' ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </section>

                    <section class="two-col">
                        <div class="card">
                            <div class="card-header">
                                <h2>Solicitudes Detail sin Cliente Vinculado (<?= count($control_detail_sin_cliente) ?>)</h2>
                            </div>
                            <div class="card-body">
                                <?php if (empty($control_detail_sin_cliente)): ?>
                                    <p class="empty-msg">Todas las solicitudes tienen cliente vinculado.</p>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th>Solicitud</th>
                                                    <th>Documento / Nombre</th>
                                                    <th>Patente</th>
                                                    <th>Estado</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($control_detail_sin_cliente as $sc): ?>
                                                    <tr>
                                                        <td><span class="code-tag"><?= htmlspecialchars($sc['numero_solicitud']) ?></span></td>
                                                        <td><?= htmlspecialchars($sc['documento_cliente']) ?> · <?= htmlspecialchars($sc['nombre_cliente']) ?></td>
                                                        <td><?= htmlspecialchars($sc['patente_solicitada']) ?></td>
                                                        <td><span class="badge b-warn"><?= htmlspecialchars($sc['estado']) ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h2>Ventas Canceladas sin Restitución de Stock (<?= count($control_ventas_sin_restituir) ?>)</h2>
                            </div>
                            <div class="card-body">
                                <?php if (empty($control_ventas_sin_restituir)): ?>
                                    <p class="empty-msg">No se detectaron ventas canceladas pendientes de restitución.</p>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th>N° Venta</th>
                                                    <th>Fecha</th>
                                                    <th>Total</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($control_ventas_sin_restituir as $vr): ?>
                                                    <tr>
                                                        <td><span class="code-tag"><?= htmlspecialchars($vr['numero_venta']) ?></span></td>
                                                        <td><?= fmtFecha($vr['fecha_hora'], true) ?></td>
                                                        <td><?= fmtMoney((float)$vr['total']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>

                    <section class="two-col">
                        <div class="card">
                            <div class="card-header">
                                <h2>Productos en Stock Crítico o Cero (<?= count($control_productos_criticos) ?>)</h2>
                            </div>
                            <div class="card-body">
                                <?php if (empty($control_productos_criticos)): ?>
                                    <p class="empty-msg">Todos los productos están por encima del mínimo.</p>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th>SKU</th>
                                                    <th>Producto</th>
                                                    <th>Stock / Mín.</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($control_productos_criticos as $pc): ?>
                                                    <tr>
                                                        <td><span class="code-tag"><?= htmlspecialchars($pc['sku']) ?></span></td>
                                                        <td><?= htmlspecialchars($pc['nombre']) ?></td>
                                                        <td><span class="badge <?= (int)$pc['cantidad_disponible'] === 0 ? 'b-out' : 'b-warn' ?>"><?= (int)$pc['cantidad_disponible'] ?> / <?= (int)$pc['stock_minimo'] ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h2>Pedidos Abiertos sin Venta Asociada (<?= count($control_pedidos_sin_venta) ?>)</h2>
                            </div>
                            <div class="card-body">
                                <?php if (empty($control_pedidos_sin_venta)): ?>
                                    <p class="empty-msg">No hay pedidos abiertos sin venta.</p>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th>N° Pedido</th>
                                                    <th>Cliente</th>
                                                    <th>Total / Estado</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($control_pedidos_sin_venta as $pv): ?>
                                                    <tr>
                                                        <td><span class="code-tag"><?= htmlspecialchars($pv['numero_pedido']) ?></span></td>
                                                        <td><?= htmlspecialchars($pv['cliente_nombre']) ?></td>
                                                        <td><?= fmtMoneyInt((float)$pv['total']) ?> · <span class="badge b-warn"><?= htmlspecialchars($pv['estado']) ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>
            </main>
        </div>
    </div>
<?php endif; ?>

</body>
</html>
