-- À appliquer sur la base de l'application avant le déploiement des catalogues.
CREATE TABLE `product_catalogs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `admin_only` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_catalogs_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `product_catalog_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `catalog_id` int(11) NOT NULL,
  `item_type` enum('local','sage') NOT NULL,
  `product_id` int(11) DEFAULT NULL,
  `sage_spc` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_catalog_local_item` (`catalog_id`,`product_id`),
  UNIQUE KEY `product_catalog_sage_item` (`catalog_id`,`sage_spc`),
  KEY `product_catalog_items_product` (`product_id`),
  CONSTRAINT `product_catalog_items_catalog_fk`
    FOREIGN KEY (`catalog_id`) REFERENCES `product_catalogs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_catalog_items_product_fk`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
