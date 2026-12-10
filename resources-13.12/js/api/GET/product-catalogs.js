(() => {
    const manager = document.getElementById('product-catalog-manager');
    if (!manager) return;

    const endpoint = './../api/superAdmin/POST/product-catalogs';
    const inProductForm = Boolean(manager.closest('#superAdmin-newProductForm'));
    let activeItem = null;
    let availableCatalogs = [];
    let selectedCatalogIds = [];
    let pending = false;
    let nextTemporaryId = -1;

    manager.innerHTML = `
        <div class="catalog-label-row">
            <label for="new-product-catalog">Catalogues</label>
            <label class="catalog-admin-label">
                <input id="new-product-catalog-admin" type="checkbox">
                Réservé aux administrateurs (nouveau catalogue)
            </label>
        </div>
        <div class="flex-row">
            <input list="product-catalogs-list" id="new-product-catalog" maxlength="255" placeholder="Nom du catalogue">
            <button type="button" id="new-product-catalog-btn">+</button>
            <datalist id="product-catalogs-list"></datalist>
        </div>
        <div id="ownedCatalog" class="hidden"></div>
        ${inProductForm ? '' : '<button type="button" id="save-product-catalogs">Enregistrer les catalogues</button>'}
        <p class="product-catalog-manager__message" role="status"></p>
    `;

    const nameInput = manager.querySelector('#new-product-catalog');
    const adminInput = manager.querySelector('#new-product-catalog-admin');
    const addButton = manager.querySelector('#new-product-catalog-btn');
    const saveButton = manager.querySelector('#save-product-catalogs');
    const list = manager.querySelector('#product-catalogs-list');
    const tags = manager.querySelector('#ownedCatalog');
    const message = manager.querySelector('.product-catalog-manager__message');

    function setMessage(text, isError = false) {
        message.textContent = text;
        message.classList.toggle('error', isError);
    }

    function setPending(value) {
        pending = value;
        nameInput.disabled = value;
        adminInput.disabled = value;
        addButton.disabled = value;
        if (saveButton) saveButton.disabled = value;
        tags.querySelectorAll('button').forEach(button => { button.disabled = value; });
    }

    async function sendRequest(payload) {
        const response = await fetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await response.json();
        if (!response.ok || !data.success) {
            throw new Error(data.message || `Erreur HTTP ${response.status}`);
        }
        return data;
    }

    function render() {
        list.replaceChildren();
        availableCatalogs.forEach(catalog => {
            const option = document.createElement('option');
            option.value = catalog.name;
            if (Number(catalog.admin_only) === 1) option.label = 'Réservé aux administrateurs';
            list.appendChild(option);
        });

        tags.replaceChildren();
        selectedCatalogIds.forEach(id => {
            const catalog = availableCatalogs.find(item => Number(item.id) === id);
            if (!catalog) return;
            const tag = document.createElement('div');
            const label = document.createElement('span');
            label.textContent = catalog.name + (Number(catalog.admin_only) === 1 ? ' (admin)' : '');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'deleteBtn';
            remove.textContent = 'x';
            remove.setAttribute('aria-label', `Retirer ${catalog.name}`);
            remove.addEventListener('click', () => {
                selectedCatalogIds = selectedCatalogIds.filter(selected => selected !== id);
                if (id < 0) availableCatalogs = availableCatalogs.filter(item => Number(item.id) !== id);
                render();
                setMessage('');
            });
            tag.append(label, remove);
            tags.appendChild(tag);
        });
        tags.classList.toggle('hidden', tags.children.length === 0);
    }

    function addCatalog() {
        if (!activeItem || pending) return;
        const name = nameInput.value.trim();
        if (!name) {
            setMessage('Le nom du catalogue ne peut pas être vide.', true);
            return;
        }

        let catalog = availableCatalogs.find(item =>
            item.name.localeCompare(name, 'fr', { sensitivity: 'accent' }) === 0
        );
        if (catalog && selectedCatalogIds.includes(Number(catalog.id))) {
            setMessage('Ce catalogue est déjà ajouté.', true);
            return;
        }

        setMessage('');
        if (!catalog) {
            catalog = { id: nextTemporaryId--, name, admin_only: adminInput.checked ? 1 : 0 };
            availableCatalogs.push(catalog);
        }
        selectedCatalogIds.push(Number(catalog.id));
        nameInput.value = '';
        render();
    }

    function getSelection() {
        if (!activeItem || pending) return null;
        return {
            catalogIds: selectedCatalogIds.filter(id => id > 0),
            newCatalogs: selectedCatalogIds.filter(id => id < 0).map(id => {
                const catalog = availableCatalogs.find(item => Number(item.id) === id);
                return { name: catalog.name, adminOnly: Number(catalog.admin_only) === 1 };
            })
        };
    }

    async function saveAssignments() {
        if (!activeItem || pending) return;
        const selection = getSelection();
        const temporaryIds = selectedCatalogIds.filter(id => id < 0);
        setPending(true);
        setMessage('');
        try {
            const data = await sendRequest({
                action: 'assign',
                itemType: activeItem.type,
                itemId: activeItem.id,
                ...selection
            });
            if (!Array.isArray(data.createdCatalogs) || data.createdCatalogs.length !== temporaryIds.length) {
                throw new Error('La réponse des catalogues enregistrés est invalide. Rechargez la page.');
            }
            temporaryIds.forEach((temporaryId, index) => {
                const created = data.createdCatalogs[index];
                availableCatalogs = availableCatalogs.map(catalog =>
                    Number(catalog.id) === temporaryId ? created : catalog
                );
                selectedCatalogIds = selectedCatalogIds.map(id => id === temporaryId ? Number(created.id) : id);
            });
            render();
            setMessage('Catalogues enregistrés.');
        } catch (error) {
            setMessage(`Erreur : ${error.message}`, true);
        } finally {
            setPending(false);
        }
    }

    addButton.addEventListener('click', addCatalog);
    nameInput.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            addCatalog();
        }
    });
    if (saveButton) saveButton.addEventListener('click', saveAssignments);

    window.getSelectedProductCatalogs = getSelection;

    function initialize(data, itemType) {
        const product = itemType === 'sage' ? data.product : data.productDetails;
        const itemId = product && (itemType === 'sage' ? product.spc : product.id);
        if (!itemId || !Array.isArray(data.catalogs) || !Array.isArray(product.catalogIds)) {
            setMessage('Impossible de charger les catalogues de ce produit.', true);
            return;
        }
        activeItem = { type: itemType, id: itemId };
        availableCatalogs = data.catalogs;
        selectedCatalogIds = product.catalogIds.map(Number);
        render();
    }

    window.addEventListener('productLoaded', event => initialize(event.detail, 'local'));
    window.addEventListener('sageProductLoaded', event => initialize(event.detail, 'sage'));
})();
