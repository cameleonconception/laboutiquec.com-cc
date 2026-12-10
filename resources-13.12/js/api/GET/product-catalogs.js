(() => {
    const manager = document.getElementById('product-catalog-manager');
    if (!manager) return;

    const editButton = document.getElementById('superAdmin-editProductBtn');
    const editOverlay = document.getElementById('sage-catalog-overlay');
    if (editButton && editOverlay) {
        const editIcon = editButton.querySelector('img');
        editButton.addEventListener('click', () => {
            const opening = editOverlay.style.display !== 'flex';
            editOverlay.style.display = opening ? 'flex' : 'none';
            editButton.setAttribute('aria-expanded', String(opening));
            if (editIcon) editIcon.src = opening ? editIcon.dataset.closeIcon : editIcon.dataset.editIcon;
        });
    }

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
            <label class="catalog-admin-label" style="display:none;">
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
        <dialog class="catalog-edit-dialog" aria-labelledby="catalog-edit-title">
            <h1 id="catalog-edit-title">Modifier le catalogue</h1>
            <p>Les modifications d’un catalogue existant s’appliquent à tous ses produits.</p>
            <label for="catalog-edit-name">Nom du catalogue</label>
            <input id="catalog-edit-name" type="text" maxlength="255">
            <label class="catalog-edit-option"><input id="catalog-edit-admin" type="checkbox"> Réservé aux administrateurs</label>
            <label class="catalog-edit-option"><input id="catalog-edit-hidden" type="checkbox"> Cacher de la liste publique (accessible par URL)</label>
            <p class="catalog-edit-message" role="status"></p>
            <div class="catalog-edit-actions">
                <button type="button" id="catalog-edit-save">Enregistrer</button>
                <button type="button" id="catalog-edit-cancel" class="secondary">Annuler</button>
            </div>
        </dialog>
    `;

    const nameInput = manager.querySelector('#new-product-catalog');
    const adminInput = manager.querySelector('#new-product-catalog-admin');
    const addButton = manager.querySelector('#new-product-catalog-btn');
    const saveButton = manager.querySelector('#save-product-catalogs');
    const list = manager.querySelector('#product-catalogs-list');
    const tags = manager.querySelector('#ownedCatalog');
    const message = manager.querySelector('.product-catalog-manager__message');
    const dialog = manager.querySelector('.catalog-edit-dialog');
    const editName = manager.querySelector('#catalog-edit-name');
    const editAdmin = manager.querySelector('#catalog-edit-admin');
    const editHidden = manager.querySelector('#catalog-edit-hidden');
    const editSave = manager.querySelector('#catalog-edit-save');
    const editCancel = manager.querySelector('#catalog-edit-cancel');
    const editMessage = manager.querySelector('.catalog-edit-message');
    let editingId = null;
    let messageTimeout;

    function setMessage(text, isError = false, duration = 0) {
        clearTimeout(messageTimeout);
        message.textContent = text;
        message.classList.toggle('error', isError);
        if (duration > 0) {
            messageTimeout = setTimeout(() => { message.textContent = ''; }, duration);
        }
    }

    function setPending(value) {
        pending = value;
        nameInput.disabled = value;
        adminInput.disabled = value;
        addButton.disabled = value;
        if (saveButton) saveButton.disabled = value;
        editSave.disabled = value;
        editCancel.disabled = value;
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
            label.textContent = catalog.name
                + (Number(catalog.admin_only) === 1 ? ' (admin)' : '')
                + (Number(catalog.hidden_from_public) === 1 ? ' (caché)' : '');
            const edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'deleteBtn catalog-edit-button';
            edit.setAttribute('aria-label', `Modifier ${catalog.name}`);
            const icon = document.createElement('img');
            icon.src = '../static-resources/default/icons/white/filter-2.png';
            icon.alt = '';
            edit.appendChild(icon);
            edit.addEventListener('click', () => openEditor(catalog));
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
            tag.append(label, edit, remove);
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
            catalog = { id: nextTemporaryId--, name, admin_only: adminInput.checked ? 1 : 0, hidden_from_public: 0 };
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
                return {
                    name: catalog.name,
                    adminOnly: Number(catalog.admin_only) === 1,
                    hiddenFromPublic: Number(catalog.hidden_from_public) === 1
                };
            })
        };
    }

    function openEditor(catalog) {
        editingId = Number(catalog.id);
        editName.value = catalog.name;
        editAdmin.checked = Number(catalog.admin_only) === 1;
        editHidden.checked = Number(catalog.hidden_from_public) === 1;
        editMessage.textContent = '';
        dialog.showModal();
        editName.focus();
    }

    async function saveCatalog() {
        if (pending || editingId === null) return;
        const name = editName.value.trim();
        if (!name) {
            editMessage.textContent = 'Le nom du catalogue ne peut pas être vide.';
            return;
        }
        if (availableCatalogs.some(catalog => Number(catalog.id) !== editingId
            && catalog.name.localeCompare(name, 'fr', { sensitivity: 'accent' }) === 0)) {
            editMessage.textContent = 'Un catalogue porte déjà ce nom.';
            return;
        }
        const changes = {
            name,
            adminOnly: editAdmin.checked,
            hiddenFromPublic: editHidden.checked
        };
        setPending(true);
        editMessage.textContent = '';
        try {
            const updated = editingId < 0
                ? { id: editingId, name, admin_only: Number(changes.adminOnly), hidden_from_public: Number(changes.hiddenFromPublic) }
                : (await sendRequest({ action: 'update', id: editingId, ...changes })).catalog;
            if (!updated || Number(updated.id) !== editingId) {
                throw new Error('La réponse du serveur est invalide. Rechargez la page.');
            }
            availableCatalogs = availableCatalogs.map(catalog =>
                Number(catalog.id) === editingId ? updated : catalog
            );
            render();
            dialog.close();
            setMessage(editingId < 0 ? '' : 'Catalogue modifié pour tous ses produits.', false, editingId < 0 ? 0 : 3000);
        } catch (error) {
            editMessage.textContent = `Erreur : ${error.message}`;
        } finally {
            setPending(false);
        }
    }

    editSave.addEventListener('click', saveCatalog);
    editCancel.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        if (pending) event.preventDefault();
    });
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
            window.location.reload();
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
