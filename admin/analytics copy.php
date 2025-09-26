<?php
require_once '../config/config.php';
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/helpers.php';

Auth::requireAdmin();

// Obtener fechas del filtro
$dateFrom = isset($_GET['from']) ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
$dateTo = isset($_GET['to']) ? $_GET['to'] : date('Y-m-d');

$db = getDB();

// ESTADÍSTICAS GENERALES
// 1. Ingresos totales en el período
$revenueStmt = $db->prepare("
    SELECT 
        COALESCE(SUM(total), 0) as total_revenue,
        COUNT(*) as total_orders,
        COALESCE(AVG(total), 0) as avg_ticket
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
");
$revenueStmt->execute([$dateFrom, $dateTo]);
$revenueData = $revenueStmt->fetch();

// 2. Clientes únicos
$customersStmt = $db->prepare("
    SELECT COUNT(DISTINCT customer_name) as unique_customers
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
");
$customersStmt->execute([$dateFrom, $dateTo]);
$customersData = $customersStmt->fetch();

// 3. Distribución por tipo de pedido
$typeStmt = $db->prepare("
    SELECT 
        order_type,
        COUNT(*) as count,
        ROUND((COUNT(*) * 100.0 / (SELECT COUNT(*) FROM orders WHERE DATE(created_at) BETWEEN ? AND ?)), 1) as percentage
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY order_type
");
$typeStmt->execute([$dateFrom, $dateTo, $dateFrom, $dateTo]);
$orderTypes = $typeStmt->fetchAll();

// 4. Tiempo promedio de preparación (simulado basado en estado)
$avgTimeStmt = $db->prepare("
    SELECT 
        CASE 
            WHEN queue_type = 'tradicionales' THEN 12
            WHEN queue_type = 'especiales' THEN 18
            WHEN queue_type = 'mixtos' THEN 22
            ELSE 15
        END as prep_time,
        COUNT(*) as orders_count
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY queue_type
");
$avgTimeStmt->execute([$dateFrom, $dateTo]);
$timeData = $avgTimeStmt->fetchAll();

$totalTime = 0;
$totalOrders = 0;
foreach ($timeData as $time) {
    $totalTime += $time['prep_time'] * $time['orders_count'];
    $totalOrders += $time['orders_count'];
}
$avgPrepTime = $totalOrders > 0 ? round($totalTime / $totalOrders) : 0;

// 5. Productos más vendidos
$productsStmt = $db->prepare("
    SELECT 
        oi.name as product_name,
        SUM(oi.quantity) as total_units,
        SUM(oi.subtotal) as total_revenue,
        COUNT(DISTINCT oi.order_id) as order_count
    FROM order_items oi
    INNER JOIN orders o ON oi.order_id = o.id
    WHERE DATE(o.created_at) BETWEEN ? AND ?
    GROUP BY oi.name
    ORDER BY total_revenue DESC
    LIMIT 10
");
$productsStmt->execute([$dateFrom, $dateTo]);
$topProducts = $productsStmt->fetchAll();

// 6. Ventas por día
$dailySalesStmt = $db->prepare("
    SELECT 
        DATE(created_at) as sale_date,
        COUNT(*) as orders_count,
        SUM(total) as daily_revenue
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY DATE(created_at)
    ORDER BY DATE(created_at)
");
$dailySalesStmt->execute([$dateFrom, $dateTo]);
$dailySales = $dailySalesStmt->fetchAll();

// 7. Ventas por hora
$hourlySalesStmt = $db->prepare("
    SELECT 
        HOUR(created_at) as hour,
        COUNT(*) as orders_count,
        SUM(total) as hourly_revenue
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY HOUR(created_at)
    ORDER BY HOUR(created_at)
");
$hourlySalesStmt->execute([$dateFrom, $dateTo]);
$hourlySales = $hourlySalesStmt->fetchAll();

// Crear array de 24 horas con datos
$hourlyData = array_fill(8, 13, 0); // 8 AM a 8 PM
foreach ($hourlySales as $hour) {
    if ($hour['hour'] >= 8 && $hour['hour'] <= 20) {
        $hourlyData[$hour['hour']] = $hour['orders_count'];
    }
}

// 8. Análisis por cola
$queueStmt = $db->prepare("
    SELECT 
        queue_type,
        COUNT(*) as orders_count,
        CASE 
            WHEN queue_type = 'tradicionales' THEN 12
            WHEN queue_type = 'especiales' THEN 18
            WHEN queue_type = 'mixtos' THEN 22
            ELSE 15
        END as avg_time
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY queue_type
    ORDER BY orders_count DESC
");
$queueStmt->execute([$dateFrom, $dateTo]);
$queueData = $queueStmt->fetchAll();

// 9. Estados de pedidos
$statusStmt = $db->prepare("
    SELECT 
        status,
        COUNT(*) as count
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY status
");
$statusStmt->execute([$dateFrom, $dateTo]);
$statusData = $statusStmt->fetchAll();

// 10. Comparación con período anterior (mismo número de días)
$daysDiff = (strtotime($dateTo) - strtotime($dateFrom)) / (60 * 60 * 24) + 1;
$prevDateFrom = date('Y-m-d', strtotime($dateFrom . " - $daysDiff days"));
$prevDateTo = date('Y-m-d', strtotime($dateTo . " - $daysDiff days"));

$prevRevenueStmt = $db->prepare("
    SELECT 
        COALESCE(SUM(total), 0) as total_revenue,
        COUNT(*) as total_orders
    FROM orders 
    WHERE DATE(created_at) BETWEEN ? AND ?
");
$prevRevenueStmt->execute([$prevDateFrom, $prevDateTo]);
$prevRevenueData = $prevRevenueStmt->fetch();

// Calcular cambios porcentuales
$revenueChange = $prevRevenueData['total_revenue'] > 0 ? 
    round((($revenueData['total_revenue'] - $prevRevenueData['total_revenue']) / $prevRevenueData['total_revenue']) * 100, 1) : 0;
$ordersChange = $prevRevenueData['total_orders'] > 0 ? 
    round((($revenueData['total_orders'] - $prevRevenueData['total_orders']) / $prevRevenueData['total_orders']) * 100, 1) : 0;

// Calcular porcentaje de domicilios
$deliveryPercentage = 0;
foreach ($orderTypes as $type) {
    if ($type['order_type'] === 'delivery') {
        $deliveryPercentage = $type['percentage'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analíticas - El Rey de los Buñuelos</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            color: #333;
        }

        .header {
            background: linear-gradient(135deg, #8B4513, #D2691E);
            color: white;
            padding: 20px;
            box-shadow: 0 4px 8px rgba(0,0,0,0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .header h1 {
            font-size: 1.8rem;
            font-weight: bold;
        }

        .nav-buttons {
            display: flex;
            gap: 15px;
        }

        .nav-btn {
            background: rgba(255,255,255,0.2);
            border: 2px solid rgba(255,255,255,0.3);
            color: white;
            padding: 8px 16px;
            border-radius: 20px;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            font-size: 0.9rem;
        }

        .nav-btn:hover {
            background: rgba(255,255,255,0.3);
        }

        .analytics-container {
            max-width: 1400px;
            margin: 0 auto;
            padding: 30px 20px;
        }

        .date-selector {
            background: white;
            padding: 20px;
            border-radius: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
            margin-bottom: 30px;
            display: flex;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }

        .date-group {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .date-label {
            font-weight: 500;
            color: #666;
            font-size: 0.9rem;
        }

        .date-input {
            padding: 10px 15px;
            border: 2px solid #ddd;
            border-radius: 10px;
            font-size: 1rem;
            transition: border-color 0.3s ease;
        }

        .date-input:focus {
            outline: none;
            border-color: #ff6b35;
        }

        .update-btn {
            background: linear-gradient(135deg, #ff6b35, #f7931e);
            color: white;
            border: none;
            padding: 12px 24px;
            border-radius: 10px;
            cursor: pointer;
            font-weight: 500;
            transition: all 0.3s ease;
            margin-top: 20px;
        }

        .update-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(255, 107, 53, 0.3);
        }

        .stats-overview {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 8px 25px rgba(0,0,0,0.1);
            text-align: center;
            position: relative;
            overflow: hidden;
            transition: transform 0.3s ease;
        }

        .stat-card:hover {
            transform: translateY(-5px);
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(135deg, #ff6b35, #f7931e);
        }

        .stat-icon {
            font-size: 2.5rem;
            margin-bottom: 15px;
            opacity: 0.8;
        }

        .stat-value {
            font-size: 2.2rem;
            font-weight: bold;
            margin-bottom: 10px;
            color: #333;
        }

        .stat-label {
            color: #666;
            font-size: 1rem;
            margin-bottom: 5px;
        }

        .stat-change {
            font-size: 0.85rem;
            padding: 4px 8px;
            border-radius: 12px;
            font-weight: 500;
        }

        .stat-change.positive {
            background: #d4edda;
            color: #155724;
        }

        .stat-change.negative {
            background: #f8d7da;
            color: #721c24;
        }

        .charts-section {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 20px;
            margin-bottom: 30px;
        }

        .chart-card {
            background: white;
            padding: 25px;
            border-radius: 15px;
            box-shadow: 0 8px 25px rgba(0,0,0,0.1);
            position: relative;
        }

        .chart-title {
            font-size: 1.3rem;
            font-weight: bold;
            color: #333;
            margin-bottom: 20px;
            padding-bottom: 10px;
            border-bottom: 2px solid #f0f0f0;
        }

        .products-section {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 30px;
        }

        .products-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }

        .products-table th,
        .products-table td {
            padding: 12px 15px;
            text-align: left;
            border-bottom: 1px solid #eee;
        }

        .products-table th {
            background: #f8f9fa;
            font-weight: 600;
            color: #555;
            font-size: 0.9rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .products-table tr:hover {
            background: #f8f9fa;
        }

        .product-name {
            font-weight: 500;
            color: #333;
        }

        .product-sales {
            color: #28a745;
            font-weight: 600;
        }

        .product-units {
            color: #666;
            font-size: 0.9rem;
        }

        .detailed-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
        }

        .hourly-chart {
            height: 200px;
            background: #f8f9fa;
            border-radius: 10px;
            display: flex;
            align-items: end;
            padding: 20px;
            gap: 5px;
        }

        .hour-bar {
            flex: 1;
            background: linear-gradient(to top, #ff6b35, #f7931e);
            border-radius: 3px 3px 0 0;
            position: relative;
            transition: all 0.3s ease;
            cursor: pointer;
            min-height: 10px;
        }

        .hour-bar:hover {
            opacity: 0.8;
            transform: translateY(-2px);
        }

        .hour-bar::after {
            content: attr(data-hour);
            position: absolute;
            bottom: -25px;
            left: 50%;
            transform: translateX(-50%);
            font-size: 0.7rem;
            color: #666;
        }

        .type-distribution {
            display: flex;
            flex-direction: column;
            gap: 15px;
            margin-top: 20px;
        }

        .type-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 15px;
            background: #f8f9fa;
            border-radius: 10px;
        }

        .type-label {
            font-weight: 500;
        }

        .type-percentage {
            font-size: 1.2rem;
            font-weight: bold;
            color: #ff6b35;
        }

        @media (max-width: 768px) {
            .charts-section {
                grid-template-columns: 1fr;
            }
            
            .products-section {
                grid-template-columns: 1fr;
            }
            
            .date-selector {
                flex-direction: column;
                align-items: stretch;
            }
            
            .stats-overview {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>📊 Analíticas - El Rey de los Buñuelos</h1>
        <div class="nav-buttons">
            <a href="dashboard.php" class="nav-btn">📋 Volver al Dashboard</a>
            <a href="../api/logout.php" class="nav-btn">Cerrar Sesión</a>
        </div>
    </div>

    <div class="analytics-container">
        <!-- Selector de Fechas -->
        <div class="date-selector">
            <div class="date-group">
                <label class="date-label">Desde:</label>
                <input type="date" id="dateFrom" class="date-input" value="<?= $dateFrom ?>">
            </div>
            <div class="date-group">
                <label class="date-label">Hasta:</label>
                <input type="date" id="dateTo" class="date-input" value="<?= $dateTo ?>">
            </div>
            <button class="update-btn" onclick="updateAnalytics()">🔄 Actualizar</button>
        </div>

        <!-- Estadísticas Generales -->
        <div class="stats-overview">
            <div class="stat-card">
                <div class="stat-icon">💰</div>
                <div class="stat-value"><?= formatCurrency($revenueData['total_revenue']) ?></div>
                <div class="stat-label">Ingresos Totales</div>
                <div class="stat-change <?= $revenueChange >= 0 ? 'positive' : 'negative' ?>">
                    <?= $revenueChange >= 0 ? '+' : '' ?><?= $revenueChange ?>% vs período anterior
                </div>
            </div>
            
            <div class="stat-card">
                <div class="stat-icon">🛒</div>
                <div class="stat-value"><?= number_format($revenueData['total_orders']) ?></div>
                <div class="stat-label">Pedidos Totales</div>
                <div class="stat-change <?= $ordersChange >= 0 ? 'positive' : 'negative' ?>">
                    <?= $ordersChange >= 0 ? '+' : '' ?><?= $ordersChange ?>% vs período anterior
                </div>
            </div>
            
            <div class="stat-card">
                <div class="stat-icon">📊</div>
                <div class="stat-value"><?= formatCurrency($revenueData['avg_ticket']) ?></div>
                <div class="stat-label">Ticket Promedio</div>
                <div class="stat-change positive">Promedio del período</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-icon">👥</div>
                <div class="stat-value"><?= number_format($customersData['unique_customers']) ?></div>
                <div class="stat-label">Clientes Únicos</div>
                <div class="stat-change positive">En el período seleccionado</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-icon">🚚</div>
                <div class="stat-value"><?= $deliveryPercentage ?>%</div>
                <div class="stat-label">% Domicilios</div>
                <div class="stat-change positive">Del total de pedidos</div>
            </div>
            
            <div class="stat-card">
                <div class="stat-icon">⏱️</div>
                <div class="stat-value"><?= $avgPrepTime ?> min</div>
                <div class="stat-label">Tiempo Promedio</div>
                <div class="stat-change positive">Preparación estimada</div>
            </div>
        </div>

        <!-- Gráficos Principales -->
        <div class="charts-section">
            <div class="chart-card">
                <h3 class="chart-title">📈 Ventas por Día</h3>
                <div style="height: 300px; overflow-y: auto;">
                    <table class="products-table">
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th>Pedidos</th>
                                <th>Ingresos</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dailySales as $day): ?>
                            <tr>
                                <td class="product-name"><?= date('d/m/Y', strtotime($day['sale_date'])) ?></td>
                                <td class="product-units"><?= $day['orders_count'] ?></td>
                                <td class="product-sales"><?= formatCurrency($day['daily_revenue']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            
            <div class="chart-card">
                <h3 class="chart-title">🎯 Tipos de Pedido</h3>
                <div class="type-distribution">
                    <?php foreach ($orderTypes as $type): ?>
                        <div class="type-item">
                            <span class="type-label">
                                <?= $type['order_type'] === 'delivery' ? '🚚 Domicilio' : '🏪 En Local' ?>
                            </span>
                            <span class="type-percentage"><?= $type['percentage'] ?>%</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Análisis de Productos -->
        <div class="products-section">
            <div class="chart-card">
                <h3 class="chart-title">🧄 Productos Más Vendidos</h3>
                <table class="products-table">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th>Unidades</th>
                            <th>Ingresos</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($topProducts as $product): ?>
                        <tr>
                            <td class="product-name"><?= e($product['product_name']) ?></td>
                            <td class="product-units"><?= number_format($product['total_units']) ?> und</td>
                            <td class="product-sales"><?= formatCurrency($product['total_revenue']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <div class="chart-card">
                <h3 class="chart-title">🕐 Ventas por Hora</h3>
                <div class="hourly-chart">
                    <?php 
                    $maxHourly = max($hourlyData);
                    for ($hour = 8; $hour <= 20; $hour++): 
                        $count = isset($hourlyData[$hour]) ? $hourlyData[$hour] : 0;
                        $height = $maxHourly > 0 ? ($count / $maxHourly) * 100 : 0;
                    ?>
                        <div class="hour-bar" 
                             style="height: <?= max(10, $height) ?>%" 
                             data-hour="<?= $hour ?>h"
                             title="<?= $hour ?>:00 - <?= $count ?> pedidos">
                        </div>
                    <?php endfor; ?>
                </div>
            </div>
        </div>

        <!-- Estadísticas Detalladas -->
        <div class="detailed-stats">
            <div class="chart-card">
                <h3 class="chart-title">📍 Análisis por Cola</h3>
                <table class="products-table">
                    <thead>
                        <tr>
                            <th>Cola</th>
                            <th>Pedidos</th>
                            <th>Tiempo Prom.</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($queueData as $queue): ?>
                        <tr>
                            <td class="product-name">
                                <?php
                                $queueIcons = [
                                    'tradicionales' => '🧄 Tradicionales',
                                    'especiales' => '⭐ Especiales',
                                    'mixtos' => '🔄 Mixtos'
                                ];
                                echo $queueIcons[$queue['queue_type']] ?? ucfirst($queue['queue_type']);
                                ?>
                            </td>
                            <td class="product-units"><?= number_format($queue['orders_count']) ?></td>
                            <td class="product-sales"><?= $queue['avg_time'] ?> min</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <div class="chart-card">
                <h3 class="chart-title">📊 Estados de Pedidos</h3>
                <?php foreach ($statusData as $status): ?>
                    <div class="type-item">
                        <span class="type-label">
                            <?php
                            $statusLabels = [
                                'pending' => '⏳ Pendientes',
                                'preparing' => '🔥 En Preparación',
                                'ready' => '✅ Listos',
                                'delivered' => '📦 Entregados'
                            ];
                            echo $statusLabels[$status['status']] ?? ucfirst($status['status']);
                            ?>
                        </span>
                        <span class="type-percentage"><?= number_format($status['count']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <script>
        function updateAnalytics() {
            const dateFrom = document.getElementById('dateFrom').value;
            const dateTo = document.getElementById('dateTo').value;
            
            if (!dateFrom || !dateTo) {
                alert('Por favor selecciona ambas fechas');
                return;
            }
            
            if (new Date(dateFrom) > new Date(dateTo)) {
                alert('La fecha "Desde" no puede ser mayor que la fecha "Hasta"');
                return;
            }
            
            // Redirigir con los nuevos parámetros
            window.location.href = `analytics.php?from=${dateFrom}&to=${dateTo}`;
        }
    </script>
</body>
</html>