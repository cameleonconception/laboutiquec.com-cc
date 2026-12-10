<?php

require_once('classes/API/ProductCatalogs.php');

header('Content-Type: application/json; charset=utf-8');

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        throw new InvalidArgumentException('Requête JSON invalide.');
    }

    $catalogs = new ProductCatalogs();
    if (($input['action'] ?? '') === 'create') {
        $catalog = $catalogs->createCatalog(
            (string)($input['name'] ?? ''),
            !empty($input['adminOnly'])
        );
        echo json_encode(['success' => true, 'catalog' => $catalog]);
        exit;
    }

    if (($input['action'] ?? '') === 'update') {
        if (!isset($input['id'], $input['name'], $input['adminOnly'], $input['hiddenFromPublic'])
            || filter_var($input['id'], FILTER_VALIDATE_INT) === false
            || !is_string($input['name']) || !is_bool($input['adminOnly'])
            || !is_bool($input['hiddenFromPublic'])) {
            throw new InvalidArgumentException('Données du catalogue invalides.');
        }
        $catalog = $catalogs->updateCatalog(
            (int)$input['id'],
            $input['name'],
            $input['adminOnly'],
            $input['hiddenFromPublic']
        );
        echo json_encode(['success' => true, 'catalog' => $catalog]);
        exit;
    }

    if (($input['action'] ?? '') === 'assign') {
        if (!isset($input['catalogIds']) || !is_array($input['catalogIds'])) {
            throw new InvalidArgumentException('La liste des catalogues est invalide.');
        }
        $newCatalogs = $input['newCatalogs'] ?? [];
        if (!is_array($newCatalogs)) {
            throw new InvalidArgumentException('La liste des nouveaux catalogues est invalide.');
        }
        $created = $catalogs->replaceItemCatalogsWithNew(
            (string)($input['itemType'] ?? ''),
            $input['itemId'] ?? '',
            $input['catalogIds'],
            $newCatalogs
        );
        echo json_encode(['success' => true, 'createdCatalogs' => $created]);
        exit;
    }

    throw new InvalidArgumentException('Action de catalogue invalide.');
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (PDOException $e) {
    error_log('Erreur de gestion des catalogues produit : ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible de traiter les catalogues.']);
} catch (RuntimeException $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Erreur de gestion des catalogues produit : ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible de traiter les catalogues.']);
}
