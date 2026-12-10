<?php

require_once('classes/Database/Connection.php');
require_once('classes/API/Profile.php');

class ProductCatalogs
{
    private function getCurrentRole(PDO $pdo): int
    {
        $userId = (new Profile())->getUserInfo_id();
        if (!$userId) {
            return 0;
        }

        $stmt = $pdo->prepare('SELECT role FROM users WHERE id = ?');
        $stmt->execute([$userId]);

        return (int)$stmt->fetchColumn();
    }

    public function getVisibleCatalogs(?PDO $pdo = null): array
    {
        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }

        $role = $this->getCurrentRole($pdo);
        $sql = 'SELECT id, name, admin_only, hidden_from_public FROM product_catalogs';
        if ($role < 1) {
            $sql .= ' WHERE admin_only = 0';
        }
        $sql .= ' ORDER BY name ASC';

        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getFilterCatalogs(PDO $pdo, array $selectedIds): array
    {
        $role = $this->getCurrentRole($pdo);
        $sql = "SELECT c.id, c.name, c.admin_only, c.hidden_from_public
                FROM product_catalogs c
                WHERE EXISTS (
                    SELECT 1 FROM product_catalog_items i
                    LEFT JOIN products p ON p.id = i.product_id
                    WHERE i.catalog_id = c.id AND (
                        i.item_type = 'sage' OR
                        (i.item_type = 'local' AND p.active " . ($role === 2 ? 'IN (0, 1)' : '= 1') . ")
                    )
                )";
        if ($role < 1) {
            $sql .= ' AND c.admin_only = 0 AND c.hidden_from_public = 0';
        }
        $sql .= ' ORDER BY c.name ASC';
        $catalogs = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $listedIds = array_map('intval', array_column($catalogs, 'id'));
        if ($selectedIds !== []) {
            foreach ($this->getVisibleCatalogs($pdo) as $catalog) {
                $id = (int)$catalog['id'];
                if (in_array($id, $selectedIds, true) && !in_array($id, $listedIds, true)) {
                    $catalog['unlisted'] = true;
                    $catalogs[] = $catalog;
                }
            }
        }
        return $catalogs;
    }

    public function isCatalogVisible(int $catalogId, ?PDO $pdo = null): bool
    {
        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }

        $sql = 'SELECT COUNT(*) FROM product_catalogs WHERE id = ?';
        if ($this->getCurrentRole($pdo) < 1) {
            $sql .= ' AND admin_only = 0';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$catalogId]);

        return (int)$stmt->fetchColumn() > 0;
    }

    public function getCatalogIds(string $itemType, $itemId, ?PDO $pdo = null): array
    {
        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }

        if ($itemType === 'local') {
            $stmt = $pdo->prepare(
                "SELECT catalog_id FROM product_catalog_items
                 WHERE item_type = 'local' AND product_id = ? ORDER BY catalog_id"
            );
        } elseif ($itemType === 'sage') {
            $stmt = $pdo->prepare(
                "SELECT catalog_id FROM product_catalog_items
                 WHERE item_type = 'sage' AND sage_spc = ? ORDER BY catalog_id"
            );
        } else {
            throw new InvalidArgumentException('Type de produit de catalogue invalide.');
        }

        $stmt->execute([$itemId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function createCatalog(string $name, bool $adminOnly, ?PDO $pdo = null, bool $hiddenFromPublic = false): array
    {
        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }
        if ($this->getCurrentRole($pdo) < 1) {
            throw new RuntimeException('Accès refusé.');
        }

        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('Le nom du catalogue doit contenir de 1 à 255 caractères.');
        }

        $existing = $pdo->prepare('SELECT id FROM product_catalogs WHERE name = ?');
        $existing->execute([$name]);
        if ($existing->fetchColumn() !== false) {
            throw new InvalidArgumentException('Un catalogue porte déjà ce nom.');
        }

        $stmt = $pdo->prepare('INSERT INTO product_catalogs (name, admin_only, hidden_from_public) VALUES (?, ?, ?)');
        $stmt->execute([$name, $adminOnly ? 1 : 0, $hiddenFromPublic ? 1 : 0]);

        return [
            'id' => (int)$pdo->lastInsertId(),
            'name' => $name,
            'admin_only' => $adminOnly ? 1 : 0,
            'hidden_from_public' => $hiddenFromPublic ? 1 : 0
        ];
    }

    public function updateCatalog(int $id, string $name, bool $adminOnly, bool $hiddenFromPublic): array
    {
        $pdo = (new Connection())->getPDO();
        if ($this->getCurrentRole($pdo) < 1) {
            throw new RuntimeException('Accès refusé.');
        }
        $name = trim($name);
        if ($id < 1 || $name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('Le nom du catalogue doit contenir de 1 à 255 caractères.');
        }
        $stmt = $pdo->prepare('SELECT id FROM product_catalogs WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() === false) {
            throw new InvalidArgumentException('Catalogue introuvable.');
        }
        $stmt = $pdo->prepare('SELECT id FROM product_catalogs WHERE name = ? AND id <> ?');
        $stmt->execute([$name, $id]);
        if ($stmt->fetchColumn() !== false) {
            throw new InvalidArgumentException('Un catalogue porte déjà ce nom.');
        }
        $stmt = $pdo->prepare('UPDATE product_catalogs SET name = ?, admin_only = ?, hidden_from_public = ? WHERE id = ?');
        $stmt->execute([$name, $adminOnly ? 1 : 0, $hiddenFromPublic ? 1 : 0, $id]);
        return ['id' => $id, 'name' => $name, 'admin_only' => (int)$adminOnly, 'hidden_from_public' => (int)$hiddenFromPublic];
    }

    public function replaceItemCatalogsWithNew(string $itemType, $itemId, array $catalogIds, array $newCatalogs, ?PDO $pdo = null): array
    {
        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $created = [];
            foreach ($newCatalogs as $catalog) {
                if (!is_array($catalog) || !isset($catalog['name'], $catalog['adminOnly'])
                    || !is_string($catalog['name']) || !is_bool($catalog['adminOnly'])
                    || (isset($catalog['hiddenFromPublic']) && !is_bool($catalog['hiddenFromPublic']))) {
                    throw new InvalidArgumentException('Données du nouveau catalogue invalides.');
                }
                $createdCatalog = $this->createCatalog($catalog['name'], $catalog['adminOnly'], $pdo, $catalog['hiddenFromPublic'] ?? false);
                $created[] = $createdCatalog;
                $catalogIds[] = $createdCatalog['id'];
            }
            $this->replaceItemCatalogs($itemType, $itemId, $catalogIds, $pdo);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $created;
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function replaceItemCatalogs(string $itemType, $itemId, array $catalogIds, ?PDO $pdo = null): void
    {
        if (!in_array($itemType, ['local', 'sage'], true)) {
            throw new InvalidArgumentException('Type de produit de catalogue invalide.');
        }

        if ($itemType === 'local' && (!is_numeric($itemId) || (int)$itemId < 1)) {
            throw new InvalidArgumentException('Identifiant de produit local invalide.');
        }
        if ($itemType === 'sage' && trim((string)$itemId) === '') {
            throw new InvalidArgumentException('Le code SPC est obligatoire.');
        }

        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }
        if ($this->getCurrentRole($pdo) < 1) {
            throw new RuntimeException('Accès refusé.');
        }

        $cleanIds = [];
        foreach ($catalogIds as $catalogId) {
            if (!is_numeric($catalogId) || (int)$catalogId < 1) {
                throw new InvalidArgumentException('La liste des catalogues contient un identifiant invalide.');
            }
            $cleanIds[] = (int)$catalogId;
        }
        $cleanIds = array_values(array_unique($cleanIds));

        if ($cleanIds !== []) {
            $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
            $stmt = $pdo->prepare("SELECT id FROM product_catalogs WHERE id IN ($placeholders)");
            $stmt->execute($cleanIds);
            if (count($stmt->fetchAll(PDO::FETCH_COLUMN)) !== count($cleanIds)) {
                throw new InvalidArgumentException('Un ou plusieurs catalogues sont invalides.');
            }
        }

        if ($itemType === 'local') {
            $product = $pdo->prepare('SELECT id FROM products WHERE id = ?');
            $product->execute([(int)$itemId]);
            if ($product->fetchColumn() === false) {
                throw new InvalidArgumentException('Produit local introuvable.');
            }
        }

        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            if ($itemType === 'local') {
                $stmt = $pdo->prepare("DELETE FROM product_catalog_items WHERE item_type = 'local' AND product_id = ?");
            } else {
                $stmt = $pdo->prepare("DELETE FROM product_catalog_items WHERE item_type = 'sage' AND sage_spc = ?");
            }
            $stmt->execute([$itemType === 'local' ? (int)$itemId : trim((string)$itemId)]);

            if ($itemType === 'local') {
                $insert = $pdo->prepare(
                    "INSERT INTO product_catalog_items (catalog_id, item_type, product_id, sage_spc)
                     VALUES (?, 'local', ?, NULL)"
                );
                foreach ($cleanIds as $catalogId) {
                    $insert->execute([$catalogId, (int)$itemId]);
                }
            } else {
                $insert = $pdo->prepare(
                    "INSERT INTO product_catalog_items (catalog_id, item_type, product_id, sage_spc)
                     VALUES (?, 'sage', NULL, ?)"
                );
                foreach ($cleanIds as $catalogId) {
                    $insert->execute([$catalogId, trim((string)$itemId)]);
                }
            }

            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function parseVisibleCatalogIds($rawIds, ?PDO $pdo = null): array
    {
        if ($rawIds === null || $rawIds === '') {
            return [];
        }
        if (!is_string($rawIds) && !is_int($rawIds)) {
            throw new InvalidArgumentException('Identifiant de catalogue invalide.');
        }
        $ids = explode(',', (string)$rawIds);
        foreach ($ids as $id) {
            if (!ctype_digit($id) || (int)$id < 1) {
                throw new InvalidArgumentException('Identifiant de catalogue invalide.');
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }
        foreach ($ids as $id) {
            if (!$this->isCatalogVisible($id, $pdo)) {
                throw new UnexpectedValueException('Catalogue introuvable ou inaccessible.');
            }
        }
        return $ids;
    }

    public function getSageSpcs(array $catalogIds, ?PDO $pdo = null): array
    {
        if ($pdo === null) {
            $pdo = (new Connection())->getPDO();
        }
        if ($catalogIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($catalogIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT DISTINCT i.sage_spc FROM product_catalog_items i
             WHERE i.catalog_id IN ($placeholders) AND i.item_type = 'sage' AND i.sage_spc IS NOT NULL"
        );
        $stmt->execute($catalogIds);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
