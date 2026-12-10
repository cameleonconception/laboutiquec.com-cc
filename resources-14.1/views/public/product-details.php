<?php
    require_once('classes/Layouts/Header.php');
    require_once('classes/API/Products.php');

    $HEADER = new Header();
    $HEADER->setLanguage('fr');
    $HEADER->setTitle('Fiche produit | La Boutique C');
    $HEADER->setDescription('Découvrez ce produit chez La Boutique C de Caméléon conception.');

    $host = $_SERVER['HTTP_HOST'] ?? '';
    $requestUri = $_SERVER['REQUEST_URI'] ?? '';
    $requestPath = parse_url($requestUri, PHP_URL_PATH) ?: '/';
    if ($host !== '' && $requestUri !== '') {
        $HEADER->setCanonicalUrl('https://' . $host . $requestUri);
    }

    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $isSocialCrawler = preg_match('/facebookexternalhit|facebot|twitterbot|linkedinbot|slackbot|discordbot|whatsapp|telegrambot/i', $userAgent) === 1;
    $spc = isset($_GET['spc']) ? trim((string)$_GET['spc']) : '';
    if ($isSocialCrawler && $spc !== '') {
        $products = new Products();
        try {
            $result = $products->getSageProductDetailsBySpc($spc, true);
            $product = $result['product'] ?? [];
            $productName = trim((string)($product['name'] ?? ''));
            if ($productName !== '') {
                $HEADER->setTitle($productName . ' | La Boutique C');

                $rawDescription = (string)($product['description'] ?? '');
                $decodedDescription = base64_decode($rawDescription, true);
                $description = $decodedDescription !== false ? $decodedDescription : $rawDescription;
                $description = trim(preg_replace('/\s+/', ' ', strip_tags($description)));
                if ($description === '') {
                    $description = 'Découvrez ' . $productName . ' chez La Boutique C de Caméléon conception.';
                }
                $HEADER->setDescription(substr($description, 0, 300));
            }

            $imageUrl = (string)($product['imgUrl'] ?? '');
            $imageScheme = strtolower((string)parse_url($imageUrl, PHP_URL_SCHEME));
            if (filter_var($imageUrl, FILTER_VALIDATE_URL) && in_array($imageScheme, ['http', 'https'], true)) {
                $HEADER->setImage($imageUrl);
            }
        } catch (Throwable $e) {
            error_log('Impossible de préparer les métadonnées de partage du produit Sage ' . $spc . ' : ' . $e->getMessage());
        }
    } elseif ($isSocialCrawler) {
        $pidRaw = isset($_GET['pid']) ? trim((string)$_GET['pid']) : '';
        $pid = ($pidRaw !== '' && filter_var($pidRaw, FILTER_VALIDATE_INT) !== false) ? (int)$pidRaw : null;
        $sku = isset($_GET['sku']) ? trim((string)$_GET['sku']) : '';

        try {
            $productMetadata = (new Products())->getPublicProductMetadata($pid, $sku);
            if ($productMetadata !== null && trim($productMetadata['name']) !== '') {
                $productName = trim($productMetadata['name']);
                $HEADER->setTitle($productName . ' | La Boutique C');

                $description = $productMetadata['description'];
                if ($description === '') {
                    $description = 'Découvrez ' . $productName . ' chez La Boutique C de Caméléon conception.';
                }
                $HEADER->setDescription(substr($description, 0, 300));

                if (!empty($productMetadata['image']) && $host !== '') {
                    $appBasePath = rtrim(dirname(dirname($requestPath)), '/');
                    $imagePath = $appBasePath . '/static-resources/products/'
                        . rawurlencode($productMetadata['sku']) . '/'
                        . rawurlencode($productMetadata['image']);
                    $HEADER->setImage('https://' . $host . $imagePath);
                }
            }
        } catch (Throwable $e) {
            error_log('Impossible de préparer les métadonnées de partage du produit local : ' . $e->getMessage());
        }
    }

    $HEADER->addJsFile('/api/GET/sage-color-translation.js');
    $HEADER->addJsFile('/api/GET/product-description.js');
    $HEADER->addJsFile('/api/GET/product-details.js');
    $HEADER->addJsFile('/api/POST/add-product-to-cart.js');
    if ($admin) {
        $HEADER->addJsFile('/api/GET/product-catalogs.js');
        $HEADER->addCssFile('/section/main/superAdmin.css');
    }

    $HEADER->validateHeader();

    $activePage = '';
    
    require_once($absoluteResources.'/layouts/header.php');
    require_once($absoluteResources.'/layouts/nav.php');
?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/fabric.js/5.3.1/fabric.min.js"></script>

<main>
     <section class="contentPage" data-admin="<?php echo $admin ? 'true' : 'false'; ?>">
        <div id="product-details-container">

        </div>
        <?php if ($admin && $spc !== ''): ?>
            <button type="button" id="superAdmin-editProductBtn" aria-label="Modifier les catalogues" aria-expanded="false">
                <img class="icons" src="<?php echo $underLevelString; ?>static-resources/default/icons/black/filter-2.png"
                     data-edit-icon="<?php echo $underLevelString; ?>static-resources/default/icons/black/filter-2.png"
                     data-close-icon="<?php echo $underLevelString; ?>static-resources/default/icons/black/x.png" alt="">
            </button>
            <div class="fullBlurBg" id="sage-catalog-overlay">
                <form id="sage-product-catalog-form" onsubmit="return false;">
                    <div id="product-catalog-manager"></div>
                    <button class="secondary" type="button" onclick="location.reload()">Annuler</button>
                </form>
            </div>
        <?php elseif ($admin): ?>
            <div id="product-catalog-manager"></div>
        <?php endif; ?>
     </section>
</main>


<?php
    require_once($absoluteResources.'/layouts/footer.php');
?>






