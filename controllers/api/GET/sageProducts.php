<?php
//var_dump($_SERVER['QUERY_STRING'], $_SERVER['REQUEST_URI'], $_GET);
require_once('classes/API/Products.php');

$page = isset($_GET['page']) ? intval($_GET['page']) : 1;
$query = isset($_GET['query']) ? trim($_GET['query']) : '';

$categories = (isset($_GET['categories']) && $_GET['categories'] !== '') 
    ? array_filter(array_map('trim', explode(',', $_GET['categories']))) 
    : [];

$themes = (isset($_GET['themes']) && $_GET['themes'] !== '') 
    ? array_filter(array_map('trim', explode(',', $_GET['themes']))) 
    : [];

$colors = (isset($_GET['colors']) && $_GET['colors'] !== '') 
    ? array_filter(array_map('trim', explode(',', $_GET['colors']))) 
    : [];

$searchFilters = [];
if (isset($_GET['searchFilters']) && $_GET['searchFilters'] !== '') {
    $decodedFilters = json_decode($_GET['searchFilters'], true);
    if (!is_array($decodedFilters)) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Les filtres SAGE doivent être un objet JSON valide.']);
        exit;
    }
    $searchFilters = $decodedFilters;
}
$catalogId = isset($_GET['catalogId']) ? trim((string)$_GET['catalogId']) : null;
$logUsage = !isset($_GET['recommendations']) || $_GET['recommendations'] !== '1';

$product = new Products;
try {
    $product->getSageProducts($page, $query, $categories, $themes, $colors, $searchFilters, $catalogId, $logUsage);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (UnexpectedValueException $e) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(502);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}