<?php

// --- ACTIVATION LOGS PHP ---
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/logs/php_errors.log');

require_once('classes/Database/Connection.php');
require_once('classes/API/Profile.php');
require_once('classes/API/ProductCatalogs.php');


require ('vendor/autoload.php');
use Stichoza\GoogleTranslate\GoogleTranslate;

class Products
{
    private const PRODUCTS_PER_BATCH = 100;
    private const SAGE_PRODUCTS_CACHE_TTL = 432000;
    private const SAGE_PRODUCTS_CACHE_VERSION = 2;

    // ---------------------------------------------------------
    // FONCTION DE DEBUG : ENVOIE var_dump DANS php_errors.log
    // ---------------------------------------------------------
    private function debug_log($label, $data)
    {
        ob_start();
        var_dump($data);
        $dump = ob_get_clean();
        error_log("\n==== DEBUG : $label ====\n$dump\n", 3, __DIR__ . '/logs/php_errors.log');
    }

// ---------------------------------------------------------
    // MISE À JOUR RAPIDE D'UNE COULEUR DE VARIANTE
    // ---------------------------------------------------------
    public function updateVariantColor($oldColorName, $newColorName, $productId)
    {
        $dbConnection = new Connection();
        $pdo = $dbConnection->getPDO();

        $oldColorName = trim($oldColorName);
        $newColorName = trim($newColorName);
        $productId = (int)$productId;

        if (empty($oldColorName) || empty($newColorName) || $productId <= 0) {
            return ['success' => false, 'message' => 'Données invalides pour la modification de couleur.'];
        }

        try {
            $pdo->beginTransaction();

            // 1. Récupération ou création de la nouvelle couleur dans la table 'colors'
            $stmtC = $pdo->prepare("SELECT id FROM colors WHERE name = ?");
            $stmtC->execute([$newColorName]);
            $newColorId = $stmtC->fetchColumn();

            if (!$newColorId) {
                $stmtIns = $pdo->prepare("INSERT INTO colors (name) VALUES (?)");
                $stmtIns->execute([$newColorName]);
                $newColorId = $pdo->lastInsertId();
            }

            // 2. Récupération de l'ID de l'ancienne couleur
            $stmtOldC = $pdo->prepare("SELECT id FROM colors WHERE name = ?");
            $stmtOldC->execute([$oldColorName]);
            $oldColorId = $stmtOldC->fetchColumn();

            if ($oldColorId) {
                // 3. Mise à jour des déclinaisons de ce produit dans 'product_size_color_price'
                $stmtUpdate = $pdo->prepare("
                    UPDATE product_size_color_price 
                    SET color_id = ? 
                    WHERE product_id = ? AND color_id = ?
                ");
                $stmtUpdate->execute([$newColorId, $productId, $oldColorId]);
            }

            $pdo->commit();
            return ['success' => true, 'message' => 'Couleur mise à jour avec succès.'];

        } catch (\Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'message' => 'Erreur SQL : ' . $e->getMessage()];
        }
    }

    // ---------------------------------------------------------
    // RENOMMER UNE IMAGE SUR LE DISQUE ET DANS imgNames
    // ---------------------------------------------------------
    public function renameProductImage($productId, $oldFileName, $newFileName)
    {
        $dbConnection = new Connection();
        $pdo = $dbConnection->getPDO();

        $productId = (int)$productId;
        $oldFileName = basename(trim($oldFileName));
        $newFileName = basename(trim($newFileName));

        if ($productId <= 0 || empty($oldFileName) || empty($newFileName)) {
            return ['success' => false, 'message' => 'Paramètres invalides pour le renommage d\'image.'];
        }

        // S'assurer que le nouveau nom conserve l'extension si elle a été omise
        $oldExt = pathinfo($oldFileName, PATHINFO_EXTENSION);
        $newExt = pathinfo($newFileName, PATHINFO_EXTENSION);

        if (empty($newExt) && !empty($oldExt)) {
            $newFileName .= '.' . $oldExt;
        }

        try {
            $pdo->beginTransaction();

            // 1. Récupération du SKU et du champ imgNames en BDD
            $stmt = $pdo->prepare("SELECT sku, imgNames FROM products WHERE id = ?");
            $stmt->execute([$productId]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                return ['success' => false, 'message' => 'Produit introuvable.'];
            }

            $sku = $product['sku'];
            $imgNamesRaw = $product['imgNames'];

            // Décodage de la liste des images
            $imgList = [];
            if (!empty($imgNamesRaw)) {
                $decoded = is_array($imgNamesRaw) ? $imgNamesRaw : json_decode($imgNamesRaw, true);
                if (is_array($decoded)) {
                    $imgList = $decoded;
                }
            }

            // 2. Mise à jour physique du fichier sur le serveur
            $basePath = dirname(__DIR__, 2);
            $productDir = $basePath . "/static-resources/products/" . $sku . "/";
            $oldFilePath = $productDir . $oldFileName;
            $newFilePath = $productDir . $newFileName;

            if (file_exists($oldFilePath)) {
                if (!rename($oldFilePath, $newFilePath)) {
                    throw new \Exception("Impossible de renommer le fichier physique sur le serveur.");
                }
            }

            // 3. Remplacement dans la liste JSON
            $updatedList = array_map(function($item) use ($oldFileName, $newFileName) {
                return ($item === $oldFileName) ? $newFileName : $item;
            }, $imgList);

            // 4. Sauvegarde de la nouvelle liste JSON dans 'imgNames'
            $stmtUpdate = $pdo->prepare("UPDATE products SET imgNames = ? WHERE id = ?");
            $stmtUpdate->execute([json_encode($updatedList, JSON_UNESCAPED_UNICODE), $productId]);

            $pdo->commit();

            return [
                'success'      => true,
                'message'      => 'Image renommée avec succès.',
                'newFileName'  => $newFileName
            ];

        } catch (\Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'message' => 'Erreur : ' . $e->getMessage()];
        }
    }

// ---------------------------------------------------------
    // DUPLIQUER UNE IMAGE DU PRODUIT SUR LE DISQUE ET EN BDD
    // ---------------------------------------------------------
    public function duplicateProductImage($productId, $sourceFileName)
    {
        $dbConnection = new Connection();
        $pdo = $dbConnection->getPDO();

        $productId = (int)$productId;
        $sourceFileName = basename(trim($sourceFileName));

        if ($productId <= 0 || empty($sourceFileName)) {
            return ['success' => false, 'message' => 'Paramètres invalides pour la duplication d\'image.'];
        }

        try {
            $pdo->beginTransaction();

            // 1. Récupération du SKU et de la liste des images du produit
            $stmt = $pdo->prepare("SELECT sku, imgNames FROM products WHERE id = ?");
            $stmt->execute([$productId]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                return ['success' => false, 'message' => 'Produit introuvable.'];
            }

            $sku = $product['sku'];
            $imgNamesRaw = $product['imgNames'];

            $imgList = [];
            if (!empty($imgNamesRaw)) {
                $decoded = is_array($imgNamesRaw) ? $imgNamesRaw : json_decode($imgNamesRaw, true);
                if (is_array($decoded)) {
                    $imgList = $decoded;
                }
            }

            // 2. Génération du nouveau nom avec un nouveau timestamp
            $lastDotIndex = strrpos($sourceFileName, '.');
            $ext = ($lastDotIndex !== false) ? substr($sourceFileName, $lastDotIndex) : '';
            $nameWithoutExt = ($lastDotIndex !== false) ? substr($sourceFileName, 0, $lastDotIndex) : $sourceFileName;

            // Découpage pour remplacer le timestamp existant s'il y en a un
            $parts = explode('-', $nameWithoutExt);
            if (count($parts) >= 3 && is_numeric(end($parts))) {
                array_pop($parts); // Retire l'ancien timestamp
            }
            $baseName = implode('-', $parts);
            
            // Nouveau nom du fichier copié (ex: Rouge-1-1711900000055.webp)
            $newFileName = $baseName . '-' . round(microtime(true) * 1000) . $ext;

            // 3. Copie physique du fichier sur le serveur
            $basePath = dirname(__DIR__, 2);
            $productDir = $basePath . "/static-resources/products/" . $sku . "/";
            $sourceFilePath = $productDir . $sourceFileName;
            $newFilePath = $productDir . $newFileName;

            if (!file_exists($sourceFilePath)) {
                return ['success' => false, 'message' => 'Le fichier source est introuvable sur le disque.'];
            }

            if (!copy($sourceFilePath, $newFilePath)) {
                throw new \Exception("Échec lors de la copie physique du fichier.");
            }

            // 4. Insertion du nouveau nom dans le tableau des images BDD
            $imgList[] = $newFileName;

            $stmtUpdate = $pdo->prepare("UPDATE products SET imgNames = ? WHERE id = ?");
            $stmtUpdate->execute([json_encode($imgList, JSON_UNESCAPED_UNICODE), $productId]);

            $pdo->commit();

            return [
                'success'     => true,
                'message'     => 'Image dupliquée avec succès.',
                'newFileName' => $newFileName
            ];

        } catch (\Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['success' => false, 'message' => 'Erreur : ' . $e->getMessage()];
        }
    }
public function getProducts($page, $query, $categories, $colors, $themes = [], $catalogId = null) {
    $profile = new Profile();
    $userId = $profile->getUserInfo_id();
    
    $whereClauses = [];
    $dbConnection = new Connection;
    $pdo = $dbConnection->getPDO();
    
    // 1. Contrôle des droits d'accès
    $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmtRole->execute([$userId]);
    $userRole = $stmtRole->fetchColumn();
    $isSuperAdmin = (int)$userRole === 2;

    if ($isSuperAdmin) {
        $whereClauses[] = "P.active IN (0, 1)";
    } else {
        $whereClauses[] = "P.active = 1";
    }

    try {
        $catalogIds = (new ProductCatalogs())->parseVisibleCatalogIds($catalogId, $pdo);
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    } catch (UnexpectedValueException $e) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
    if ($catalogIds !== []) {
        $catalogPlaceholders = implode(',', array_fill(0, count($catalogIds), '?'));
        $whereClauses[] = "P.id IN (
            SELECT pci.product_id FROM product_catalog_items pci
            WHERE pci.catalog_id IN ($catalogPlaceholders) AND pci.item_type = 'local'
        )";
    }

    // Pagination interne par lots, utilisée par le défilement infini.
    $page = max(1, (int)$page);
    $offset = ($page - 1) * self::PRODUCTS_PER_BATCH;
    $limitSql = " LIMIT $offset, " . self::PRODUCTS_PER_BATCH;

    $pdo->exec("SET SESSION group_concat_max_len = 1000000;");

    // Nettoyage des paramètres d'entrée
    $categoriesClean = is_array($categories) ? array_filter($categories, fn($c) => trim($c) !== '') : [];
    $colorsClean = is_array($colors) ? array_filter($colors, fn($c) => trim($c) !== '') : [];
    $themesClean = is_array($themes) ? array_filter($themes, fn($theme) => trim($theme) !== '') : [];
    $queryClean = trim((string)$query);

    // Résoudre les libellés Sage en anglais vers leurs noms français locaux.
    $categorySearchNames = $categoriesClean;
    $categoriesJsonPath = 'controllers/json/sageCategories.json';
    if (!empty($categoriesClean) && file_exists($categoriesJsonPath)) {
        $categoriesData = json_decode(file_get_contents($categoriesJsonPath), true);
        $sageCategories = $categoriesData['items'] ?? $categoriesData['sageCategories'] ?? [];
        if (is_array($sageCategories)) {
            $selectedCategories = array_map('mb_strtolower', $categoriesClean);
            foreach ($sageCategories as $sageCategory) {
                $englishName = trim($sageCategory['en_name'] ?? '');
                $frenchName = trim($sageCategory['fr_name'] ?? '');
                if (
                    ($englishName !== '' && in_array(mb_strtolower($englishName), $selectedCategories, true))
                    || ($frenchName !== '' && in_array(mb_strtolower($frenchName), $selectedCategories, true))
                ) {
                    foreach ([$englishName, $frenchName] as $categoryName) {
                        if ($categoryName !== '') {
                            $categorySearchNames[] = $categoryName;
                        }
                    }
                }
            }
        }
    }

    // Les produits locaux n'ont pas de champ thème : une catégorie locale
    // peut toutefois correspondre à un thème Sage sélectionné.
    $themeCategoryNames = $themesClean;
    $themesJsonPath = 'controllers/json/sageThemes.json';
    if (!empty($themesClean) && file_exists($themesJsonPath)) {
        $themesData = json_decode(file_get_contents($themesJsonPath), true);
        $sageThemes = $themesData['items'] ?? $themesData['sageThemes'] ?? [];
        if (is_array($sageThemes)) {
            $selectedThemes = array_map('mb_strtolower', $themesClean);
            foreach ($sageThemes as $sageTheme) {
                $englishName = trim($sageTheme['en_name'] ?? '');
                if ($englishName !== '' && in_array(mb_strtolower($englishName), $selectedThemes, true)) {
                    foreach ([$englishName, trim($sageTheme['fr_name'] ?? '')] as $themeName) {
                        if ($themeName !== '') {
                            $themeCategoryNames[] = $themeName;
                        }
                    }
                }
            }
        }
    }
    $themeCategoryNames = array_unique($themeCategoryNames);
    $categoriesForSearch = array_unique(array_merge($categorySearchNames, $themeCategoryNames));

    // -------------------------------------------------------------------------
    // DÉTECTION DES CATÉGORIES ET COULEURS PROCHES VIA LA RECHERCHE (LIKE)
    // -------------------------------------------------------------------------
    $detectedCategories = [];
    $detectedColors = [];

    if (!empty($queryClean)) {
        $searchTerm = "%" . $queryClean . "%";

        $stmtCat = $pdo->prepare("SELECT name FROM categories WHERE name LIKE ?");
        $stmtCat->execute([$searchTerm]);
        $detectedCategories = $stmtCat->fetchAll(PDO::FETCH_COLUMN);

        $stmtCol = $pdo->prepare("SELECT name FROM colors WHERE name LIKE ?");
        $stmtCol->execute([$searchTerm]);
        $detectedColors = $stmtCol->fetchAll(PDO::FETCH_COLUMN);
    }

    $allCategoriesToSearch = array_unique(array_merge($categoriesForSearch, $detectedCategories));
    $allColorsToSearch = array_unique(array_merge($colorsClean, $detectedColors));

    // -------------------------------------------------------------------------
    // CONSTRUCTION DES CLAUSES ET DU CALCUL DU SCORE DE PERTINENCE
    // -------------------------------------------------------------------------
    $params = $catalogIds;
    $scoreParams = []; // Séparation des paramètres pour le calcul du score
    $searchConditions = [];
    $filterConditions = [];
    $scoreCalculations = ["0"];

    // PRIORITÉ 1 : La Recherche Textuelle ($query)
    if (!empty($queryClean)) {
        $queryMatchConditions = ["P.sku = ?"];
        $params[] = $queryClean;
        $scoreCalculations[] = "IF(P.sku = ?, 1000, 0)";
        $scoreParams[] = $queryClean;

        // Normalisation : remplacement des apostrophes et tirets par des espaces pour le découpage
        $normalizedQuery = preg_replace('/[\'’\-\_]/u', ' ', $queryClean);
        $words = array_filter(explode(' ', $normalizedQuery), fn($w) => mb_strlen(trim($w)) > 1);

        if (!empty($words)) {
            $wordConditions = [];
            foreach ($words as $word) {
                $wordParam = "%" . $word . "%";
                $wordCondition = "(
                    P.name LIKE ?
                    OR P.description LIKE ?
                    OR P.sku LIKE ?";
                array_push($params, $wordParam, $wordParam, $wordParam);
                if ($isSuperAdmin) {
                    $wordCondition .= "
                    OR P.supplierId IN (SELECT id FROM suppliers WHERE name LIKE ?)";
                    $params[] = $wordParam;
                }
                $wordConditions[] = $wordCondition . ")";
            }
            $queryMatchConditions[] = "(" . implode(" AND ", $wordConditions) . ")";
        } else {
            $searchParam = "%" . $queryClean . "%";
            $searchCondition = "(
                P.name LIKE ?
                OR P.description LIKE ?
                OR P.sku LIKE ?";
            array_push($params, $searchParam, $searchParam, $searchParam);
            if ($isSuperAdmin) {
                $searchCondition .= "
                OR P.supplierId IN (SELECT id FROM suppliers WHERE name LIKE ?)";
                $params[] = $searchParam;
            }
            $queryMatchConditions[] = $searchCondition . ")";
        }

        if (!empty($detectedCategories)) {
            $detectedCategoryPlaceholders = implode(',', array_fill(0, count($detectedCategories), '?'));
            $queryMatchConditions[] = "P.id IN (
                SELECT pc.product_id
                FROM product_category pc
                JOIN categories C ON pc.category_id = C.id
                WHERE C.name IN ($detectedCategoryPlaceholders)
            )";
            array_push($params, ...$detectedCategories);
        }

        if (!empty($detectedColors)) {
            $detectedColorPlaceholders = implode(',', array_fill(0, count($detectedColors), '?'));
            $queryMatchConditions[] = "P.id IN (
                SELECT pscp.product_id
                FROM product_size_color_price pscp
                JOIN colors Cl ON pscp.color_id = Cl.id
                WHERE Cl.name IN ($detectedColorPlaceholders)
            )";
            array_push($params, ...$detectedColors);
        }

        $searchConditions[] = "(" . implode(" OR ", $queryMatchConditions) . ")";

        // SCORE DE PERTINENCE
        $fullSearchParam = "%" . $queryClean . "%";
        $scoreCalculations[] = "IF(P.name LIKE ? OR P.sku LIKE ?, 500, 0)";
        array_push($scoreParams, $fullSearchParam, $fullSearchParam);

        $scoreCalculations[] = "IF(P.description LIKE ?, 200, 0)";
        $scoreParams[] = $fullSearchParam;
    }

    // Les filtres explicites se combinent entre eux et avec la recherche textuelle.
    if (!empty($categoriesForSearch)) {
        $catPlaceholders = implode(',', array_fill(0, count($categoriesForSearch), '?'));
        $filterConditions[] = "P.id IN (
            SELECT pc.product_id 
            FROM product_category pc 
            JOIN categories C ON pc.category_id = C.id 
            WHERE C.name IN ($catPlaceholders)
        )";
        foreach ($categoriesForSearch as $catName) {
            $params[] = $catName; 
        }

        $scoreCatPlaceholders = implode(',', array_fill(0, count($categoriesForSearch), '?'));
        $scoreCalculations[] = "IF(P.id IN (SELECT pc.product_id FROM product_category pc JOIN categories C ON pc.category_id = C.id WHERE C.name IN ($scoreCatPlaceholders)), 50, 0)";
        array_push($scoreParams, ...$categoriesForSearch);

    }

    if (!empty($detectedCategories)) {
        $detectedScorePlaceholders = implode(',', array_fill(0, count($detectedCategories), '?'));
        $scoreCalculations[] = "IF(P.id IN (SELECT pc.product_id FROM product_category pc JOIN categories C ON pc.category_id = C.id WHERE C.name IN ($detectedScorePlaceholders)), 15, 0)";
        array_push($scoreParams, ...$detectedCategories);
    }

    if (!empty($colorsClean)) {
        $colorPlaceholders = implode(',', array_fill(0, count($colorsClean), '?'));
        $filterConditions[] = "P.id IN (
            SELECT pscp.product_id 
            FROM product_size_color_price pscp 
            JOIN colors Cl ON pscp.color_id = Cl.id 
            WHERE Cl.name IN ($colorPlaceholders)
        )";
        foreach ($colorsClean as $colorName) {
            $params[] = $colorName; 
        }

        $scoreColorPlaceholders = implode(',', array_fill(0, count($colorsClean), '?'));
        $scoreCalculations[] = "IF(P.id IN (SELECT pscp.product_id FROM product_size_color_price pscp JOIN colors Cl ON pscp.color_id = Cl.id WHERE Cl.name IN ($scoreColorPlaceholders)), 30, 0)";
        array_push($scoreParams, ...$colorsClean);
    }

    if (!empty($searchConditions)) {
        $whereClauses[] = $searchConditions[0];
    }
    foreach ($filterConditions as $filterCondition) {
        $whereClauses[] = $filterCondition;
    }

    $whereSql = " WHERE " . implode(" AND ", $whereClauses);
    $relevanceScoreSql = implode(" + ", $scoreCalculations);

    // -------------------------------------------------------------------------
    // EXÉCUTION SQL ET CALCUL DES RÉSULTATS
    // -------------------------------------------------------------------------
    $countSql = "SELECT COUNT(DISTINCT P.id) FROM products AS P $whereSql";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalProducts = $countStmt->fetchColumn();

    // Alignement parfait des paramètres pour la requête principale : $scoreParams + $params
    $queryParams = array_merge($scoreParams, $params);

    $sql = "SELECT
            P.*,
            ($relevanceScoreSql) AS relevance_score,
            c.categories,
            v.variants_prices,
            v.availableColors,
            v.availableSizes,
            S.name AS supp_name,
            S.shippingCost AS supp_shippingCost,
            S.freeShippingAt AS supp_freeShippingAt
        FROM
            products AS P
        LEFT JOIN suppliers AS S ON P.supplierId = S.id
        LEFT JOIN (
            SELECT
                pc.product_id,
                GROUP_CONCAT(DISTINCT Cat.name) AS categories
            FROM
                product_category AS pc
            JOIN
                categories AS Cat ON pc.category_id = Cat.id
            GROUP BY pc.product_id
        ) AS c ON P.id = c.product_id
        LEFT JOIN (
            SELECT
                pscp.product_id,
                GROUP_CONCAT(pscp.price SEPARATOR ';') AS variants_prices,
                GROUP_CONCAT(DISTINCT Cl.name SEPARATOR ',') AS availableColors,
                GROUP_CONCAT(DISTINCT Sz.name SEPARATOR ',') AS availableSizes
            FROM
                product_size_color_price AS pscp
            LEFT JOIN colors AS Cl ON pscp.color_id = Cl.id
            LEFT JOIN sizes AS Sz ON pscp.size_id = Sz.id
            GROUP BY pscp.product_id
        ) AS v ON P.id = v.product_id
        $whereSql
        ORDER BY relevance_score DESC, P.id ASC
        {$limitSql};";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($queryParams);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Mise en forme de la réponse JSON
    foreach ($products as &$product) {
        $product['supplier'] = [
            'id'             => $product['supplierId'],
            'name'           => $isSuperAdmin ? $product['supp_name'] : null,
            'shippingCost'   => $product['supp_shippingCost'],
            'freeShippingAt' => $product['supp_freeShippingAt']
        ];
        
        unset($product['supp_name'], $product['supp_shippingCost'], $product['supp_freeShippingAt'], $product['relevance_score']);

        $product['categories'] = $product['categories'] ? explode(',', $product['categories']) : [];
        $product['availableColors'] = $product['availableColors'] ? explode(',', $product['availableColors']) : [];
        $product['availableSizes'] = $product['availableSizes'] ? explode(',', $product['availableSizes']) : [];

        $prices = [];
        if (!empty($product['variants_prices'])) {
            $pricesArray = explode(';', $product['variants_prices']);
            foreach ($pricesArray as $price) {
                if (is_numeric($price)) {
                    $prices[] = (float)$price;
                }
            }
        }
        $product['lowestPrice'] = !empty($prices) ? min($prices) : null;
        unset($product['variants_prices']); 
    }
// -------------------------------------------------------------------------
    // RÉCUPÉRATION BDD LOCALE ET NORMALISATION fr_name / en_name
    // -------------------------------------------------------------------------
   $baseWhereRole = $isSuperAdmin ? "P.active IN (0, 1)" : "P.active = 1";

    $rawCategories = $pdo->query("SELECT DISTINCT C.id, C.name FROM categories C JOIN product_category pc ON C.id = pc.category_id JOIN products P ON pc.product_id = P.id WHERE $baseWhereRole ORDER BY C.name ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Formatage avec name, fr_name, en_name, param et origin ('bd') pour la base locale
    $allCategories = [];
    foreach ($rawCategories as $cat) {
        $catName = trim($cat['name']);
        $allCategories[] = [
            'id'      => $cat['id'],
            'name'    => $catName,
            'fr_name' => $catName,
            'en_name' => $catName,
            'param'   => 'categorie',
            'origin'  => 'bd'
        ];
    }

    $allColors = $pdo->query("SELECT DISTINCT Cl.id, Cl.name FROM colors Cl JOIN product_size_color_price pscp ON Cl.id = pscp.color_id JOIN products P ON pscp.product_id = P.id WHERE $baseWhereRole ORDER BY Cl.name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $allSizes = $pdo->query("SELECT DISTINCT S_size.id, S_size.name FROM sizes S_size JOIN product_size_color_price pscp ON S_size.id = pscp.size_id JOIN products P ON pscp.product_id = P.id WHERE $baseWhereRole ORDER BY S_size.name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $allSuppliers = $isSuperAdmin
        ? $pdo->query("SELECT id, name, shippingCost, freeShippingAt FROM suppliers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC)
        : [];

    // -------------------------------------------------------------------------
    // CHARGEMENT DES CATÉGORIES ET THÈMES SAGE AVEC fr_name, en_name ET origin ('sage')
    // -------------------------------------------------------------------------
    // 1. Catégories Sage
    $categoriesJsonPath = 'controllers/json/sageCategories.json';
    $sageCategoriesItems = [];

    if (file_exists($categoriesJsonPath)) {
        $decoded = json_decode(file_get_contents($categoriesJsonPath), true);
        if (is_array($decoded)) {
            if (isset($decoded['sageCategories']) && is_array($decoded['sageCategories'])) {
                $sageCategoriesItems = $decoded['sageCategories'];
            } elseif (isset($decoded['items']) && is_array($decoded['items'])) {
                $sageCategoriesItems = $decoded['items'];
            } else {
                $sageCategoriesItems = $decoded;
            }
        }
    }

    // 2. Thèmes Sage
    $themesJsonPath = 'controllers/json/sageThemes.json';
    $sageThemeItems = [];

    if (file_exists($themesJsonPath)) {
        $decodedThemes = json_decode(file_get_contents($themesJsonPath), true);
        if (is_array($decodedThemes)) {
            if (isset($decodedThemes['sageThemes']) && is_array($decodedThemes['sageThemes'])) {
                $sageThemeItems = $decodedThemes['sageThemes'];
            } elseif (isset($decodedThemes['items']) && is_array($decodedThemes['items'])) {
                $sageThemeItems = $decodedThemes['items'];
            } else {
                $sageThemeItems = $decodedThemes;
            }
        }
    }

    // Dédoublonner séparément les catégories et les thèmes.
    $existingNames = [
        'categorie' => array_map(
            fn($c) => mb_strtolower(trim($c['fr_name'] ?? $c['name'] ?? '')),
            $allCategories
        ),
        'theme' => []
    ];

    // Fonction d'ajout avec support de param ('categorie'/'theme') et origin ('sage')
    $appendSageItems = function (array $items, string $prefix, string $paramType) use (&$allCategories, &$existingNames) {
        $existingNames[$paramType] = $existingNames[$paramType] ?? [];

        foreach ($items as $item) {
            $frName = trim($item['fr_name'] ?? $item['name'] ?? '');
            $enName = trim($item['en_name'] ?? $item['name'] ?? '');

            // Nom principal affiché (par défaut en français, repli sur l'anglais)
            $displayName = !empty($frName) ? $frName : $enName;

            if (!empty($displayName)) {
                $checkKey = mb_strtolower($displayName);

                if (!in_array($checkKey, $existingNames[$paramType], true)) {
                    $allCategories[] = [
                        'id'      => $item['id'] ?? ($prefix . '_' . md5($checkKey)),
                        'name'    => $displayName,
                        'fr_name' => $frName !== '' ? $frName : $displayName,
                        'en_name' => $enName !== '' ? $enName : $displayName,
                        'param'   => $paramType,
                        'origin'  => 'sage'
                    ];
                    $existingNames[$paramType][] = $checkKey;
                }
            }
        }
    };

    // Insertion des catégories Sage (param: categorie, origin: sage) et des thèmes Sage (param: theme, origin: sage)
    $appendSageItems($sageCategoriesItems, 'sage_cat', 'categorie');
    $appendSageItems($sageThemeItems, 'sage_theme', 'theme');

    // Tri alphabétique final basé sur le nom affiché
    usort($allCategories, fn($a, $b) => strcoll($a['name'], $b['name']));

    // -------------------------------------------------------------------------
    // SORTIE JSON FINALE
    // -------------------------------------------------------------------------
    echo json_encode([
        'success'           => true,
        'totalProducts'     => (int)$totalProducts,
        'itemsPerPage'      => self::PRODUCTS_PER_BATCH,
        'products'          => $products,
        'catalogs'          => (new ProductCatalogs())->getFilterCatalogs($pdo, $catalogIds),
        'categories'        => $allCategories,
        'colors'            => $allColors,
        'sizes'             => $allSizes,
        'suppliers'         => $allSuppliers,
        'appliedCategories' => array_values($allCategoriesToSearch),
        'appliedColors'     => array_values($allColorsToSearch)
    ]);
    exit();
    }
/**
 * Helper privé pour exécuter la requête cURL vers Sage et retourner le tableau d'items
 */

private function getGoogleTranslateOptions(): array
{
    $projectRoot = dirname(__DIR__, 2);
    $phpDirectory = dirname(PHP_BINARY);
    $amppsRoot = dirname($phpDirectory);
    $caBundlePaths = [
        ini_get('curl.cainfo'),
        ini_get('openssl.cafile'),
        getenv('SSL_CERT_FILE'),
        getenv('CURL_CA_BUNDLE'),
        $projectRoot
            . DIRECTORY_SEPARATOR . 'vendor'
            . DIRECTORY_SEPARATOR . 'composer'
            . DIRECTORY_SEPARATOR . 'ca-bundle'
            . DIRECTORY_SEPARATOR . 'res'
            . DIRECTORY_SEPARATOR . 'cacert.pem',
        $amppsRoot
            . DIRECTORY_SEPARATOR . 'phpmyadmin'
            . DIRECTORY_SEPARATOR . 'vendor'
            . DIRECTORY_SEPARATOR . 'composer'
            . DIRECTORY_SEPARATOR . 'ca-bundle'
            . DIRECTORY_SEPARATOR . 'res'
            . DIRECTORY_SEPARATOR . 'cacert.pem'
    ];

    foreach ($caBundlePaths as $caBundlePath) {
        if (is_string($caBundlePath) && $caBundlePath !== '' && is_file($caBundlePath)) {
            return ['verify' => $caBundlePath];
        }
    }

    return [];
}

private function translateToEnglish(string $text): string
{
    $text = trim($text);
    if ($text === '' || preg_match('/\A(?:[A-Z0-9]{2,}(?:[-._][A-Z0-9]+)+|[A-Za-z0-9._-]*\d[A-Za-z0-9._-]*)\z/', $text)) {
        return $text;
    }

    try {
        $tr = new GoogleTranslate('en', 'fr', $this->getGoogleTranslateOptions());
        $translatedText = trim($tr->translate($text));
        if ($translatedText === '') {
            throw new \RuntimeException('Le service de traduction a retourné un résultat vide.');
        }
        return $translatedText;
    } catch (\Exception $e) {
        error_log("Erreur de traduction : " . $e->getMessage());
        throw new \RuntimeException(
            'Impossible de traduire les critères Sage du français vers l’anglais.',
            0,
            $e
        );
    }
}

private function translateToFrench(string $text): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }

    try {
        $translator = new GoogleTranslate('fr', 'en', $this->getGoogleTranslateOptions());
        $translatedText = trim($translator->translate($text));
        if ($translatedText === '') {
            throw new \RuntimeException('Le service de traduction a retourné un résultat vide.');
        }
        return $translatedText;
    } catch (\Exception $e) {
        error_log('Erreur de traduction du nom de produit Sage : ' . $e->getMessage());
        throw new \RuntimeException(
            'Impossible de traduire les noms de produits en français.',
            0,
            $e
        );
    }
}

public function translateSageProductNames(array $names): array
{
    if (!array_is_list($names) || count($names) < 1 || count($names) > 40) {
        throw new \InvalidArgumentException('Le lot de noms à traduire doit contenir de 1 à 40 produits.');
    }

    $translations = [];
    foreach ($names as $name) {
        if (!is_string($name) || trim($name) === '' || strlen($name) > 1000) {
            throw new \InvalidArgumentException('Un nom de produit à traduire est invalide.');
        }
        $translations[] = $this->translateToFrench($name);
    }

    return $translations;
}

public function translateSageProductTexts(array $texts): array
{
    if (!array_is_list($texts) || count($texts) < 1 || count($texts) > 40) {
        throw new \InvalidArgumentException('Le lot de textes à traduire doit contenir de 1 à 40 éléments.');
    }

    $totalLength = 0;
    $translations = [];
    foreach ($texts as $text) {
        if (!is_string($text) || strlen($text) > 10000) {
            throw new \InvalidArgumentException('Un texte à traduire est invalide ou trop long.');
        }

        $totalLength += strlen($text);
        if ($totalLength > 20000) {
            throw new \InvalidArgumentException('Le lot de textes à traduire est trop volumineux.');
        }

        $translations[] = trim($text) === '' ? '' : $this->translateToFrench($text);
    }

    return $translations;
}

private function isEnglishSageCategory(string $category): bool
{
    $categoriesPath = dirname(__DIR__, 2)
        . DIRECTORY_SEPARATOR . 'controllers'
        . DIRECTORY_SEPARATOR . 'json'
        . DIRECTORY_SEPARATOR . 'sageCategories.json';
    if (!is_file($categoriesPath)) {
        return false;
    }

    $contents = file_get_contents($categoriesPath);
    if ($contents === false) {
        error_log('Impossible de lire la liste des catégories Sage : ' . $categoriesPath);
        return false;
    }
    $data = json_decode($contents, true);
    $items = $data['items'] ?? $data['sageCategories'] ?? $data;
    if (!is_array($items)) {
        return false;
    }

    foreach ($items as $item) {
        if (
            is_array($item)
            && isset($item['en_name'])
            && strcasecmp(trim((string)$item['en_name']), $category) === 0
        ) {
            return true;
        }
    }

    return false;
}

private function getSageProductsCachePath(array $requestData): string
{
    $cacheDirectory = dirname(__DIR__, 2)
        . DIRECTORY_SEPARATOR . 'controllers'
        . DIRECTORY_SEPARATOR . 'json'
        . DIRECTORY_SEPARATOR . 'sage';
    $cacheIdentity = [
        'cacheVersion' => self::SAGE_PRODUCTS_CACHE_VERSION,
        'serviceId' => $requestData['serviceId'],
        'apiVer' => $requestData['apiVer'],
        'account' => $requestData['auth']['acctId'] . ':' . $requestData['auth']['loginId'],
        'search' => $requestData['search']
    ];
    $cacheKey = hash('sha256', serialize($cacheIdentity));

    return $cacheDirectory . DIRECTORY_SEPARATOR . $cacheKey . '.json';
}

private function readSageProductsCache(string $cachePath, bool $allowExpired = false): ?array
{
    if (!is_file($cachePath)) {
        return null;
    }

    $cacheFile = @fopen($cachePath, 'rb');
    if ($cacheFile === false) {
        error_log('Impossible de lire le cache Sage : ' . $cachePath);
        return null;
    }
    if (!flock($cacheFile, LOCK_SH)) {
        fclose($cacheFile);
        error_log('Impossible de verrouiller le cache Sage en lecture : ' . $cachePath);
        return null;
    }

    $cacheContents = stream_get_contents($cacheFile);
    flock($cacheFile, LOCK_UN);
    fclose($cacheFile);

    if ($cacheContents === false) {
        error_log('Impossible de lire le contenu du cache Sage : ' . $cachePath);
        return null;
    }

    $cacheEntry = json_decode($cacheContents, true);
    if (!is_array($cacheEntry)) {
        error_log('Cache Sage JSON invalide : ' . $cachePath);
        return null;
    }

    $cachedAt = $cacheEntry['cachedAtTimestamp'] ?? null;
    $cachedResponse = $cacheEntry['response'] ?? null;
    if (
        !is_int($cachedAt)
        || !is_array($cachedResponse)
        || empty($cachedResponse['ok'])
        || !isset($cachedResponse['products'])
        || !is_array($cachedResponse['products'])
    ) {
        error_log('Structure de cache Sage invalide : ' . $cachePath);
        return null;
    }

    $cacheAge = time() - $cachedAt;
    if ($cacheAge < 0 || (!$allowExpired && $cacheAge >= self::SAGE_PRODUCTS_CACHE_TTL)) {
        return null;
    }

    return $cachedResponse;
}

private function findSageProductsCacheFallback(array $cachePaths): ?array
{
    foreach (array_unique($cachePaths) as $cachePath) {
        if (!is_string($cachePath) || $cachePath === '') {
            continue;
        }

        $cachedResponse = $this->readSageProductsCache($cachePath, true);
        if ($cachedResponse !== null) {
            return $cachedResponse;
        }
    }

    return null;
}

private function writeSageProductsCache(string $cachePath, array $response): void
{
    $cacheDirectory = dirname($cachePath);
    if (!is_dir($cacheDirectory) && !@mkdir($cacheDirectory, 0755, true) && !is_dir($cacheDirectory)) {
        error_log('Impossible de créer le répertoire de cache Sage : ' . $cacheDirectory);
        return;
    }

    $cachedAt = time();
    $cacheContents = json_encode([
        'cachedAt' => gmdate('c', $cachedAt),
        'cachedAtTimestamp' => $cachedAt,
        'response' => $response
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

    if ($cacheContents === false) {
        error_log('Impossible d’encoder la réponse Sage pour le cache : ' . json_last_error_msg());
        return;
    }

    $cacheFile = @fopen($cachePath, 'c+b');
    if ($cacheFile === false) {
        error_log('Impossible d’ouvrir le fichier de cache Sage : ' . $cachePath);
        return;
    }
    if (!flock($cacheFile, LOCK_EX)) {
        fclose($cacheFile);
        error_log('Impossible de verrouiller le cache Sage en écriture : ' . $cachePath);
        return;
    }

    $writeSucceeded = ftruncate($cacheFile, 0) && rewind($cacheFile);
    $written = 0;
    $contentLength = strlen($cacheContents);
    while ($writeSucceeded && $written < $contentLength) {
        $bytesWritten = fwrite($cacheFile, substr($cacheContents, $written));
        if ($bytesWritten === false || $bytesWritten === 0) {
            $writeSucceeded = false;
            break;
        }
        $written += $bytesWritten;
    }
    if ($writeSucceeded) {
        $writeSucceeded = fflush($cacheFile);
    }

    flock($cacheFile, LOCK_UN);
    fclose($cacheFile);

    if (!$writeSucceeded) {
        error_log('Échec de l’écriture du cache Sage : ' . $cachePath);
    }
}

private function getProductClickCountsPath(): string
{
    return dirname(__DIR__, 2)
        . DIRECTORY_SEPARATOR . 'controllers'
        . DIRECTORY_SEPARATOR . 'json'
        . DIRECTORY_SEPARATOR . 'productClicks.json';
}

private function decodeProductClickCounts(string $contents): array
{
    if (trim($contents) === '') {
        return [];
    }

    $data = json_decode($contents, true);
    if (!is_array($data) || !isset($data['counts']) || !is_array($data['counts'])) {
        throw new RuntimeException('Fichier de popularité des produits invalide.');
    }

    $counts = [];
    foreach ($data['counts'] as $key => $count) {
        if (!is_string($key) || !is_numeric($count) || (int)$count < 0) {
            throw new RuntimeException('Valeur invalide dans le fichier de popularité des produits.');
        }
        $counts[$key] = (int)$count;
    }

    return $counts;
}

private function readProductClickCountsFromFile(): array
{
    $path = $this->getProductClickCountsPath();
    if (!is_file($path)) {
        return [];
    }

    $file = @fopen($path, 'rb');
    if ($file === false) {
        throw new RuntimeException('Impossible de lire le fichier de popularité des produits.');
    }
    if (!flock($file, LOCK_SH)) {
        fclose($file);
        throw new RuntimeException('Impossible de verrouiller le fichier de popularité des produits.');
    }

    try {
        $contents = stream_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('Impossible de lire le contenu de popularité des produits.');
        }
        return $this->decodeProductClickCounts($contents);
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }
}

private function incrementProductClickCount(string $key): int
{
    $path = $this->getProductClickCountsPath();
    $directory = dirname($path);
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Impossible de créer le répertoire de popularité des produits.');
    }

    $file = @fopen($path, 'c+b');
    if ($file === false) {
        throw new RuntimeException('Impossible d’ouvrir le fichier de popularité des produits.');
    }
    if (!flock($file, LOCK_EX)) {
        fclose($file);
        throw new RuntimeException('Impossible de verrouiller le fichier de popularité des produits.');
    }

    try {
        rewind($file);
        $contents = stream_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('Impossible de lire le contenu de popularité des produits.');
        }

        $counts = $this->decodeProductClickCounts($contents);
        $counts[$key] = ($counts[$key] ?? 0) + 1;
        $json = json_encode(
            ['version' => 1, 'counts' => $counts],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($json === false) {
            throw new RuntimeException('Impossible d’encoder les clics des produits : ' . json_last_error_msg());
        }

        if (!ftruncate($file, 0) || !rewind($file)) {
            throw new RuntimeException('Impossible de préparer le fichier de popularité des produits.');
        }

        $written = 0;
        $length = strlen($json);
        while ($written < $length) {
            $bytesWritten = fwrite($file, substr($json, $written));
            if ($bytesWritten === false || $bytesWritten === 0) {
                throw new RuntimeException('Échec de l’écriture de popularité des produits.');
            }
            $written += $bytesWritten;
        }
        if (!fflush($file)) {
            throw new RuntimeException('Échec de la sauvegarde de popularité des produits.');
        }

        return $counts[$key];
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }
}

private function sendProductClickResponse(array $response, int $status = 200): void
{
    $json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        error_log('Impossible d’encoder la réponse de popularité des produits : ' . json_last_error_msg());
        $json = '{"success":false,"message":"Erreur lors de la préparation de la réponse."}';
        $status = 500;
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo $json;
    exit;
}

public function getProductClickCounts(): void
{
    try {
        $counts = $this->readProductClickCountsFromFile();
    } catch (RuntimeException $e) {
        error_log($e->getMessage());
        $this->sendProductClickResponse(
            ['success' => false, 'message' => 'Impossible de charger la popularité des produits.'],
            500
        );
        return;
    }

    $this->sendProductClickResponse(['success' => true, 'counts' => $counts]);
}

public function recordProductClick($type, $id): void
{
    $type = is_string($type) ? strtolower(trim($type)) : '';
    $id = (is_string($id) || is_int($id)) ? trim((string)$id) : '';

    if (in_array($type, ['local', 'sage'], true) && preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $id)) {
        $key = $type . ':' . strtoupper($id);
    } else {
        $this->sendProductClickResponse(
            ['success' => false, 'message' => 'Identifiant de produit invalide.'],
            400
        );
        return;
    }

    try {
        $count = $this->incrementProductClickCount($key);
    } catch (RuntimeException $e) {
        error_log($e->getMessage());
        $this->sendProductClickResponse(
            ['success' => false, 'message' => 'Impossible d’enregistrer le clic sur le produit.'],
            500
        );
        return;
    }

    $this->sendProductClickResponse(['success' => true, 'count' => $count]);
}

private function getMostUsedSageProductsSearch(?string $usagePath = null): ?array
{
    $usagePath = $usagePath ?? (
        dirname(__DIR__, 2)
        . DIRECTORY_SEPARATOR . 'controllers'
        . DIRECTORY_SEPARATOR . 'json'
        . DIRECTORY_SEPARATOR . 'sage'
        . DIRECTORY_SEPARATOR . 'usage.json'
    );
    if (!is_file($usagePath)) {
        return null;
    }

    $usageFile = @fopen($usagePath, 'rb');
    if ($usageFile === false) {
        error_log('Impossible de lire le journal d’utilisation Sage : ' . $usagePath);
        return null;
    }
    if (!flock($usageFile, LOCK_SH)) {
        fclose($usageFile);
        error_log('Impossible de verrouiller le journal d’utilisation Sage : ' . $usagePath);
        return null;
    }

    $contents = stream_get_contents($usageFile);
    flock($usageFile, LOCK_UN);
    fclose($usageFile);

    if ($contents === false) {
        error_log('Impossible de lire le contenu du journal Sage : ' . $usagePath);
        return null;
    }

    $usageData = json_decode($contents, true);
    if (!is_array($usageData) || !isset($usageData['queries']) || !is_array($usageData['queries'])) {
        error_log('Journal d’utilisation Sage JSON invalide : ' . $usagePath);
        return null;
    }

    $mostUsedSearch = null;
    $highestCount = 0;
    $mostRecentUse = 0;
    foreach ($usageData['queries'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }

        $categories = $entry['categories'] ?? [];
        $themes = $entry['themes'] ?? [];
        $colors = $entry['colors'] ?? [];
        $query = trim((string)($entry['query'] ?? ''));
        if (
            !is_array($categories)
            || !is_array($themes)
            || !is_array($colors)
        ) {
            continue;
        }

        $categories = array_values(array_filter($categories, 'is_string'));
        $themes = array_values(array_filter($themes, 'is_string'));
        $colors = array_values(array_filter($colors, 'is_string'));
        $hasSearchCriteria = $query !== ''
            || $categories !== []
            || $themes !== []
            || $colors !== [];
        $count = (int)($entry['count'] ?? 0);
        $lastUsedAt = strtotime((string)($entry['lastUsedAt'] ?? '')) ?: 0;
        if (!$hasSearchCriteria || $count < 1) {
            continue;
        }

        if ($count > $highestCount || ($count === $highestCount && $lastUsedAt > $mostRecentUse)) {
            $highestCount = $count;
            $mostRecentUse = $lastUsedAt;
            $mostUsedSearch = [
                'categories' => $categories,
                'themes' => $themes,
                'colors' => $colors,
                'query' => $query,
                'cacheFile' => $entry['cacheFile'] ?? null
            ];
        }
    }

    return $mostUsedSearch;
}

private function logSageProductsUsage(
    array $categories,
    array $themes,
    array $colors,
    string $query,
    int $page
): void {
    $sageDirectory = dirname(__DIR__, 2)
        . DIRECTORY_SEPARATOR . 'controllers'
        . DIRECTORY_SEPARATOR . 'json'
        . DIRECTORY_SEPARATOR . 'sage';
    if (!is_dir($sageDirectory) && !@mkdir($sageDirectory, 0755, true) && !is_dir($sageDirectory)) {
        error_log('Impossible de créer le répertoire du journal Sage : ' . $sageDirectory);
        return;
    }

    $normalizeValues = static function (array $values): array {
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn($value) => trim((string)$value), $values),
            static fn($value) => $value !== ''
        )));
        sort($normalized, SORT_STRING);
        return $normalized;
    };

    $filters = [
        'categories' => $normalizeValues($categories),
        'themes' => $normalizeValues($themes),
        'colors' => $normalizeValues($colors),
        'query' => trim($query)
    ];
    $searchKey = hash('sha256', serialize($filters));
    $usagePath = $sageDirectory . DIRECTORY_SEPARATOR . 'usage.json';
    $usageFile = @fopen($usagePath, 'c+b');
    if ($usageFile === false) {
        error_log('Impossible d’ouvrir le journal d’utilisation Sage : ' . $usagePath);
        return;
    }
    if (!flock($usageFile, LOCK_EX)) {
        fclose($usageFile);
        error_log('Impossible de verrouiller le journal d’utilisation Sage : ' . $usagePath);
        return;
    }

    rewind($usageFile);
    $contents = stream_get_contents($usageFile);
    $usageData = $contents === false || trim($contents) === ''
        ? ['version' => 1, 'queries' => []]
        : json_decode($contents, true);
    if (
        !is_array($usageData)
        || !isset($usageData['queries'])
        || !is_array($usageData['queries'])
    ) {
        error_log('Journal d’utilisation Sage JSON invalide; il sera recréé : ' . $usagePath);
        $usageData = ['version' => 1, 'queries' => []];
    }

    $now = time();
    $timestamp = gmdate('c', $now);
    $previousEntry = $usageData['queries'][$searchKey] ?? null;
    $usageData['queries'][$searchKey] = [
        'categories' => $filters['categories'],
        'themes' => $filters['themes'],
        'colors' => $filters['colors'],
        'query' => $filters['query'],
        'count' => is_array($previousEntry) ? (int)($previousEntry['count'] ?? 0) + 1 : 1,
        'firstUsedAt' => is_array($previousEntry)
            ? ($previousEntry['firstUsedAt'] ?? $timestamp)
            : $timestamp,
        'lastUsedAt' => $timestamp,
        'lastPage' => $page
    ];
    if (
        is_array($previousEntry)
        && isset($previousEntry['cacheFile'])
        && preg_match('/\A[a-f0-9]{64}\.json\z/i', (string)$previousEntry['cacheFile'])
    ) {
        $usageData['queries'][$searchKey]['cacheFile'] = $previousEntry['cacheFile'];
    }

    $json = json_encode(
        $usageData,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    if ($json === false) {
        error_log('Impossible d’encoder le journal Sage : ' . json_last_error_msg());
        flock($usageFile, LOCK_UN);
        fclose($usageFile);
        return;
    }

    $writeSucceeded = ftruncate($usageFile, 0) && rewind($usageFile);
    $written = 0;
    $contentLength = strlen($json);
    while ($writeSucceeded && $written < $contentLength) {
        $bytesWritten = fwrite($usageFile, substr($json, $written));
        if ($bytesWritten === false || $bytesWritten === 0) {
            $writeSucceeded = false;
            break;
        }
        $written += $bytesWritten;
    }
    if ($writeSucceeded) {
        $writeSucceeded = fflush($usageFile);
    }

    flock($usageFile, LOCK_UN);
    fclose($usageFile);
    if (!$writeSucceeded) {
        error_log('Échec de l’écriture du journal Sage : ' . $usagePath);
    }
}


private function normalizeSageSearchFilters(array $filters): array
{
    $booleanFields = [
        'itemNumExact', 'hideExpiredPrice', 'verify', 'recyclable',
        'environmentallyFriendly', 'newProduct', 'UnionShop', 'allAudiences',
        'endUserOnly', 'popular', 'fresh', 'timely', 'includeRush',
        'applyPsSearchRestrictions', 'applyPsPriceAdjustments'
    ];
    $integerFields = [
        'quantity', 'prodTime', 'suppId', 'thumbPicRes',
        'maxTotalItems', 'startNum', 'maxRecs'
    ];
    $numberFields = ['priceLow', 'priceHigh'];
    $stringFields = [
        'keywords', 'spc', 'itemNum', 'name', 'esg', 'madeIn',
        'prefGroups', 'lineName', 'siteCountry', 'updatedSince',
        'sort', 'extraReturnFields', 'ref'
    ];
    $allowedFields = array_merge($booleanFields, $integerFields, $numberFields, $stringFields);
    $normalized = [];

    foreach ($filters as $field => $value) {
        if (!is_string($field) || !in_array($field, $allowedFields, true)) {
            throw new \InvalidArgumentException('Un filtre SAGE n’est pas reconnu.');
        }

        if ($field === 'extraReturnFields' && is_array($value)) {
            foreach ($value as $extraField) {
                if (!is_string($extraField)) {
                    throw new \InvalidArgumentException('Les champs supplémentaires SAGE sont invalides.');
                }
            }
            $value = implode(',', $value);
        }

        if (in_array($field, $booleanFields, true)) {
            if (!is_bool($value) && !is_scalar($value)) {
                throw new \InvalidArgumentException('Une option booléenne SAGE est invalide.');
            }
            $booleanValue = is_bool($value)
                ? $value
                : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($booleanValue === null) {
                throw new \InvalidArgumentException('Une option booléenne SAGE est invalide.');
            }
            $normalized[$field] = $booleanValue;
            continue;
        }

        if (in_array($field, $integerFields, true)) {
            if (!is_scalar($value)) {
                throw new \InvalidArgumentException('Un nombre entier SAGE est invalide.');
            }
            $integerValue = filter_var($value, FILTER_VALIDATE_INT);
            if ($integerValue === false) {
                throw new \InvalidArgumentException('Un nombre entier SAGE est invalide.');
            }
            $normalized[$field] = $integerValue;
            continue;
        }

        if (in_array($field, $numberFields, true)) {
            if (!is_scalar($value) || !is_numeric($value) || (float)$value < 0) {
                throw new \InvalidArgumentException('Un prix SAGE est invalide.');
            }
            $normalized[$field] = (float)$value;
            continue;
        }

        if (!is_string($value)) {
            throw new \InvalidArgumentException('Un filtre texte SAGE doit être une chaîne.');
        }
        $value = trim($value);
        if (strlen($value) > 1000 || ($field === 'ref' && strlen($value) > 15)) {
            throw new \InvalidArgumentException('Un filtre texte SAGE dépasse la longueur permise.');
        }
        if ($value !== '' || $field === 'extraReturnFields') {
            $normalized[$field] = $value;
        }
    }

    foreach (['quantity', 'suppId', 'startNum', 'maxRecs'] as $field) {
        if (isset($normalized[$field]) && $normalized[$field] < 1) {
            throw new \InvalidArgumentException('Un nombre SAGE doit être supérieur à zéro.');
        }
    }
    if (isset($normalized['prodTime']) && $normalized['prodTime'] < 0) {
        throw new \InvalidArgumentException('Le délai de production SAGE ne peut être négatif.');
    }
    if (isset($normalized['maxTotalItems']) && (
        $normalized['maxTotalItems'] < 1 || $normalized['maxTotalItems'] > 50000
    )) {
        throw new \InvalidArgumentException('Le maximum de résultats SAGE doit être entre 1 et 50000.');
    }
    if (isset($normalized['maxRecs']) && $normalized['maxRecs'] > 50000) {
        throw new \InvalidArgumentException('Le nombre de résultats par page SAGE ne peut dépasser 50000.');
    }
    if (isset($normalized['startNum']) !== isset($normalized['maxRecs'])) {
        throw new \InvalidArgumentException('Les filtres startNum et maxRecs doivent être fournis ensemble.');
    }
    if (
        isset($normalized['priceLow'], $normalized['priceHigh'])
        && $normalized['priceLow'] > $normalized['priceHigh']
    ) {
        throw new \InvalidArgumentException('Le prix minimum SAGE dépasse le prix maximum.');
    }
    if (isset($normalized['sort']) && !in_array(
        strtoupper($normalized['sort']),
        ['PRICE', 'PRICEHIGHLOW', 'BESTMATCH', 'POPULARITY', 'PREFGROUP'],
        true
    )) {
        throw new \InvalidArgumentException('Le tri SAGE demandé n’est pas valide.');
    }
    if (isset($normalized['sort'])) {
        $normalized['sort'] = strtoupper($normalized['sort']);
    }
    if (isset($normalized['thumbPicRes']) && !in_array(
        $normalized['thumbPicRes'],
        [100, 150, 200, 300, 1800],
        true
    )) {
        throw new \InvalidArgumentException('La résolution d’image SAGE demandée n’est pas valide.');
    }
    if (isset($normalized['extraReturnFields'])) {
        $extraFields = array_filter(array_map('trim', explode(',', strtoupper($normalized['extraReturnFields']))));
        $validExtraFields = [
            'ITEMNUM', 'CATEGORY', 'DESCRIPTION', 'COLORS', 'THEMES',
            'NET', 'SUPPID', 'LINE', 'SUPPLIER', 'PREFGROUPS', 'PRODTIME'
        ];
        if (array_diff($extraFields, $validExtraFields) !== []) {
            throw new \InvalidArgumentException('Un champ de réponse supplémentaire SAGE est invalide.');
        }
        $normalized['extraReturnFields'] = implode(',', array_unique($extraFields));
    }
    foreach (['madeIn', 'siteCountry'] as $field) {
        if (isset($normalized[$field]) && !preg_match('/\A[A-Za-z]{2}\z/', $normalized[$field])) {
            throw new \InvalidArgumentException('Un code de pays SAGE doit contenir deux lettres.');
        }
    }
    if (isset($normalized['updatedSince']) && (
        !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z\z/', $normalized['updatedSince'])
        || strtotime($normalized['updatedSince']) === false
    )) {
        throw new \InvalidArgumentException('La date SAGE doit être au format ISO 8601 UTC.');
    }

    return $normalized;
}

private function getCadToUsdRate(): float
{
    $ch = curl_init('https://api.frankfurter.dev/v2/rate/cad/usd');
    if ($ch === false) {
        throw new \RuntimeException('Impossible de préparer la récupération du taux CAD vers USD.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json']
    ]);

    $response = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($response === false) {
        error_log('Erreur de récupération du taux CAD vers USD : ' . $error);
        throw new \RuntimeException('Impossible de récupérer le taux de change CAD vers USD.');
    }
    if ($httpCode !== 200) {
        error_log('Le service de taux CAD vers USD a répondu HTTP ' . $httpCode . '.');
        throw new \RuntimeException('Impossible de récupérer le taux de change CAD vers USD.');
    }

    $rateData = json_decode($response, true);
    if (
        !is_array($rateData)
        || ($rateData['base'] ?? null) !== 'CAD'
        || ($rateData['quote'] ?? null) !== 'USD'
        || !isset($rateData['date'])
        || !is_string($rateData['date'])
        || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $rateData['date'])
        || !isset($rateData['rate'])
        || !is_numeric($rateData['rate'])
        || (float)$rateData['rate'] <= 0
    ) {
        error_log('Réponse invalide du service de taux CAD vers USD.');
        throw new \RuntimeException('Le taux de change CAD vers USD reçu est invalide.');
    }

    return (float)$rateData['rate'];
}

public function getSageProducts($page = 1, $query = '', $categories = [], $themes = [], $colors = [], $filters = [], $catalogId = null, bool $logUsage = true)
{
    $catalogIds = (new ProductCatalogs())->parseVisibleCatalogIds($catalogId);

    $categoriesArray = is_array($categories) ? $categories : explode(',', (string)$categories);
    $categoriesList = array_values(array_filter(array_map('trim', $categoriesArray)));
    $themesArray = is_array($themes) ? $themes : explode(',', (string)$themes);
    $themesList = array_values(array_filter(array_map('trim', $themesArray)));
    $colorsArray = is_array($colors) ? $colors : explode(',', (string)$colors);
    $colorsList = array_values(array_filter(array_map('trim', $colorsArray)));
    $cleanQuery = trim((string)$query);
    $filters = $this->normalizeSageSearchFilters(is_array($filters) ? $filters : []);
    if (array_key_exists('priceLow', $filters) || array_key_exists('priceHigh', $filters)) {
        $cadToUsdRate = $this->getCadToUsdRate();
        foreach (['priceLow', 'priceHigh'] as $priceField) {
            if (array_key_exists($priceField, $filters)) {
                $filters[$priceField] = round($filters[$priceField] * $cadToUsdRate, 6);
            }
        }
    }
    $host = strtolower(trim((string)(parse_url(
        'http://' . ($_SERVER['HTTP_HOST'] ?? ''),
        PHP_URL_HOST
    ) ?: ''), '[]'));
    $isLocalHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
        || preg_match('/\.(?:localhost|local|test)$/', $host) === 1;

    $usedMostPopularSearch = false;
    if (
        $categoriesList === []
        && $themesList === []
        && $colorsList === []
        && $cleanQuery === ''
        && $filters === []
        && $catalogIds === []
    ) {
        $mostUsedSearch = $this->getMostUsedSageProductsSearch();
        if ($mostUsedSearch !== null) {
            $categoriesList = $mostUsedSearch['categories'];
            $themesList = $mostUsedSearch['themes'];
            $colorsList = $mostUsedSearch['colors'];
            $cleanQuery = $mostUsedSearch['query'];
            $usedMostPopularSearch = true;
        }
    }

    $auth = [
        "acctId"  => getenv('SAGE_ACCT_ID')  ?: ($_ENV['SAGE_ACCT_ID']  ?? '272296'),
        "loginId" => getenv('SAGE_LOGIN_ID') ?: ($_ENV['SAGE_LOGIN_ID'] ?? 'System'),
        "key"     => getenv('SAGE_AUTH_KEY') ?: ($_ENV['SAGE_AUTH_KEY'] ?? 'ff2a459cc459f1acbec11268a1e24c57')
    ];
    $rawSearchPayload = [
        'sort' => $filters['sort'] ?? 'BESTMATCH',
        'verify' => $filters['verify'] ?? true,
        'endUserOnly' => $filters['endUserOnly'] ?? true,
        'thumbPicRes' => $filters['thumbPicRes'] ?? 150,
        'extraReturnFields' => $filters['extraReturnFields'] ?? 'COLORS',
        'maxTotalItems' => $filters['maxTotalItems'] ?? 1000,
        'quickSearch' => $cleanQuery,
        'categories' => implode(',', $categoriesList)
    ];
    $themesString = implode(',', $themesList);
    $colorsString = implode(',', $colorsList);
    if ($themesString !== '') {
        $rawSearchPayload['themes'] = $themesString;
    }
    if ($colorsString !== '') {
        $rawSearchPayload['colors'] = $colorsString;
    }
    foreach ($filters as $field => $value) {
        if (!in_array($field, ['ref', 'sort', 'verify', 'endUserOnly', 'extraReturnFields', 'maxTotalItems'], true)) {
            $rawSearchPayload[$field] = $value;
        }
    }
    if (isset($filters['extraReturnFields'])) {
        if ($filters['extraReturnFields'] === '') {
            unset($rawSearchPayload['extraReturnFields']);
        } else {
            $rawSearchPayload['extraReturnFields'] = $filters['extraReturnFields'];
        }
    }

    $rawRequestData = [
        'serviceId' => 103,
        'apiVer' => 130,
        'auth' => $auth,
        'endBuyerSearch' => true,
        'search' => $rawSearchPayload
    ];
    if (!empty($filters['ref'])) {
        $rawRequestData['ref'] = $filters['ref'];
    }

    if ($catalogIds !== []) {
        $this->outputCatalogSageProducts($catalogIds, $rawRequestData, $isLocalHost);
    }

    $rawCachePath = $this->getSageProductsCachePath($rawRequestData);
    $cachedResponse = $this->readSageProductsCache($rawCachePath, $isLocalHost);
    if ($cachedResponse === null && $usedMostPopularSearch) {
        $cacheFile = $mostUsedSearch['cacheFile'] ?? '';
        if (is_string($cacheFile) && preg_match('/\A[a-f0-9]{64}\.json\z/i', $cacheFile)) {
            $sageDirectory = dirname(__DIR__, 2)
                . DIRECTORY_SEPARATOR . 'controllers'
                . DIRECTORY_SEPARATOR . 'json'
                . DIRECTORY_SEPARATOR . 'sage';
            $cachedResponse = $this->readSageProductsCache(
                $sageDirectory . DIRECTORY_SEPARATOR . $cacheFile,
                $isLocalHost
            );
            if ($cachedResponse !== null) {
                $this->writeSageProductsCache($rawCachePath, $cachedResponse);
            }
        }
    }
    if ($cachedResponse !== null) {
        $cachedJson = json_encode(
            $cachedResponse,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        if ($cachedJson !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo $cachedJson;
            exit;
        }
        error_log('Impossible de sérialiser la réponse du cache Sage : ' . json_last_error_msg());
    }

    $translatedCategories = [];
    foreach ($categoriesList as $category) {
        $translatedCategories[] = $this->isEnglishSageCategory($category)
            ? $category
            : $this->translateToEnglish($category);
    }
    $translatedColors = [];
    foreach ($colorsList as $color) {
        $translatedColors[] = $this->translateToEnglish($color);
    }
    $searchPayload = $rawSearchPayload;
    $searchPayload['quickSearch'] = $cleanQuery !== '' ? $this->translateToEnglish($cleanQuery) : '';
    $searchPayload['categories'] = implode(',', $translatedCategories);
    if ($translatedColors !== []) {
        $searchPayload['colors'] = implode(',', $translatedColors);
    }
    foreach (['keywords', 'name'] as $field) {
        if (!empty($searchPayload[$field])) {
            $searchPayload[$field] = $this->translateToEnglish($searchPayload[$field]);
        }
    }

    $data = [
        'serviceId' => 103,
        'apiVer' => 130,
        'auth' => $auth,
        'endBuyerSearch' => true,
        'search' => $searchPayload
    ];
    if (!empty($filters['ref'])) {
        $data['ref'] = $filters['ref'];
    }

    if ($logUsage && !$usedMostPopularSearch && (
        $categoriesList !== []
        || $themesList !== []
        || $colorsList !== []
        || $cleanQuery !== ''
    )) {
        $this->logSageProductsUsage(
            $categoriesList,
            $themesList,
            $colorsList,
            $cleanQuery,
            max(1, (int)$page)
        );
    }

    $cachePath = $this->getSageProductsCachePath($data);
    $cachedResponse = $this->readSageProductsCache($cachePath, $isLocalHost);
    if ($cachedResponse !== null) {
        $this->writeSageProductsCache($rawCachePath, $cachedResponse);
        $cachedJson = json_encode(
            $cachedResponse,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        if ($cachedJson !== false) {
            header('Content-Type: application/json; charset=utf-8');
            echo $cachedJson;
            exit;
        }
        error_log('Impossible de sérialiser la réponse du cache Sage : ' . json_last_error_msg());
    }

    $fallbackCachePaths = [$cachePath, $rawCachePath];
    if ($usedMostPopularSearch) {
        $cacheFile = $mostUsedSearch['cacheFile'] ?? '';
        if (is_string($cacheFile) && preg_match('/\A[a-f0-9]{64}\.json\z/i', $cacheFile)) {
            $sageDirectory = dirname(__DIR__, 2)
                . DIRECTORY_SEPARATOR . 'controllers'
                . DIRECTORY_SEPARATOR . 'json'
                . DIRECTORY_SEPARATOR . 'sage';
            $fallbackCachePaths[] = $sageDirectory . DIRECTORY_SEPARATOR . $cacheFile;
        }
    }

    $jsonData = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($jsonData === false) {
        error_log('Impossible d’encoder la requête Sage : ' . json_last_error_msg());
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Impossible de préparer la recherche Sage.']);
        exit;
    }

    $url = 'https://www.promoplace.com/ws/ws.dll/ConnectAPI';
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Content-Length: ' . strlen($jsonData)
    ]);

    $response = curl_exec($ch);
    $error = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($error) {
        $fallbackResponse = $this->findSageProductsCacheFallback($fallbackCachePaths);
        if ($fallbackResponse !== null) {
            $fallbackJson = json_encode(
                $fallbackResponse,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
            if ($fallbackJson !== false) {
                header('Content-Type: application/json; charset=utf-8');
                echo $fallbackJson;
                exit;
            }
            error_log('Impossible de sérialiser le cache Sage de secours : ' . json_last_error_msg());
        }

        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Erreur lors de la connexion au service Sage.']);
        exit;
    }

    $responseData = is_string($response) ? json_decode($response, true) : null;
    $hasValidResponse = (
        $httpCode === 200
        && is_array($responseData)
        && !empty($responseData['ok'])
        && isset($responseData['products'])
        && is_array($responseData['products'])
    );
    if ($hasValidResponse) {
        $this->writeSageProductsCache($cachePath, $responseData);
        $this->writeSageProductsCache($rawCachePath, $responseData);
    } else {
        $fallbackResponse = $this->findSageProductsCacheFallback($fallbackCachePaths);
        if ($fallbackResponse !== null) {
            $fallbackJson = json_encode(
                $fallbackResponse,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
            if ($fallbackJson !== false) {
                header('Content-Type: application/json; charset=utf-8');
                echo $fallbackJson;
                exit;
            }
            error_log('Impossible de sérialiser le cache Sage de secours : ' . json_last_error_msg());
        }
    }

    header('Content-Type: application/json; charset=utf-8');
    echo $response;
    exit;
}

private function outputCatalogSageProducts(array $catalogIds, array $request, bool $isLocalHost): void
{
    $spcs = (new ProductCatalogs())->getSageSpcs($catalogIds);
    $products = [];
    $specifiedSpc = trim((string)($request['search']['spc'] ?? ''));
    foreach ($spcs as $spc) {
        if ($specifiedSpc !== '' && strcasecmp($specifiedSpc, $spc) !== 0) {
            continue;
        }
        $itemRequest = $request;
        $itemRequest['search']['spc'] = $spc;
        unset($itemRequest['search']['startNum'], $itemRequest['search']['maxRecs']);
        $cachePath = $this->getSageProductsCachePath($itemRequest);
        $response = $this->readSageProductsCache($cachePath, $isLocalHost);
        if ($response === null) {
            $search = &$itemRequest['search'];
            $search['quickSearch'] = $search['quickSearch'] !== '' ? $this->translateToEnglish($search['quickSearch']) : '';
            if ($search['categories'] !== '') {
                $search['categories'] = implode(',', array_map(function ($category) {
                    return $this->isEnglishSageCategory($category) ? $category : $this->translateToEnglish($category);
                }, explode(',', $search['categories'])));
            }
            if (!empty($search['colors'])) {
                $search['colors'] = implode(',', array_map([$this, 'translateToEnglish'], explode(',', $search['colors'])));
            }
            foreach (['keywords', 'name'] as $field) {
                if (!empty($search[$field])) {
                    $search[$field] = $this->translateToEnglish($search[$field]);
                }
            }
            unset($search);
            $json = json_encode($itemRequest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new RuntimeException('Impossible de préparer la recherche Sage du catalogue.');
            }
            $ch = curl_init('https://www.promoplace.com/ws/ws.dll/ConnectAPI');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json']
            ]);
            $rawResponse = curl_exec($ch);
            $error = curl_error($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $response = is_string($rawResponse) ? json_decode($rawResponse, true) : null;
            if ($error || $httpCode !== 200 || !is_array($response) || empty($response['ok']) || !isset($response['products']) || !is_array($response['products'])) {
                error_log('Recherche Sage de catalogue échouée pour le SPC ' . $spc . ' : HTTP ' . $httpCode . ' ' . $error);
                throw new RuntimeException('Impossible de charger les produits Sage du catalogue.');
            }
            $this->writeSageProductsCache($cachePath, $response);
        }
        foreach ($response['products'] as $product) {
            if (isset($product['spc']) && strcasecmp(trim((string)$product['spc']), $spc) === 0) {
                $products[strtolower($spc)] = $product;
            }
        }
    }

    $json = json_encode(['ok' => true, 'products' => array_values($products)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if ($json === false) {
        error_log('Impossible de sérialiser la liste Sage filtrée par catalogue : ' . json_last_error_msg());
        throw new RuntimeException('Impossible de préparer la liste Sage du catalogue.');
    }

    header('Content-Type: application/json; charset=utf-8');
    echo $json;
    exit;
}

public function getSageProductDetailsBySpc($spc, $returnData = false)
{
    if (!$returnData) {
        header('Content-Type: application/json; charset=utf-8');
    }

    try {
        $spc = trim((string)$spc);
        if ($spc === '') {
            if ($returnData) {
                throw new \InvalidArgumentException('Paramètre SPC manquant ou invalide');
            }
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Paramètre SPC manquant ou invalide']);
            exit;
        }

        $profile = new Profile();
        $userId = $profile->getUserInfo_id();
        $isAdmin = false;
        if ($userId !== null) {
            $dbConnection = new Connection();
            $pdo = $dbConnection->getPDO();
            $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
            $stmtRole->execute([$userId]);
            $isAdmin = in_array((int)$stmtRole->fetchColumn(), [1, 2], true);
        }

        $url = "https://www.promoplace.com/ws/ws.dll/ConnectAPI";
        $auth = [
            "acctId"  => getenv('SAGE_ACCT_ID')  ?: ($_ENV['SAGE_ACCT_ID']  ?? '272296'),
            "loginId" => getenv('SAGE_LOGIN_ID') ?: ($_ENV['SAGE_LOGIN_ID'] ?? 'System'),
            "key"     => getenv('SAGE_AUTH_KEY') ?: ($_ENV['SAGE_AUTH_KEY'] ?? 'ff2a459cc459f1acbec11268a1e24c57')
        ];

        $lookupData = [
            "serviceId" => 103,
            "apiVer"    => 130,
            "auth"      => $auth,
            "search"    => [
                "sort"              => "POPULARITY",
                "verify"            => 1,
                "extraReturnFields" => "COLORS",
                "quickSearch"       => $spc,
                "categories"        => ""
            ]
        ];

        $lookupJson = json_encode($lookupData);
        $lookupHandle = curl_init($url);
        curl_setopt($lookupHandle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($lookupHandle, CURLOPT_POST, true);
        curl_setopt($lookupHandle, CURLOPT_POSTFIELDS, $lookupJson);
        curl_setopt($lookupHandle, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($lookupJson)
        ]);

        $lookupResponse = curl_exec($lookupHandle);
        $lookupError = curl_error($lookupHandle);
        $lookupHttpCode = curl_getinfo($lookupHandle, CURLINFO_HTTP_CODE);
        curl_close($lookupHandle);

        if ($lookupError) {
            if ($returnData) {
                throw new \RuntimeException('Erreur cURL lors de la recherche du SPC : ' . $lookupError);
            }
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Erreur cURL lors de la recherche du SPC : ' . $lookupError]);
            exit;
        }

        if ($lookupHttpCode !== 200) {
            if ($returnData) {
                throw new \RuntimeException("Erreur API Sage lors de la recherche du SPC (HTTP $lookupHttpCode)");
            }
            http_response_code($lookupHttpCode);
            echo json_encode(['success' => false, 'error' => "Erreur API Sage lors de la recherche du SPC (HTTP $lookupHttpCode)"]);
            exit;
        }

        $lookupData = json_decode($lookupResponse, true);
        if (!is_array($lookupData) || !isset($lookupData['products']) || !is_array($lookupData['products'])) {
            if ($returnData) {
                throw new \RuntimeException('Réponse Sage invalide lors de la recherche du SPC');
            }
            http_response_code(502);
            echo json_encode(['success' => false, 'error' => 'Réponse Sage invalide lors de la recherche du SPC']);
            exit;
        }

        $eid = null;
        foreach ($lookupData['products'] as $candidate) {
            if (
                isset($candidate['spc'], $candidate['prodEId'])
                && strcasecmp(trim((string)$candidate['spc']), $spc) === 0
            ) {
                $eid = $candidate['prodEId'];
                break;
            }
        }

        if ($eid === null || $eid === '') {
            if ($returnData) {
                throw new \RuntimeException('Aucun produit Sage ne correspond à ce SPC');
            }
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Aucun produit Sage ne correspond à ce SPC']);
            exit;
        }

        $data = [
            "serviceId" => 105,
            "apiVer"    => 130,
            "auth"      => $auth,
            "prodEId"   => $eid,
            "includeSuppInfo" => $isAdmin ? 1 : 0
        ];

        $jsonData = json_encode($data);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($jsonData)
        ]);

        $response = curl_exec($ch);
        $error    = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        if ($error) {
            if ($returnData) {
                throw new \RuntimeException('Erreur cURL : ' . $error);
            }
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Erreur cURL : ' . $error]);
            exit;
        }

        if ($httpCode !== 200) {
            if ($returnData) {
                throw new \RuntimeException("Erreur API Sage (HTTP $httpCode)");
            }
            http_response_code($httpCode);
            echo json_encode(['success' => false, 'error' => "Erreur API Sage (HTTP $httpCode)"]);
            exit;
        }

        // Décoder la réponse JSON de Sage
        $responseData = json_decode($response, true);
        if (!is_array($responseData) || !isset($responseData['product']) || !is_array($responseData['product'])) {
            if ($returnData) {
                throw new \RuntimeException('Réponse Sage invalide lors du chargement du produit');
            }
            http_response_code(502);
            echo json_encode(['success' => false, 'error' => 'Réponse Sage invalide lors du chargement du produit']);
            exit;
        }
        $product = $responseData['product'];

        // Récupérer le nom
        $name = $product['prName'] ?? '';
        $description = $product['description'] ?? '';
        // Récupérer les chaînes
        $colorsString = $product['colors'] ?? '';
        $categoriesString = $product['categories'] ?? $product['category'] ?? '';

        // Traduction et conversion sécurisée
        $translatedColors = !empty($colorsString) ? $colorsString : '';
        $colorsArray = !empty($translatedColors) 
            ? array_map('trim', explode(',', $translatedColors)) 
            : [];

        $translatedCategories = !empty($categoriesString) ? $categoriesString : '';
        $categoriesArray = !empty($translatedCategories) 
            ? array_map('trim', explode(',', $translatedCategories)) 
            : [];

        // Extraction des images par couleur depuis 'pics'
        $colorImages = [];
        $pics = $product['pics'] ?? [];

        foreach ($pics as $pic) {
            if (!empty($pic['caption']) && !empty($pic['url'])) {
                $captionTrimmed = trim($pic['caption']);
                $colorName = $captionTrimmed;
                $colorImages[$colorName] = $pic['url'];
            }
        }

        $pricingCurrency = strtoupper(trim((string)($product['currency'] ?? '')));
        $pricingPrices = is_array($product['prc'] ?? null) ? $product['prc'] : [];
        $netPrices = is_array($product['net'] ?? null) ? $product['net'] : [];
        $additionalChargeFields = [
            'setupChg' => 'setupChgCode',
            'repeatSetupChg' => 'repeatSetupChgCode',
            'screenChg' => 'screenChgCode',
            'plateChg' => 'plateChgCode',
            'dieChg' => 'dieChgCode',
            'toolingChg' => 'toolingChgCode',
            'addClrChg' => 'addClrChgCode',
            'addClrRunChg' => 'addClrRunChgCode'
        ];
        $rawAdditionalCharges = [];
        $rawChargeCodes = [];
        if ($isAdmin) {
            foreach ($additionalChargeFields as $chargeField => $codeField) {
                if (array_key_exists($chargeField, $product)) {
                    $rawAdditionalCharges[$chargeField] = $product[$chargeField];
                }
                if (array_key_exists($codeField, $product)) {
                    $rawChargeCodes[$chargeField] = $product[$codeField];
                }
            }
        }
        $conversionRate = 1.0;
        if ($pricingPrices !== [] || ($isAdmin && ($netPrices !== [] || $rawAdditionalCharges !== []))) {
            if ($pricingCurrency === 'USD') {
                $conversionRate = 1 / $this->getCadToUsdRate();
            } elseif ($pricingCurrency !== 'CAD') {
                throw new \RuntimeException('La devise des prix Sage est manquante ou non prise en charge.');
            }
        }
        $convertPricesToCad = static function (array $prices) use ($conversionRate): array {
            return array_map(static function ($price) use ($conversionRate) {
                return is_numeric($price) ? round((float)$price * $conversionRate, 2) : $price;
            }, $prices);
        };
        $productDetailFields = [
            'decorationMethod',
            'imprintArea',
            'imprintLoc',
            'secondImprintArea',
            'secondImprintLoc',
            'priceIncludes',
            'prodTime'
        ];

        // Ne transmettre au navigateur que les champs utilisés par la fiche produit.
        $safeProduct = [
            'name'        => $name,
            'colors'      => $colorsArray,
            'categories'  => $categoriesArray,
            'colorImages' => $colorImages,
            'imgUrl'      => $pics[0]['url'] ?? "",
            'description' => $description,
            'spc'         => $spc,
            'sku'          => $spc,
            'id'           => $spc,
            'pricing'      => [
                'quantities' => is_array($product['qty'] ?? null) ? $product['qty'] : [],
                'prices'     => $convertPricesToCad($pricingPrices),
                'currency'   => 'CAD'
            ]
        ];

        if ($isAdmin) {
            $adminDetails = [];
            $adminProductDetails = [];
            foreach ($productDetailFields as $detailField) {
                if (array_key_exists($detailField, $product)) {
                    $adminProductDetails[$detailField] = $product[$detailField];
                }
            }
            if ($adminProductDetails !== []) {
                $adminDetails['productDetails'] = $adminProductDetails;
            }
            if ($netPrices !== []) {
                $adminDetails['netPrices'] = $convertPricesToCad($netPrices);
            }
            if (!empty($product['supplier']['coName'])) {
                $adminDetails['supplierName'] = $product['supplier']['coName'];
            }
            if ($rawAdditionalCharges !== []) {
                $adminChargeCodes = [];
                $adminCharges = ['currency' => 'CAD'];
                foreach ($rawAdditionalCharges as $chargeField => $chargeValue) {
                    $adminCharges[$chargeField] = is_array($chargeValue)
                        ? $convertPricesToCad($chargeValue)
                        : (is_numeric($chargeValue)
                            ? round((float)$chargeValue * $conversionRate, 2)
                            : $chargeValue);
                    if (array_key_exists($chargeField, $rawChargeCodes)) {
                        $adminChargeCodes[$chargeField] = $rawChargeCodes[$chargeField];
                    }
                }
                if ($adminChargeCodes !== []) {
                    $adminCharges['chargeCodes'] = $adminChargeCodes;
                }
                $adminDetails['additionalCharges'] = $adminCharges;
            }
            if ($adminDetails) {
                $safeProduct['adminDetails'] = $adminDetails;
            }
        }

        $result = [
            'success' => true,
            'product' => $safeProduct
        ];
        if ($isAdmin) {
            $catalogs = new ProductCatalogs();
            $safeProduct['catalogIds'] = $catalogs->getCatalogIds('sage', $spc);
            $result['catalogs'] = $catalogs->getVisibleCatalogs();
        }
        $result['product'] = $safeProduct;
        if ($returnData) {
            return $result;
        }

        echo json_encode($result);
        exit;

    } catch (\Throwable $e) {
        if ($returnData) {
            throw $e;
        }
        http_response_code(500);
        echo json_encode([
            'success' => false, 
            'error'   => 'Erreur interne PHP : ' . $e->getMessage()
        ]);
        exit;
    }
}

public function getPublicProductMetadata($pid, $sku)
{
    if ($pid === null && (!is_string($sku) || trim($sku) === '')) {
        return null;
    }

    $dbConnection = new Connection();
    $pdo = $dbConnection->getPDO();

    if ($pid !== null) {
        $stmt = $pdo->prepare('SELECT sku, name, description, imgNames FROM products WHERE id = ? AND active = 1');
        $stmt->execute([(int)$pid]);
    } else {
        $stmt = $pdo->prepare('SELECT sku, name, description, imgNames FROM products WHERE sku = ? AND active = 1');
        $stmt->execute([trim($sku)]);
    }

    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        return null;
    }

    $description = '';
    if (!empty($product['description'])) {
        $decodedDescription = base64_decode($product['description'], true);
        $description = $decodedDescription !== false ? $decodedDescription : $product['description'];
    }
    $description = trim(preg_replace('/\s+/', ' ', strip_tags((string)$description)));

    $imageNames = json_decode((string)($product['imgNames'] ?? ''), true);
    if (!is_array($imageNames)) {
        $imageNames = [];
    }
    $thumbnail = null;
    foreach ($imageNames as $imageName) {
        if (is_string($imageName) && strpos($imageName, 'thumbnail-1') !== false) {
            $thumbnail = $imageName;
            break;
        }
    }
    if ($thumbnail === null && isset($imageNames[0]) && is_string($imageNames[0])) {
        $thumbnail = $imageNames[0];
    }

    return [
        'sku' => (string)$product['sku'],
        'name' => (string)$product['name'],
        'description' => $description,
        'image' => $thumbnail
    ];
}

public function generateGoogleMerchantXML() {
    @ini_set('memory_limit', '512M');
    @set_time_limit(300);

    $feedLocation = __DIR__ . "/../../google-merchant.xml";
    $domain = !empty($this->rootPath) ? $this->rootPath : $_SERVER['HTTP_HOST'];

    try {
        $dbConnection = new Connection();
        $pdo = $dbConnection->getPDO();

        $pdo->exec("SET SESSION group_concat_max_len = 10000000;");

        $sql = "SELECT
                    P.id AS product_id, 
                    P.sku, 
                    P.name, 
                    P.description, 
                    P.imgNames, 
                    Supp.name AS supp_name,
                    c.categories,
                    v.variants
                FROM products AS P
                LEFT JOIN suppliers AS Supp ON P.supplierId = Supp.id
                LEFT JOIN (
                    SELECT pc.product_id, GROUP_CONCAT(DISTINCT Cat.name SEPARATOR ' > ') AS categories
                    FROM product_category AS pc
                    JOIN categories AS Cat ON pc.category_id = Cat.id
                    GROUP BY pc.product_id
                ) AS c ON P.id = c.product_id
                LEFT JOIN (
                    SELECT
                        pscp.product_id,
                        GROUP_CONCAT(
                            CONCAT_WS('~', pscp.id, IFNULL(Sz.name, ''), IFNULL(Cl.name, ''), pscp.price, pscp.stock)
                            SEPARATOR ';;'
                        ) AS variants
                    FROM product_size_color_price AS pscp
                    LEFT JOIN sizes AS Sz ON pscp.size_id = Sz.id
                    LEFT JOIN colors AS Cl ON pscp.color_id = Cl.id
                    GROUP BY pscp.product_id
                ) AS v ON P.id = v.product_id
                WHERE P.active = 1
                ORDER BY P.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute();

        $xmlHeader = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xmlHeader .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
        $xmlHeader .= '<channel>' . "\n";
        $xmlHeader .= '  <title>Produits personnalisables de La Boutique C de Caméléon conception</title>' . "\n";
        $xmlHeader .= '  <link>https://' . htmlspecialchars($domain) . '/cc</link>' . "\n";
        $xmlHeader .= '  <description>Fichier XML Complet contenant les produits personnalisables de La Boutique C de Caméléon conception</description>' . "\n";

        $xmlBody = '';

        while ($product = $stmt->fetch(PDO::FETCH_ASSOC)) {
            
            // --- CHARGEMENT DU TABLEAU GLOBAL DES IMAGES DU PRODUIT ---
            $rawImgNames = [];
            if (!empty($product['imgNames'])) {
                $decoded = is_array($product['imgNames']) ? $product['imgNames'] : json_decode($product['imgNames'], true);
                if (is_array($decoded)) {
                    $rawImgNames = $decoded;
                }
            }

            // --- DESCRIPTION ---
            $rawDesc = '';
            if (!empty($product['description'])) {
                $decoded = base64_decode($product['description'], true);
                $rawDesc = ($decoded !== false) ? $decoded : $product['description'];
            }
            $cleanDescription = htmlspecialchars(trim(strip_tags((string)$rawDesc)));

            // SKU Parent
            $baseSku = !empty($product['sku']) ? $product['sku'] : 'PROD_' . $product['product_id'];

            // --- TRAITEMENT DES VARIANTES (RÉDUITES PAR COULEUR UNIQUE) ---
            if (!empty($product['variants'])) {
                $variantItems = explode(';;', $product['variants']);
                $processedColors = [];

                foreach ($variantItems as $variantString) {
                    if (trim($variantString) === '') continue;

                    $parts = explode('~', $variantString);
                    if (count($parts) < 5) continue;

                    list($variantId, $size, $color, $price, $stock) = $parts;

                    $colorClean = trim($color);

                    // 1. DÉDOUBLONNAGE : UNE SEULE DÉCLINAISON PAR COULEUR UNIQUE (TAILLES IGNORÉES)
                    $colorKey = mb_strtolower($colorClean);
                    if (!empty($colorClean) && isset($processedColors[$colorKey])) {
                        continue;
                    }
                    if (!empty($colorClean)) {
                        $processedColors[$colorKey] = true;
                    }

                    // --- FILTRAGE ET MATCH STRICT DES IMAGES PAR COULEUR ---
                    $mainImage = '';
                    $additionalImages = [];
                    $colorImages = [];

                    if (!empty($colorClean)) {
                        // Regex stricte pour isoler les images correspondant à la couleur exacte
                        $escapedColor = preg_quote(mb_strtolower($colorClean), '/');
                        $colorPattern = preg_replace('/\s+/', '(\s|\+|\%20)', $escapedColor);
                        $regex = '/\b' . $colorPattern . '[\-_\.]/i';

                        foreach ($rawImgNames as $imgFileName) {
                            $decodedImgName = mb_strtolower(urldecode($imgFileName));
                            if (preg_match($regex, $decodedImgName)) {
                                $colorImages[] = $imgFileName;
                            }
                        }
                    }

                    // Fallback sur toutes les images si aucune spécifique à la couleur n'a été trouvée
                    $targetImages = !empty($colorImages) ? $colorImages : $rawImgNames;

                    if (!empty($targetImages)) {
                        $matchedIndex = null;
                        
                        // Recherche prioritaire de thumbnail-1 dans les images filtrées
                        foreach ($targetImages as $idx => $imgFileName) {
                            if (strpos(mb_strtolower($imgFileName), 'thumbnail-1') !== false) {
                                $matchedIndex = $idx;
                                break;
                            }
                        }

                        if ($matchedIndex === null) {
                            $matchedIndex = 0;
                        }

                        // Conversion garantie en .JPG
                        $mainImage = $this->ensureJpegUrl($product['sku'], $targetImages[$matchedIndex], $domain);

                        foreach ($targetImages as $idx => $imgFileName) {
                            if ($idx !== $matchedIndex) {
                                $additionalImages[] = $this->ensureJpegUrl($product['sku'], $imgFileName, $domain);
                            }
                        }
                    }

                    // --- PRIX ET STOCK ---
                    $numericPrice = floatval($price);
                    if ($numericPrice <= 0) {
                        $numericPrice = 1.00;
                    }

                    $itemPrice = number_format($numericPrice, 2, '.', '') . ' CAD';
                    $stockValue = ($stock === '-') ? '-' : intval($stock);
                    $availability = ($stockValue === '-' || $stockValue > 0) ? 'in_stock' : 'out_of_stock';
                    
                    // --- IDENTIFIANTS PAR COULEUR ---
                    $idParts = [$baseSku];
                    if ($colorClean !== '') {
                        $idParts[] = $colorClean;
                    } else {
                        $idParts[] = $variantId;
                    }

                    $uniqueVariantSku = implode('_', $idParts);
                    $itemId = htmlspecialchars($uniqueVariantSku);
                    $itemGroupId = htmlspecialchars($baseSku);

                    // Titre avec couleur uniquement (sans taille)
                    $itemTitle = $product['name'];
                    if ($colorClean !== '') {
                        $itemTitle .= ' - ' . $colorClean;
                    }
                    $itemTitle = htmlspecialchars($itemTitle);

                    // Structure URL pour le Studio de Personnalisation
                    $encodedColorParam = urlencode($colorClean);
                    $itemLink = 'https://' . $domain . '/cc/produits/studio?pid=' . $product['product_id'];
                    if (!empty($colorClean)) {
                        $itemLink .= '&amp;selectedColor=' . $encodedColorParam;
                    }

                    $xmlBody .= "    <item>\n";
                    $xmlBody .= "      <g:id>{$itemId}</g:id>\n";
                    $xmlBody .= "      <g:item_group_id>{$itemGroupId}</g:item_group_id>\n";
                    $xmlBody .= "      <g:title>{$itemTitle}</g:title>\n";
                    $xmlBody .= "      <g:description>{$cleanDescription}</g:description>\n";
                    $xmlBody .= "      <g:link>{$itemLink}</g:link>\n";
                    
                    if (!empty($mainImage)) {
                        $xmlBody .= "      <g:image_link>{$mainImage}</g:image_link>\n";
                    }

                    foreach ($additionalImages as $addImg) {
                        $xmlBody .= "      <g:additional_image_link>{$addImg}</g:additional_image_link>\n";
                    }

                    $xmlBody .= "      <g:availability>{$availability}</g:availability>\n";
                    $xmlBody .= "      <g:price>{$itemPrice}</g:price>\n";

                    if ($colorClean !== '') {
                        $xmlBody .= "      <g:color>" . htmlspecialchars($colorClean) . "</g:color>\n";
                    }

                    $xmlBody .= "      <g:mpn>" . $itemId . "</g:mpn>\n";

                    if (!empty($product['supp_name'])) {
                        $xmlBody .= "      <g:brand>" . htmlspecialchars($product['supp_name']) . "</g:brand>\n";
                    }

                    if (!empty($product['categories'])) {
                        $xmlBody .= "      <g:product_type>" . htmlspecialchars($product['categories']) . "</g:product_type>\n";
                    }

                    $xmlBody .= "      <g:condition>new</g:condition>\n";
                    $xmlBody .= "      <g:identifier_exists>true</g:identifier_exists>\n";
                    $xmlBody .= "    </item>\n";
                }
            }
        }

        $xmlFooter = "</channel>\n</rss>";
        $fullContent = $xmlHeader . $xmlBody . $xmlFooter;

        @file_put_contents($feedLocation, $fullContent, LOCK_EX);

        return $fullContent;

    } catch (Exception $e) {
        return '<?xml version="1.0" encoding="UTF-8"?><error>' . htmlspecialchars($e->getMessage()) . '</error>';
    }
}

/**
 * Force la génération et le retour d'une URL .jpg pour Google Merchant.
 */
private function ensureJpegUrl($sku, $filename, $domain) {
    // 1. Détermination du nom en .jpg avec VRAIS ESPACES
    $jpegFilename = pathinfo($filename, PATHINFO_FILENAME) . '.jpg';
    
    // Si le domaine ne contient pas http/https, on ajoute https://
    $scheme = (strpos($domain, 'http') === 0) ? '' : 'https://';

    // Base des dossiers avec vrais espaces
    $basePath = dirname(__DIR__, 2) . "/cc/static-resources/products/" . $sku . "/";
    $jpegFile = $basePath . $jpegFilename;
    $webpFile = $basePath . $filename;

    // 2. Si le fichier JPG n'existe pas physiquement sur le disque, on tente la conversion depuis le WebP
    if (!file_exists($jpegFile) && file_exists($webpFile)) {

        // Tentative 1 : Librairie PHP GD
        if (function_exists('imagecreatefromwebp') && function_exists('imagejpeg')) {
            $img = @imagecreatefromwebp($webpFile);
            if ($img !== false) {
                $w = imagesx($img);
                $h = imagesy($img);

                $bg = imagecreatetruecolor($w, $h);
                $white = imagecolorallocate($bg, 255, 255, 255);
                imagefill($bg, 0, 0, $white);
                imagecopy($bg, $img, 0, 0, 0, 0, $w, $h);

                imagejpeg($bg, $jpegFile, 85);
                imagedestroy($img);
                imagedestroy($bg);
            }
        }

        // Tentative 2 : ImageMagick / dwebp (si GD n'est pas activée)
        if (!file_exists($jpegFile) && function_exists('exec')) {
            @exec("convert " . escapeshellarg($webpFile) . " " . escapeshellarg($jpegFile));
            if (!file_exists($jpegFile)) {
                @exec("dwebp " . escapeshellarg($webpFile) . " -o " . escapeshellarg($jpegFile));
            }
        }
    }

    // 3. Construction de l'URL HTTP COMPLÈTE avec de VRAIS ESPACES
    // Exemple : https://laboutiquec.com/cc/static-resources/products/TBC813/Vert Sécurité-1-1785266938002.jpg
    $rawUrl = $scheme . $domain . '/cc/static-resources/products/' . $sku . '/' . $jpegFilename;

    // On échappe uniquement le caractère '&' pour ne pas casser la structure XML
    $xmlSafeUrl = str_replace('&', '&amp;', $rawUrl);

    // 4. Vérification d'existence sur l'URL avec espaces (HTTP 200 OK)
    if ($this->urlExists($rawUrl)) {
        return $xmlSafeUrl;
    }

    // Retour par défaut de l'URL propre avec espaces
    return $xmlSafeUrl;
}

/**
 * Helper : Vérifie l'existence de l'URL avec vrais espaces
 */
private function urlExists($url) {
    // Si l'URL contient des espaces, on encode uniquement les espaces en %20 pour le test HTTP curl/get_headers
    $encodedUrlForTest = str_replace(' ', '%20', $url);

    $headers = @get_headers($encodedUrlForTest);
    if ($headers && strpos($headers[0], '200') !== false) {
        return true;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($encodedUrlForTest);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($code === 200);
    }

    return false;
}
    // ---------------------------------------------------------
    // ---------------------------------------------------------
    // GET PRODUCT DETAILS
    // ---------------------------------------------------------
public function getProductDetails($pid, $sku)
{
    $dbConnection = new Connection;
    $pdo = $dbConnection->getPDO();
    $pdo->exec("SET SESSION group_concat_max_len = 1000000;");

    // 0. Vérification du rôle
    $profile = new Profile();
    $userId = $profile->getUserInfo_id();
    
    $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmtRole->execute([$userId]);
    $userRole = (int)$stmtRole->fetchColumn();
    $isSuperAdmin = $userRole === 2;

    // 1. Clause Active
    $activeClause = $isSuperAdmin ? "P.active IN (0, 1)" : "P.active = 1";

    if ($pid === null && $sku !== null) {
        $sqlPID = "SELECT id FROM products WHERE sku = :sku";
        $stmtPID = $pdo->prepare($sqlPID);
        $stmtPID->execute([':sku' => $sku]);
        $productId = $stmtPID->fetchColumn();
        if ($productId === false) {
            echo json_encode(['success' => false, 'message' => 'Produit introuvable']);
            exit();
        }
        $pid = (int)$productId;
    }

    // 2. Requête principale
    $sql = "SELECT
            P.*,
            c.categories,
            v.variants,
            Supp.name AS supp_name,
            Supp.shippingCost AS supp_shippingCost,
            Supp.freeShippingAt AS supp_freeShippingAt
        FROM
            products AS P
        LEFT JOIN suppliers AS Supp ON P.supplierId = Supp.id
        LEFT JOIN (
            SELECT
                pc.product_id,
                GROUP_CONCAT(DISTINCT Cat.name) AS categories
            FROM
                product_category AS pc
            JOIN
                categories AS Cat ON pc.category_id = Cat.id
            GROUP BY pc.product_id
        ) AS c ON P.id = c.product_id
        LEFT JOIN (
            SELECT
                pscp.product_id,
                GROUP_CONCAT(pscp.id, '|', Sz.name, '|', Cl.name, '|', pscp.price, '|', pscp.stock
                             SEPARATOR ';') AS variants
            FROM
                product_size_color_price AS pscp
            LEFT JOIN sizes AS Sz ON pscp.size_id = Sz.id
            LEFT JOIN colors AS Cl ON pscp.color_id = Cl.id
            GROUP BY pscp.product_id
        ) AS v ON P.id = v.product_id
        WHERE
            P.id = :pid AND $activeClause";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':pid' => $pid]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        echo json_encode(['success' => false, 'message' => 'Produit introuvable']);
        exit();
    }

    // Objet Supplier rattaché au produit
    $product['supplier'] = [
        'id'             => $product['supplierId'],
        'name'           => $isSuperAdmin ? $product['supp_name'] : null,
        'shippingCost'   => $product['supp_shippingCost'],
        'freeShippingAt' => $product['supp_freeShippingAt']
    ];
    unset($product['supp_name'], $product['supp_shippingCost'], $product['supp_freeShippingAt']);

    $product['categories'] = $product['categories'] ? explode(',', $product['categories']) : [];
    $isAdmin = in_array($userRole, [1, 2], true);
    if ($isAdmin) {
        $catalogs = new ProductCatalogs();
        $product['catalogIds'] = $catalogs->getCatalogIds('local', $product['id'], $pdo);
    }

    $variantsByColor = [];
    $prices = [];
    $colors = [];
    $sizes = [];

    if ($product['variants']) {
        foreach (explode(';', $product['variants']) as $variantString) {
            if (!empty($variantString)) {
                list($variantId, $size, $color, $price, $stock) = explode('|', $variantString);
                
                $basePrice = (float)$price;
                $stockValue = ($stock === '-') ? '-' : intval($stock);
                
                $prices[] = $basePrice;

                if (!isset($variantsByColor[$color])) {
                    $variantsByColor[$color] = [];
                }

                $variantsByColor[$color][] = [
                    'variant_id' => (int)$variantId,
                    'size'       => $size,
                    'price'      => $basePrice,
                    'stock'      => $stockValue
                ];

                $colors[] = $color;
                $sizes[] = $size;
            }
        }
    }

    $product['variants'] = $variantsByColor;
    $product['lowestPrice'] = $prices ? min($prices) : null;
    $product['colors'] = array_values(array_unique($colors));
    $product['sizes'] = array_values(array_unique($sizes));

    // --- LISTES GLOBALES POUR LES SÉLECTEURS ADMIN ---
    $allColors = $pdo->query("SELECT id, name FROM colors ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $allCategories = $pdo->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $allSizes = $pdo->query("SELECT id, name FROM sizes ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    
    // NOUVEAU : Récupération de tous les fournisseurs
    $allSuppliers = $isSuperAdmin
        ? $pdo->query("SELECT id, name, shippingCost, freeShippingAt FROM suppliers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC)
        : [];
    $allCatalogs = $isAdmin ? (new ProductCatalogs())->getVisibleCatalogs($pdo) : [];
// --- PRODUITS SIMILAIRES (Triage par similarité SKU + Catégories en commun) ---
    $currentSku = $product['sku'];

    $sqlSimilar = "
        SELECT 
            P.id,
            P.sku, 
            P.name,
            P.imgNames,
            COUNT(pc_other.category_id) AS common_categories_count,
            CASE 
                WHEN P.sku LIKE :sku_prefix THEN 2
                WHEN :current_sku LIKE CONCAT(P.sku, '%') THEN 1
                ELSE 0
            END AS sku_match
        FROM product_category AS pc_target
        JOIN product_category AS pc_other ON pc_target.category_id = pc_other.category_id
        JOIN products AS P ON pc_other.product_id = P.id
        WHERE pc_target.product_id = :pid 
          AND P.id != :pid
          AND $activeClause
        GROUP BY P.id, P.sku, P.name, P.imgNames
        ORDER BY sku_match DESC, common_categories_count DESC, P.sku ASC
    ";

    $stmtSimilar = $pdo->prepare($sqlSimilar);
    $stmtSimilar->execute([
        ':pid'         => $pid,
        ':sku_prefix'  => $currentSku . '%',
        ':current_sku' => $currentSku
    ]);
    
    $rawSimilarProducts = $stmtSimilar->fetchAll(PDO::FETCH_ASSOC);

    $similarProducts = [];

    foreach ($rawSimilarProducts as $item) {
        // Décodage du JSON des images
        $imgList = [];
        if (!empty($item['imgNames'])) {
            $decoded = json_decode($item['imgNames'], true);
            if (is_array($decoded)) {
                $imgList = $decoded;
            }
        }

        $similarProducts[] = [
            'sku'      => $item['sku'],
            'name'     => $item['name'],
            'imgNames' => $imgList
        ];
    }

    echo json_encode([
        'success'         => true,
        'productDetails'  => $product,
        'allColors'       => $allColors,
        'allCategories'   => $allCategories,
        'allSizes'        => $allSizes,
        'allSuppliers'    => $allSuppliers,
        'catalogs'        => $allCatalogs,
        'similarProducts' => $similarProducts
    ]);

    exit();
    
}
    // ---------------------------------------------------------
    // VALIDATE CART FOR PAYMENT (corrigée HY093 + logs)
    // ---------------------------------------------------------
// ---------------------------------------------------------
    // VALIDATE CART FOR PAYMENT (support produits distants / Sage)
    // ---------------------------------------------------------
    public function validateCartForPayment($cartItems)
    {
        $this->debug_log("CART ITEMS REÇUS POUR PAIEMENT", $cartItems);

        if (empty($cartItems) || !is_array($cartItems)) {
            return ['success' => false, 'message' => 'Panier vide ou invalide.', 'cart' => []];
        }

        // Séparer les ID locaux (BDD) des produits distants (Sage/Details)
        $localProductIds = [];
        foreach ($cartItems as $item) {
            $suppId = $item['supplierId'] ?? ($item['supplier']['id'] ?? null);
            $suppName = $item['supplier']['name'] ?? '';
            
            $isDetails = false;
            if (isset($item['sizes']) && is_array($item['sizes'])) {
                foreach ($item['sizes'] as $s) {
                    if (isset($s['size']) && ($s['size'] === 'Unité')) {
                        $isDetails = true;
                        break;
                    }
                }
            }

            // Si c'est un produit BDD standard (pas Sage / pas Details)
            if ($suppId != 12 && strtolower($suppName) !== 'sage' && !$isDetails) {
                if (isset($item['id']) && is_numeric($item['id'])) {
                    $localProductIds[] = intval($item['id']);
                }
            }
        }

        $uniqueProductIds = array_values(array_unique(array_filter($localProductIds, fn($id) => $id > 0)));

        $lookup = [];
        if (!empty($uniqueProductIds)) {
            $dbConnection = new Connection;
            $pdo = $dbConnection->getPDO();
            $pdo->exec("SET SESSION group_concat_max_len = 1000000;");

            $placeholders = implode(',', array_fill(0, count($uniqueProductIds), '?'));

            $sql = "
            SELECT P.id, P.sku, P.name,
                GROUP_CONCAT(CONCAT(Cl.name, ':', S.name, ':', pscp.stock, ':', pscp.price)) AS pricingData
            FROM products AS P
            LEFT JOIN product_size_color_price AS pscp ON P.id = pscp.product_id
            LEFT JOIN colors AS Cl ON pscp.color_id = Cl.id
            LEFT JOIN sizes AS S ON pscp.size_id = S.id
            WHERE P.id IN ($placeholders) AND P.active = 1
            GROUP BY P.id, P.sku, P.name";

            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute($uniqueProductIds);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as $p) {
                    $pricing = [];
                    if (!empty($p['pricingData'])) {
                        $entries = explode(',', $p['pricingData']);
                        foreach ($entries as $entry) {
                            $parts = explode(':', $entry);
                            if (count($parts) === 4) {
                                list($c, $s, $stock, $price) = $parts;
                                $pricing[trim($c)][trim($s)] = [
                                    'stock' => trim($stock),
                                    'rawPrice' => (float)$price
                                ];
                            }
                        }
                    }
                    $lookup[$p['id']] = ['sku' => $p['sku'], 'pricing' => $pricing];
                }
            } catch (PDOException $e) {
                error_log("SQL ERROR validateCartForPayment: " . $e->getMessage());
                return ['success' => false, 'message' => "Erreur technique lors de la validation du paiement.", 'cart' => []];
            }
        }

        // Validation du panier
        $invalid = [];
        foreach ($cartItems as $item) {
            $id = $item['id'];
            $signature = $item['designSignature'] ?? 'null';
            $color = $item['color'] ?? '';
            $suppId = $item['supplierId'] ?? ($item['supplier']['id'] ?? null);
            $suppName = $item['supplier']['name'] ?? '';

            $personalizationOption = $item['studioData']['selectedPersonalizationOption'] 
                ?? $item['selectedPersonalizationOption'] 
                ?? null;

            $isDetails = false;
            if (isset($item['sizes']) && is_array($item['sizes'])) {
                foreach ($item['sizes'] as $s) {
                    if (isset($s['size']) && ($s['size'] === 'Unité')) {
                        $isDetails = true;
                        break;
                    }
                }
            }

            // IGNORER la validation BDD si : Produit Sage OU Mode Personnalisé OU Produit Details
            if ($suppId == 12 || strtolower($suppName) === 'sage' || $personalizationOption === "Personnalisé" || $isDetails) {
                continue;
            }

            if (!isset($lookup[$id])) {
                $invalid[] = ['id' => $id, 'designSignature' => $signature, 'reason' => "Produit inactif ou inexistant"];
                continue;
            }

            $pricing = $lookup[$id]['pricing'];

            if (isset($item['sizes']) && is_array($item['sizes'])) {
                foreach ($item['sizes'] as $sizeItem) {
                    $sizeName = $sizeItem['size'];
                    $qte = (int)$sizeItem['qte'];

                    if (!isset($pricing[$color][$sizeName])) {
                        $invalid[] = ['id' => $id, 'designSignature' => $signature, 'size' => $sizeName, 'reason' => "Variante non disponible"];
                        continue;
                    }

                    $info = $pricing[$color][$sizeName];

                    $stockVal = trim($info['stock']);
                    if ($stockVal !== '-' && $stockVal !== '') {
                        if ($qte > (int)$stockVal) {
                            $invalid[] = ['id' => $id, 'designSignature' => $signature, 'size' => $sizeName, 'reason' => "Stock insuffisant ($stockVal restant)"];
                        }
                    }
                }
            }
        }

        if (!empty($invalid)) {
            return ['success' => false, 'message' => 'Des produits dans votre panier ne sont plus disponibles.', 'invalid_products' => $invalid, 'cart' => []];
        }

        return ['success' => true, 'cart' => $cartItems];
    }

    // ---------------------------------------------------------
    // VALIDATE CART (VERSION JSON pour affichage)
    // ---------------------------------------------------------
   // ---------------------------------------------------------
    // VALIDATE CART (VERSION JSON pour affichage / validation AJAX)
    // ---------------------------------------------------------
    public function validateCart($cartItems)
    {
        if (empty($cartItems) || !is_array($cartItems)) {
            echo json_encode(['success' => true, 'message' => 'Panier vide']);
            exit();
        }

        // 1. Filtrer uniquement les ID des produits locaux (BDD)
        $localProductIds = [];
        foreach ($cartItems as $item) {
            $suppId = $item['supplierId'] ?? ($item['supplier']['id'] ?? null);
            $suppName = $item['supplier']['name'] ?? '';
            
            $isDetails = false;
            if (isset($item['sizes']) && is_array($item['sizes'])) {
                foreach ($item['sizes'] as $s) {
                    if (isset($s['size']) && ($s['size'] === 'Unité')) {
                        $isDetails = true;
                        break;
                    }
                }
            }

            // Uniquement si le produit appartient à votre BDD locale
            if ($suppId != 12 && strtolower($suppName) !== 'sage' && !$isDetails) {
                if (isset($item['id']) && is_numeric($item['id'])) {
                    $localProductIds[] = intval($item['id']);
                }
            }
        }

        $uniqueProductIds = array_values(array_unique(array_filter($localProductIds, fn($id) => $id > 0)));

        $lookup = [];
        if (!empty($uniqueProductIds)) {
            $dbConnection = new Connection;
            $pdo = $dbConnection->getPDO();
            $pdo->exec("SET SESSION group_concat_max_len = 1000000;");

            $placeholders = implode(',', array_fill(0, count($uniqueProductIds), '?'));

            // On récupère les infos produits et le rawPrice par variante pour les produits BDD
            $sql = "
            SELECT P.id, P.sku, P.name,
                GROUP_CONCAT(CONCAT(Cl.name, ':', S.name, ':', pscp.stock, ':', pscp.price)) AS pricingData
            FROM products AS P
            LEFT JOIN product_size_color_price AS pscp ON P.id = pscp.product_id
            LEFT JOIN colors AS Cl ON pscp.color_id = Cl.id
            LEFT JOIN sizes AS S ON pscp.size_id = S.id
            WHERE P.id IN ($placeholders) AND P.active = 1
            GROUP BY P.id, P.sku, P.name";

            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute($uniqueProductIds);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as $p) {
                    $pricing = [];
                    if (!empty($p['pricingData'])) {
                        $entries = explode(',', $p['pricingData']);
                        foreach ($entries as $entry) {
                            $parts = explode(':', $entry);
                            if (count($parts) === 4) {
                                list($c, $s, $stock, $price) = $parts;
                                $pricing[trim($c)][trim($s)] = [
                                    'stock' => trim($stock),
                                    'rawPrice' => (float)$price
                                ];
                            }
                        }
                    }
                    $lookup[$p['id']] = ['sku' => $p['sku'], 'pricing' => $pricing];
                }
            } catch (PDOException $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit();
            }
        }

        // --- VALIDATION ---
        $invalid = [];
        foreach ($cartItems as $item) {
            $id = $item['id'];
            $signature = $item['designSignature'] ?? 'null';
            $color = $item['color'] ?? '';
            $suppId = $item['supplierId'] ?? ($item['supplier']['id'] ?? null);
            $suppName = $item['supplier']['name'] ?? '';

            $personalizationOption = $item['studioData']['selectedPersonalizationOption'] 
                ?? $item['selectedPersonalizationOption'] 
                ?? null;

            $isDetails = false;
            if (isset($item['sizes']) && is_array($item['sizes'])) {
                foreach ($item['sizes'] as $s) {
                    if (isset($s['size']) && ($s['size'] === 'Unité')) {
                        $isDetails = true;
                        break;
                    }
                }
            }

            // SI MODE "PERSONNALISÉ", ARTICLE "DÉTAILS" OU PRODUIT "SAGE" :
            // On valide immédiatement sans vérifier les déclinaisons BDD locales
            if ($suppId == 12 || strtolower($suppName) === 'sage' || $personalizationOption === "Personnalisé" || $isDetails) {
                continue;
            }

            if (!isset($lookup[$id])) {
                $invalid[] = ['id' => $id, 'designSignature' => $signature, 'reason' => "Produit inactif ou inexistant"];
                continue;
            }

            $sku = $lookup[$id]['sku'];
            $pricing = $lookup[$id]['pricing'];

            if (isset($item['sizes']) && is_array($item['sizes'])) {
                foreach ($item['sizes'] as $sizeItem) {
                    $sizeName = $sizeItem['size'];
                    $clientPrice = (float)($sizeItem['price'] ?? 0);

                    if (!isset($pricing[$color][$sizeName])) {
                        $invalid[] = ['id' => $id, 'designSignature' => $signature, 'reason' => "Variante $sizeName non trouvée"];
                        continue;
                    }

                    $dbRawPrice = $pricing[$color][$sizeName]['rawPrice'];
                    $expectedPrice = $this->calculateItemPricePHP($item, $cartItems, $dbRawPrice);

                    // Validation du prix avec tolérance de 0.05$
                    if (abs($clientPrice - $expectedPrice) > 0.05) {
                        $invalid[] = [
                            'id' => $id,
                            'designSignature' => $signature,
                            'size' => $sizeName,
                            'reason' => "Prix invalide ($clientPrice $). Attendu : $expectedPrice $"
                        ];
                    }
                }
            }
        }

        echo json_encode($invalid ? ['success' => true, 'invalid_products' => $invalid] : ['success' => true]);
        exit();
    }
private function calculateItemPricePHP($currentItem, $allCartItems, $rawPrice) {
    // 1. Coût de base (Inversion de la marge 1.6)
    $initialCost = $rawPrice / 1.6;

    // 2. Calcul des volumes globaux
    $totalQtyGlobal = 0;
    $qtySameSupp = 0;
    $totalQtyCustomized = 0;
    $globalSurfaceStandard = 0;
    
    $currentSupplierId = $currentItem['supplierId'];

    foreach ($allCartItems as $item) {
        $itemQty = 0;
        foreach ($item['sizes'] as $s) { $itemQty += (int)$s['qte']; }
        
        $totalQtyGlobal += $itemQty;
        
        if ($item['supplierId'] == $currentSupplierId) {
            $qtySameSupp += $itemQty;
        }

        if (!empty($item['designSignature']) && $item['designSignature'] !== 'null') {
            $totalQtyCustomized += $itemQty;
            
            // Calcul de la surface globale (uniquement nécessaire pour le barème DTF)
            if (isset($item['studioData']['views']) && is_array($item['studioData']['views'])) {
                foreach ($item['studioData']['views'] as $view) {
                    if (isset($view['logos']) && is_array($view['logos'])) {
                        foreach ($view['logos'] as $logo) {
                            $globalSurfaceStandard += ((float)$logo['width'] * (float)$logo['height'] * $itemQty);
                        }
                    }
                }
            }
        }
    }

    // 3. Part de livraison Fournisseur
    $supplier = $currentItem['supplier'] ?? [];
    $shippingFee = (float)($supplier['shippingCost'] ?? 0);
    $freeAt = (float)($supplier['freeShippingAt'] ?? 0);
    
    $currentShippingFee = ($qtySameSupp * $rawPrice >= $freeAt && $freeAt > 0) ? 0 : $shippingFee;
    $shippingShare = $currentShippingFee / max(1, $qtySameSupp);

    // 4. Coût de décoration (DTF, UV DTF ou Option Fixe)
    $decorationCostUnit = 0;
    $personalizationOption = $currentItem['studioData']['selectedPersonalizationOption'] ?? null;

    if (!empty($currentItem['designSignature']) && $currentItem['designSignature'] !== 'null' && isset($currentItem['studioData']['views'])) {
        
        // --- Calcul des specs de l'item actuel ---
        $itemLogoCount = 0;
        $itemSurface = 0;
        foreach ($currentItem['studioData']['views'] as $view) {
            if (isset($view['logos']) && is_array($view['logos'])) {
                foreach ($view['logos'] as $logo) {
                    $itemLogoCount++;
                    $itemSurface += ((float)$logo['width'] * (float)$logo['height']);
                }
            }
        }

        $decoShippingShare = 2.50 / max(1, $totalQtyCustomized);

        if ($personalizationOption === "DTF") {
            // Logique DTF : Barème dégressif
            $getRate = function($area) {
                if ($area >= 3000) return 0.017;
                if ($area >= 1600) return 0.020;
                if ($area >= 700) return 0.022;
                if ($area >= 20) return 0.030;
                return 0.060;
            };
            $rate = $getRate($globalSurfaceStandard);
            $labor = 1.67 * $itemLogoCount;
            $decorationCostUnit = $labor + ($itemSurface * $rate) + $decoShippingShare;

        } elseif ($personalizationOption === "UV DTF") {
            // Logique UV DTF : Prix fixe 0.036$ / po²
            $labor = 0.67 * $itemLogoCount;
            $decorationCostUnit = $labor + ($itemSurface * 0.036) + $decoShippingShare;
        }

    } else {
        // Option de personnalisation hors studio (Blank avec extra)
        $decorationCostUnit = (float)($currentItem['personalizationPrice'] ?? 0);
    }

    // 5. Multiplicateur de marge global
    $multiplier = 1.6;
    if ($totalQtyGlobal >= 50) $multiplier = 1.3;
    elseif ($totalQtyGlobal >= 26) $multiplier = 1.4;

    // 6. Total Final
    $finalPrice = ($initialCost + $decorationCostUnit + $shippingShare) * $multiplier;

    return round($finalPrice, 2);
}

public function deleteProduct($id, $sku) {
    $dbConnection = new Connection;
    $pdo = $dbConnection->getPDO();

    try {
        $pdo->beginTransaction();

        // 1. Suppression des relations (si pas de CASCADE en SQL)
        $pdo->prepare("DELETE FROM product_category WHERE product_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM product_size_color_price WHERE product_id = ?")->execute([$id]);

        // 2. Suppression du produit
        $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
        $stmt->execute([$id]);

        // 3. Suppression physique du dossier et de son contenu
        $basePath = dirname(__DIR__, 2);
        $dirPath = $basePath . "/static-resources/products/" . $sku;

        if (is_dir($dirPath)) {
            $this->deleteDirectory($dirPath);
        }

        $pdo->commit();
        return ['success' => true, 'message' => 'Produit supprimé.'];

    } catch (\Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}


// --- AJOUT DANS Products.php ---

public function duplicateProduct($originalId)
{
    $dbConnection = new Connection;
    $pdo = $dbConnection->getPDO();

    try {
        $pdo->beginTransaction();

        // 1. Récupération de l'ensemble des données du produit d'origine
        $stmtProd = $pdo->prepare("SELECT * FROM products WHERE id = ?");
        $stmtProd->execute([$originalId]);
        $originalProduct = $stmtProd->fetch(PDO::FETCH_ASSOC);

        if (!$originalProduct) {
            return ['success' => false, 'message' => 'Produit d\'origine introuvable.'];
        }

        // 2. Génération automatique du nouveau SKU (ex: SKU-1, SKU-2...)
        $baseSku = $originalProduct['sku'];
        $newSku = $baseSku . "_1";
        $counter = 1;

        while (true) {
            $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM products WHERE sku = ?");
            $stmtCheck->execute([$newSku]);
            if ($stmtCheck->fetchColumn() == 0) {
                break;
            }
            $counter++;
            $newSku = $baseSku . "-" . $counter;
        }

        // 3. Insertion du produit copié en base de données
        $sqlInsert = "INSERT INTO products (
            name, sku, description, personalization, active, supplierId, 
            blank, dtf, broderie, customPersonalization, tampographie, 
            vividPrint, screenPrint, engraving, patch, uvdtf, 
            blankDetails, embroideryDetails, customPersonalizationDetails, 
            tampographieDetails, vividPrintDetails, screenPrintDetails, 
            engravingDetails, patchDetails, zoom
        ) VALUES (
            :name, :sku, :description, :personalization, :active, :supplierId, 
            :blank, :dtf, :broderie, :customPersonalization, :tampographie, 
            :vividPrint, :screenPrint, :engraving, :patch, :uvdtf, 
            :blankDetails, :embroideryDetails, :customPersonalizationDetails, 
            :tampographieDetails, :vividPrintDetails, :screenPrintDetails, 
            :engravingDetails, :patchDetails, :zoom
        )";

        $stmt = $pdo->prepare($sqlInsert);
        $stmt->execute([
            ':name'                         => $originalProduct['name'] . ' (Copie)',
            ':sku'                          => $newSku,
            ':description'                  => $originalProduct['description'],
            ':personalization'              => $originalProduct['personalization'],
            ':active'                       => 0, // Désactivé par défaut pour des raisons de sécurité
            ':supplierId'                   => $originalProduct['supplierId'],
            ':blank'                        => $originalProduct['blank'],
            ':dtf'                          => $originalProduct['dtf'],
            ':broderie'                     => $originalProduct['broderie'],
            ':customPersonalization'        => $originalProduct['customPersonalization'],
            ':tampographie'                 => $originalProduct['tampographie'],
            ':vividPrint'                   => $originalProduct['vividPrint'],
            ':screenPrint'                  => $originalProduct['screenPrint'],
            ':engraving'                    => $originalProduct['engraving'],
            ':patch'                        => $originalProduct['patch'],
            ':uvdtf'                        => $originalProduct['uvdtf'],
            ':blankDetails'                 => $originalProduct['blankDetails'],
            ':embroideryDetails'            => $originalProduct['embroideryDetails'],
            ':customPersonalizationDetails' => $originalProduct['customPersonalizationDetails'],
            ':tampographieDetails'          => $originalProduct['tampographieDetails'],
            ':vividPrintDetails'            => $originalProduct['vividPrintDetails'],
            ':screenPrintDetails'           => $originalProduct['screenPrintDetails'],
            ':engravingDetails'             => $originalProduct['engravingDetails'],
            ':patchDetails'                 => $originalProduct['patchDetails'],
            ':zoom'                         => $originalProduct['zoom']
        ]);

        $newProductId = (int)$pdo->lastInsertId();

        // 4. Copie des catégories rattachées
        $stmtCategories = $pdo->prepare("SELECT category_id FROM product_category WHERE product_id = ?");
        $stmtCategories->execute([$originalId]);
        $categories = $stmtCategories->fetchAll(PDO::FETCH_COLUMN);

        $stmtInsCat = $pdo->prepare("INSERT INTO product_category (product_id, category_id) VALUES (?, ?)");
        foreach ($categories as $catId) {
            $stmtInsCat->execute([$newProductId, $catId]);
        }

        // 5. Copie des variantes (Tailles, Couleurs, Prix, Stocks)
        $stmtVariants = $pdo->prepare("SELECT size_id, color_id, price, stock FROM product_size_color_price WHERE product_id = ?");
        $stmtVariants->execute([$originalId]);
        $variants = $stmtVariants->fetchAll(PDO::FETCH_ASSOC);

        $stmtInsVar = $pdo->prepare("INSERT INTO product_size_color_price (product_id, size_id, color_id, price, stock) VALUES (?, ?, ?, ?, ?)");
        foreach ($variants as $v) {
            $stmtInsVar->execute([
                $newProductId,
                $v['size_id'],
                $v['color_id'],
                $v['price'],
                $v['stock']
            ]);
        }

        // 6. Duplication du dossier d'images et fichiers sur le serveur
        $basePath = dirname(__DIR__, 2);
        $oldDir = $basePath . "/static-resources/products/" . $originalProduct['sku'];
        $newDir = $basePath . "/static-resources/products/" . $newSku;

        if (is_dir($oldDir)) {
            $this->copyDirectory($oldDir, $newDir);
        }

        $pdo->commit();

        return [
            'success'    => true,
            'message'    => 'Produit dupliqué avec succès.',
            'new_id'     => $newProductId,
            'new_sku'    => $newSku
        ];

    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'message' => 'Erreur lors de la duplication : ' . $e->getMessage()];
    }
}

/**
 * Fonction helper pour copier un dossier et tout son contenu
 */
private function copyDirectory($src, $dst) {
    if (!is_dir($dst)) {
        mkdir($dst, 0777, true);
    }
    $dir = opendir($src);
    while (false !== ($file = readdir($dir))) {
        if (($file != '.') && ($file != '..')) {
            if (is_dir($src . '/' . $file)) {
                $this->copyDirectory($src . '/' . $file, $dst . '/' . $file);
            } else {
                copy($src . '/' . $file, $dst . '/' . $file);
            }
        }
    }
    closedir($dir);
}

/**
 * Fonction helper pour supprimer un dossier et tout son contenu (fichiers/sous-dossiers)
 */
private function deleteDirectory($dir) {
    if (!file_exists($dir)) return true;
    if (!is_dir($dir)) return unlink($dir);

    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') continue;
        if (!$this->deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) return false;
    }

    return rmdir($dir);
}

public function updateProduct($post, $files, $categories, $variants, $personalization, $supplierId, $imgNames)
{
    $productId = (int)$post['id'];
    $newSku = trim($post['sku']);
    $oldSku = trim($post['old_sku']);

    $dbConnection = new Connection;
    $pdo = $dbConnection->getPDO();

    try {
        $pdo->beginTransaction();

        // 1. Mise à jour des informations de base
        $sqlProd = "UPDATE products 
                    SET name = :name, sku = :sku, description = :description, imgNames = :imgNames,
                        personalization = :personalization, 
                        active = :active, 
                        supplierId = :supplierId, 
                        blank = :blank, 
                        dtf = :dtf, 
                        broderie = :broderie, 
                        customPersonalization = :customPersonalization, 
                        tampographie = :tampographie, 
                        vividPrint = :vividPrint,
                        screenPrint = :screenPrint,
                        engraving = :engraving,
                        patch = :patch,
                        uvdtf = :uvdtf, 
                        blankDetails = :blankDetails, 
                        embroideryDetails = :embroideryDetails, 
                        customPersonalizationDetails = :customPersonalizationDetails,
                        tampographieDetails = :tampographieDetails, 
                        vividPrintDetails = :vividPrintDetails,
                        screenPrintDetails = :screenPrintDetails,
                        engravingDetails = :engravingDetails,
                        patchDetails = :patchDetails,
                        zoom = :zoom
                    WHERE id = :id";
        
        $stmtProd = $pdo->prepare($sqlProd);
        
        $stmtProd->execute([
            ':name'            => $post['name'] ?? '',
            ':sku'             => $newSku,
            ':description'     => $post['description'] ?? '',
            ':imgNames'        => is_array($imgNames) ? json_encode($imgNames, JSON_UNESCAPED_UNICODE) : $imgNames,
            ':blankDetails'     => $post['blankDetails'] ?? '',
            ':embroideryDetails' => $post['embroideryDetails'] ?? '',
            ':customPersonalizationDetails' => $post['customPersonalizationDetails'] ?? '',
            ':tampographieDetails' => $post['tampographieDetails'] ?? '',
            ':vividPrintDetails' => $post['vividPrintDetails'] ?? '',
            ':screenPrintDetails' => $post['screenPrintDetails'] ?? '',
            ':engravingDetails' => $post['engravingDetails'] ?? '',
            ':patchDetails'     => $post['patchDetails'] ?? '',
            ':personalization' => $personalization,
            ':active'          => (int)$post['active'],
            ':blank'           => (int)$post['blank'],
            ':dtf'             => (int)$post['dtf'],
            ':broderie'        => (int)$post['broderie'],
            ':customPersonalization' => (int)$post['customPersonalization'],
            ':tampographie'    => (int)$post['tampographie'],
            ':vividPrint'      => (int)$post['vividPrint'],
            ':screenPrint'     => (int)$post['screenPrint'],
            ':engraving'       => (int)$post['engraving'],
            ':patch'           => (int)$post['patch'],
            ':uvdtf'           => (int)$post['uvdtf'],
            ':zoom'            => (float)$post['zoom'],
            ':supplierId'      => $supplierId,
            ':id'              => $productId
        ]);

        // 2. Gestion du dossier physique (Si le SKU a changé, on renomme le dossier)
        $basePath = dirname(__DIR__, 2); 
        $oldPath = $basePath . "/static-resources/products/" . $oldSku;
        $newPath = $basePath . "/static-resources/products/" . $newSku;

        if ($oldSku !== $newSku && is_dir($oldPath)) {
            if (!rename($oldPath, $newPath)) {
                throw new Exception("Impossible de renommer le dossier du produit.");
            }
        }

        if (!is_dir($newPath)) {
            mkdir($newPath, 0777, true);
        }

        // 3. SUPPRESSION DES IMAGES MARQUÉES ET NETTOYAGE DES FICHIERS ORPHELINS SUR LE DISQUE
        $deleteImages = json_decode($post['deleteImages'] ?? '[]', true);
        foreach ($deleteImages as $imageRelativePath) {
            $fileName = basename($imageRelativePath);
            $filePath = $newPath . "/" . $fileName;
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }

        // --- NETTOYAGE AUTOMATIQUE DES FICHIERS NON RÉPERTORIÉS ---
        if (is_dir($newPath)) {
            $existingFilesOnDisk = scandir($newPath);
            $allowedImages = is_array($imgNames) ? $imgNames : json_decode($imgNames, true);
            if (!is_array($allowedImages)) {
                $allowedImages = [];
            }

            $protectedFiles = ['.', '..', 'Fiche technique.pdf'];

            foreach ($existingFilesOnDisk as $file) {
                if (in_array($file, $protectedFiles)) {
                    continue;
                }

                if (!in_array($file, $allowedImages)) {
                    $filePathToDelete = $newPath . "/" . $file;
                    if (file_exists($filePathToDelete) && is_file($filePathToDelete)) {
                        unlink($filePathToDelete);
                    }
                }
            }
        }

        // 4. NETTOYAGE ET RÉ-INSERTION DES CATÉGORIES
        $pdo->prepare("DELETE FROM product_category WHERE product_id = ?")->execute([$productId]);
        
        foreach ($categories as $catName) {
            $catName = trim($catName);
            $stmtCat = $pdo->prepare("SELECT id FROM categories WHERE name = :name");
            $stmtCat->execute([':name' => $catName]);
            $catId = $stmtCat->fetchColumn();

            if (!$catId) {
                $stmtInsCat = $pdo->prepare("INSERT INTO categories (name) VALUES (:name)");
                $stmtInsCat->execute([':name' => $catName]);
                $catId = $pdo->lastInsertId();
            }
            
            $pdo->prepare("INSERT INTO product_category (product_id, category_id) VALUES (?, ?)")
                ->execute([$productId, $catId]);
        }

        if (isset($post['catalogIds'])) {
            $catalogIds = json_decode((string)$post['catalogIds'], true);
            $newCatalogs = json_decode((string)($post['newCatalogs'] ?? '[]'), true);
            if (!is_array($catalogIds) || !is_array($newCatalogs)) {
                throw new InvalidArgumentException('La liste des catalogues est invalide.');
            }
            (new ProductCatalogs())->replaceItemCatalogsWithNew('local', $productId, $catalogIds, $newCatalogs, $pdo);
        }

        // 5. NETTOYAGE ET RÉ-INSERTION DES VARIANTES
        $pdo->prepare("DELETE FROM product_size_color_price WHERE product_id = ?")->execute([$productId]);

        foreach ($variants as $v) {
            $sizeName = trim($v['size']);
            $stmtS = $pdo->prepare("SELECT id FROM sizes WHERE name = ?");
            $stmtS->execute([$sizeName]);
            $sizeId = $stmtS->fetchColumn() ?: ($pdo->prepare("INSERT INTO sizes (name) VALUES (?)")->execute([$sizeName]) ? $pdo->lastInsertId() : null);

            $colorName = trim($v['color']);
            $stmtC = $pdo->prepare("SELECT id FROM colors WHERE name = ?");
            $stmtC->execute([$colorName]);
            $colorId = $stmtC->fetchColumn() ?: ($pdo->prepare("INSERT INTO colors (name) VALUES (?)")->execute([$colorName]) ? $pdo->lastInsertId() : null);

            $sqlVar = "INSERT INTO product_size_color_price 
                    (product_id, size_id, color_id, price, stock) 
                    VALUES (?, ?, ?, ?, ?)";
            
            $stmtVar = $pdo->prepare($sqlVar);
            $stmtVar->execute([
                $productId, 
                $sizeId, 
                $colorId, 
                $v['price'], 
                $v['stock'],
            ]);
        }

        // 6. Gestion des nouvelles IMAGES téléversées
        if (isset($files['img']) && !empty($files['img']['name'][0])) {
            $fileEntries = $files['img'];
            $count = count($fileEntries['name']);

            for ($i = 0; $i < $count; $i++) {
                if ($fileEntries['error'][$i] === UPLOAD_ERR_OK) {
                    $originalName = basename($fileEntries['name'][$i]);
                    $destPath = $newPath . "/" . $originalName;

                    if (!move_uploaded_file($fileEntries['tmp_name'][$i], $destPath)) {
                        throw new Exception("Échec du transfert de l'image : " . $originalName);
                    }
                }
            }
        }

        // 7. Gestion de la FICHE TECHNIQUE
        if (isset($files['technicalFile']) && $files['technicalFile']['error'] === UPLOAD_ERR_OK) {
            $pdfDest = $newPath . "/Fiche technique.pdf";
            move_uploaded_file($files['technicalFile']['tmp_name'], $pdfDest);
        }

        $pdo->commit();

        return [
            'success' => true, 
            'message' => 'Produit mis à jour avec succès.'
        ];

    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'message' => 'Erreur lors de la mise à jour : ' . $e->getMessage()];
    }
}

public function addNewProducts($post, $files, $categories, $variants, $personalization, $supplierId)
{
    $profile = new Profile();
    $userId = $profile->getUserInfo_id();

    $dbConnection = new Connection;
    $pdo = $dbConnection->getPDO();

    // 0. Vérification du rôle
    $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = :id");
    $stmtRole->execute([':id' => $userId]);
    $user = $stmtRole->fetch(\PDO::FETCH_ASSOC);

    if (!$user || (int)$user['role'] !== 2) {
        return ['success' => false, 'message' => 'Accès refusé : privilèges insuffisants.'];
    }

    // 1. Vérification du SKU unique
    $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM products WHERE sku = :sku");
    $stmtCheck->execute([':sku' => $post['sku']]);
    if ($stmtCheck->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Ce SKU existe déjà dans la base de données.'];
    }

    try {
    $pdo->beginTransaction();

    
    // 2. Insertion du produit de base
    // AJOUT de supplierId dans les colonnes et les placeholders
    $sqlInsert = "INSERT INTO products (name, sku, description, personalization, active, supplierId, dtf, broderie, customPersonalization, tampographie, vividPrint, screenPrint, engraving,patch,  customPersonalizationDetails, embroideryDetails,tampographieDetails, vividPrintDetails, screenPrintDetails, engravingDetails,  patchDetails, uvdtf) 
                  VALUES (:name, :sku, :description, :personalization, :active, :supplierId, :dtf, :broderie, :customPersonalization, :tampographie, :vividPrint, :screenPrint, :engraving,:patch, :customPersonalizationDetails, :embroideryDetails,:tampographieDetails, :vividPrintDetails, :screenPrintDetails, :engravingDetails, :patchDetails, :uvdtf)";
    
    $stmt = $pdo->prepare($sqlInsert);
    $stmt->execute([
        ':name'            => $post['name'] ?? '',
        ':sku'             => $post['sku'],
        ':description'     => $post['description'] ?? '',
        ':personalization' => $personalization,
        ':active'          => (int)$post['active'],
        ':dtf'          => (int)$post['dtf'],
        ':broderie'          => (int)$post['broderie'],
        ':customPersonalization'          => (int)$post['customPersonalization'],
        ':tampographie'          => (int)$post['tampographie'],
        ':vividPrint'          => (int)$post['vividPrint'],
        ':screenPrint'          => (int)$post['screenPrint'],
        ':engraving'          => (int)$post['engraving'],
        ':patch'          => (int)$post['patch'],
        ':customPersonalizationDetails' => $post['customPersonalizationDetails'],
        ':embroideryDetails' => $post['embroideryDetails'] ?? '',
        ':tampographieDetails' => $post['tampographieDetails'] ?? '',
        ':vividPrintDetails'     => $post['vividPrintDetails'] ?? '',
        ':screenPrintDetails'     => $post['screenPrintDetails'] ?? '',
        ':engravingDetails'     => $post['engravingDetails'] ?? '',
        ':patchDetails'     => $post['patchDetails'] ?? '',
        ':uvdtf'          => (int)$post['uvdtf'],
        ':supplierId'      => $supplierId // <--- Liaison de la variable passée en argument
    ]);

    $productId = (int)$pdo->lastInsertId();

        // 3. Gestion des catégories (Insertion + Liaison)
        foreach ($categories as $catName) {
            $catName = trim($catName);
            $stmtCat = $pdo->prepare("SELECT id FROM categories WHERE name = :name");
            $stmtCat->execute([':name' => $catName]);
            $catId = $stmtCat->fetchColumn();

            if (!$catId) {
                $stmtInsCat = $pdo->prepare("INSERT INTO categories (name) VALUES (:name)");
                $stmtInsCat->execute([':name' => $catName]);
                $catId = $pdo->lastInsertId();
            }
            
            $pdo->prepare("INSERT INTO product_category (product_id, category_id) VALUES (?, ?)")
                ->execute([$productId, $catId]);
        }

        // 4. Gestion des variantes (Tailles, Couleurs et Paliers de prix)
        foreach ($variants as $v) {
            // Gestion Taille
            $sizeName = trim($v['size']);
            $stmtS = $pdo->prepare("SELECT id FROM sizes WHERE name = ?");
            $stmtS->execute([$sizeName]);
            $sizeId = $stmtS->fetchColumn() ?: ($pdo->prepare("INSERT INTO sizes (name) VALUES (?)")->execute([$sizeName]) ? $pdo->lastInsertId() : null);

            // Gestion Couleur
            $colorName = trim($v['color']);
            $stmtC = $pdo->prepare("SELECT id FROM colors WHERE name = ?");
            $stmtC->execute([$colorName]);
            $colorId = $stmtC->fetchColumn() ?: ($pdo->prepare("INSERT INTO colors (name) VALUES (?)")->execute([$colorName]) ? $pdo->lastInsertId() : null);

            // Préparation des paliers (NULL si vide dans le JS)

            $sqlVar = "INSERT INTO product_size_color_price 
                       (product_id, size_id, color_id, price, stock) 
                       VALUES (?, ?, ?, ?, ?)";
            
            $stmtVar = $pdo->prepare($sqlVar);
            $stmtVar->execute([
                $productId, $sizeId, $colorId, $v['price'], $v['stock']
            ]);
        }

        // 5. GESTION DES FICHIERS (Dossier SKU)
        $skuFolder = $post['sku'];
        $basePath = dirname(__DIR__, 2); 
        $absoluteDir = $basePath . "/static-resources/products/" . $skuFolder . "/";

        if (!is_dir($absoluteDir)) {
            mkdir($absoluteDir, 0777, true);
        }

        // Gestion des IMAGES
        if (isset($files['img']) && !empty($files['img']['name'][0])) {
            $fileEntries = $files['img'];
            $count = count($fileEntries['name']);

            for ($i = 0; $i < $count; $i++) {
                if ($fileEntries['error'][$i] === UPLOAD_ERR_OK) {
                    $originalName = basename($fileEntries['name'][$i]);
                    $destPath = $absoluteDir . $originalName;
                    move_uploaded_file($fileEntries['tmp_name'][$i], $destPath);
                }
            }
        }

        // Gestion de la FICHE TECHNIQUE
        if (isset($files['technicalFile']) && $files['technicalFile']['error'] === UPLOAD_ERR_OK) {
            $pdfDest = $absoluteDir . "Fiche technique.pdf";
            move_uploaded_file($files['technicalFile']['tmp_name'], $pdfDest);
        }

        $pdo->commit();

        return [
            'success' => true, 
            'message' => 'Produit ajouté avec succès.', 
            'product_id' => $productId
        ];

    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'message' => 'Erreur lors de l\'ajout : ' . $e->getMessage()];
    }
}

public function uploadColorImage($fileData)
{
    // Chemin vers le dossier des couleurs
    $basePath = dirname(__DIR__, 2); 
    $absoluteDir = $basePath . "/static-resources/products/colors/";

    if (!is_dir($absoluteDir)) {
        mkdir($absoluteDir, 0777, true);
    }

    $uploadedCount = 0;
    $errors = [];

    // On vérifie si on a reçu un seul fichier ou plusieurs
    // PHP structure les uploads multiples bizarrement, on normalise ici :
    $files = [];
    if (is_array($fileData['name'])) {
        // Cas multiple
        foreach ($fileData['name'] as $key => $value) {
            $files[] = [
                'name'     => $fileData['name'][$key],
                'tmp_name' => $fileData['tmp_name'][$key],
                'error'    => $fileData['error'][$key],
                'size'     => $fileData['size'][$key]
            ];
        }
    } else {
        // Cas fichier unique
        $files[] = $fileData;
    }

    // Boucle de traitement
    foreach ($files as $file) {
        if ($file['error'] === UPLOAD_ERR_OK) {
            $originalName = basename($file['name']);
            $destPath = $absoluteDir . $originalName;

            // Vérification extension
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            if (in_array($extension, ['webp', 'png', 'jpg', 'jpeg'])) {
                if (move_uploaded_file($file['tmp_name'], $destPath)) {
                    $uploadedCount++;
                } else {
                    $errors[] = "Erreur de transfert pour " . $originalName;
                }
            } else {
                $errors[] = $originalName . " : format non supporté.";
            }
        }
    }

    return [
        'success' => ($uploadedCount > 0),
        'message' => ($uploadedCount > 0) ? "$uploadedCount fichier(s) ajouté(s) avec succès." : "Aucun fichier n'a été ajouté.",
        'details' => $errors
    ];
}

public function getAllColorImages() {
    $basePath = dirname(__DIR__, 2); 
    $dir = $basePath . "/static-resources/products/colors/";
    $images = [];

    if (is_dir($dir)) {
        $files = scandir($dir);
        foreach ($files as $file) {
            if (!in_array($file, [".", ".."]) && is_file($dir . $file)) {
                $images[] = $file;
            }
        }
    }
    return ['success' => true, 'images' => $images];
}

/**
 * Supprime une image de couleur spécifique
 */
public function deleteColorImage($fileName) {
    // Sécurité : on nettoie le nom du fichier pour éviter de remonter dans les dossiers
    $fileName = basename($fileName);
    $basePath = dirname(__DIR__, 2); 
    $filePath = $basePath . "/static-resources/products/colors/" . $fileName;

    if (file_exists($filePath)) {
        if (unlink($filePath)) {
            return ['success' => true, 'message' => 'Image supprimée.'];
        }
    }
    return ['success' => false, 'message' => 'Erreur lors de la suppression ou fichier introuvable.'];
}

}
