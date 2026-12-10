-- À appliquer après 2026_12_09_create_product_catalogs.sql.
ALTER TABLE `product_catalogs`
  ADD COLUMN `hidden_from_public` tinyint(1) NOT NULL DEFAULT 0;
