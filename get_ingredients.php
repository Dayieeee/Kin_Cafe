<?php
session_start();
header('Content-Type: application/json');

require 'includes/db.php';
require_once 'includes/functions.php';

try {
    if (!isset($_SESSION['admin'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Authentication is required.']);
        exit;
    }

    if (!hasPermission($pdo, 'menu.manage') && !hasPermission($pdo, 'inventory.manage') && !hasPermission($pdo, 'inventory.view') && !hasPermission($pdo, 'pos.access')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You do not have permission to view ingredients.']);
        exit;
    }

    $stmt = $pdo->query('SELECT id, name, unit, stock_quantity, unit_cost, manufacturing_date, expiration_date FROM ingredients WHERE deleted_at IS NULL ORDER BY name ASC');
    $ingredients = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $lastSynced = (string) getSetting($pdo, 'inventory_last_synced_at', '');

    echo json_encode([
        'success' => true,
        'ingredients' => $ingredients,
        'count' => count($ingredients),
        'last_synced_at' => $lastSynced,
        'timestamp' => time(),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to load ingredients: ' . $e->getMessage()]);
}
