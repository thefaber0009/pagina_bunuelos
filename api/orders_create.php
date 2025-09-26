<?php
require_once '../config/config.php';
require_once '../includes/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
    exit;
}

$customerName = trim($input['customerName'] ?? '');
$orderType = $input['orderType'] ?? '';
$items = $input['items'] ?? [];

if (empty($customerName) || empty($orderType) || empty($items)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing required fields']);
    exit;
}

try {
    $db = getDB();
    $pdo = $db->getConnection();
    $pdo->beginTransaction();
    
    // Get menu items
    $stmt = $pdo->prepare("SELECT id, nombre as name, precio as price, categoria as category FROM productos WHERE activo = 1");
    $stmt->execute();
    $menuItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $menuMap = [];
    foreach ($menuItems as $item) {
        $menuMap[$item['id']] = $item;
    }
    
    $total = 0;
    $validatedItems = [];
    $hasTradicionales = false;
    $hasEspeciales = false;
    
    foreach ($items as $item) {
        $itemId = $item['id'] ?? '';
        $quantity = (int)($item['quantity'] ?? 0);
        
        if (!isset($menuMap[$itemId]) || $quantity <= 0) {
            throw new Exception("Invalid item: $itemId");
        }
        
        $menuItem = $menuMap[$itemId];
        $subtotal = $menuItem['price'] * $quantity;
        $total += $subtotal;
        
        if ($menuItem['category'] === 'tradicional') {
            $hasTradicionales = true;
        } elseif ($menuItem['category'] === 'especial') {
            $hasEspeciales = true;
        }
        
        $validatedItems[] = [
            'name' => $menuItem['name'],
            'unit_price' => $menuItem['price'],
            'quantity' => $quantity,
            'subtotal' => $subtotal
        ];
    }
    
    // Determine queue type
    if ($hasTradicionales && $hasEspeciales) {
        $queueType = 'mixtos';
        $turnPrefix = 'M';
    } elseif ($hasEspeciales) {
        $queueType = 'especiales';
        $turnPrefix = 'E';
    } else {
        $queueType = 'tradicionales';
        $turnPrefix = 'T';
    }
    
    // Generate turn number
    $today = date('Y-m-d');
    $stmt = $pdo->prepare("SELECT COUNT(*) + 1 FROM orders WHERE queue_type = ? AND DATE(created_at) = ?");
    $stmt->execute([$queueType, $today]);
    $turnNumber = $stmt->fetchColumn();
    $turnDisplay = $turnPrefix . '/' . $turnNumber;
    
    // Generate order code
    do {
        $orderCode = 'PED' . date('His') . rand(10, 99);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE order_code = ?");
        $stmt->execute([$orderCode]);
    } while ($stmt->fetchColumn() > 0);
    
    // Handle receipt file if exists
    $receiptPath = null;
    if ($orderType === 'delivery' && isset($input['deliveryData']['receiptFile']['data'])) {
        $uploadDir = '../uploads/receipts/';
        if (!file_exists($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        $fileData = $input['deliveryData']['receiptFile'];
        $extension = $fileData['type'] === 'application/pdf' ? 'pdf' : 'jpg';
        $filename = 'receipt_' . $orderCode . '_' . time() . '.' . $extension;
        
        $decodedData = base64_decode($fileData['data']);
        if (file_put_contents($uploadDir . $filename, $decodedData)) {
            $receiptPath = 'uploads/receipts/' . $filename;
        }
    }
    
    // Create order
    $stmt = $pdo->prepare("
        INSERT INTO orders (order_code, customer_name, order_type, queue_type, total, status, created_at) 
        VALUES (?, ?, ?, ?, ?, 'pending', NOW())
    ");
    $stmt->execute([$orderCode, $customerName, $orderType, $queueType, $total]);
    $orderId = $pdo->lastInsertId();
    
    // Create order items
    $stmt = $pdo->prepare("INSERT INTO order_items (order_id, name, unit_price, quantity, subtotal) VALUES (?, ?, ?, ?, ?)");
    foreach ($validatedItems as $item) {
        $stmt->execute([$orderId, $item['name'], $item['unit_price'], $item['quantity'], $item['subtotal']]);
    }
    
    // Create delivery if needed
    if ($orderType === 'delivery' && !empty($input['deliveryData'])) {
        $delivery = $input['deliveryData'];
        $stmt = $pdo->prepare("
            INSERT INTO deliveries (order_id, phone, receiver_name, address, neighborhood, delivery_references, payment_method, receipt_path) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $orderId,
            $delivery['phone'] ?? '',
            $delivery['fullName'] ?? $customerName,
            $delivery['address'] ?? '',
            $delivery['neighborhood'] ?? '',
            $delivery['references'] ?? null,
            $delivery['paymentMethod'] ?? 'cash',
            $receiptPath
        ]);
    }
    
    $pdo->commit();
    
    echo json_encode([
        'success' => true,
        'data' => [
            'order_id' => $orderId,
            'order_code' => $orderCode,
            'total' => $total,
            'queue_type' => $queueType,
            'turn_number' => $turnNumber,
            'turn_display' => $turnDisplay,
            'receipt_file_path' => $receiptPath
        ]
    ]);
    
} catch (Exception $e) {
    if (isset($pdo)) $pdo->rollback();
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>