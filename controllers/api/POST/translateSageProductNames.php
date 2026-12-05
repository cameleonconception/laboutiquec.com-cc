<?php

require_once('classes/API/Products.php');

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'error' => 'Méthode non autorisée.']);
    exit;
}

$requestBody = file_get_contents('php://input');
$requestData = is_string($requestBody) ? json_decode($requestBody, true) : null;
$names = is_array($requestData) ? ($requestData['names'] ?? null) : null;

if (!is_array($names)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'La liste de noms à traduire est invalide.']);
    exit;
}

try {
    $products = new Products();
    $translations = $products->translateSageProductNames($names);
    $response = json_encode(
        ['success' => true, 'translations' => $translations],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    if ($response === false) {
        error_log('Impossible d’encoder les noms de produits traduits : ' . json_last_error_msg());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Impossible de préparer les noms traduits.']);
        exit;
    }

    echo $response;
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(502);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
