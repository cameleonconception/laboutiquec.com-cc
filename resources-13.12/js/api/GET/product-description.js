function initializeProductDescription(container) {
    const wrapper = container.querySelector('.product-description');
    const content = container.querySelector('#product-description-content');
    const description = container.querySelector('.product-description-text');
    const preview = container.querySelector('.product-description-preview');
    const toggle = container.querySelector('.product-description-toggle');
    let lastWidth = 0;

    const collapse = () => {
        content.hidden = false;
        preview.hidden = true;
        wrapper.appendChild(toggle);
        toggle.hidden = true;

        const lineHeight = parseFloat(getComputedStyle(description).lineHeight);
        const needsPreview = description.getBoundingClientRect().height > lineHeight * 2.5 + 0.5
            || content.querySelector('.sage-pricing-details');
        if (!needsPreview) return;

        const text = Array.from(description.innerText.replace(/\s+/g, ' ').trim());
        content.hidden = true;
        preview.hidden = false;
        toggle.hidden = false;
        toggle.textContent = 'Voir plus';
        const excerpt = document.createTextNode('');
        const more = document.createElement('span');
        more.className = 'product-description-preview-more';
        more.append(document.createTextNode('  ......  '), toggle);
        preview.replaceChildren(excerpt, more);

        const previewLineHeight = parseFloat(getComputedStyle(preview).lineHeight);
        const fits = () => {
            const previewRect = preview.getBoundingClientRect();
            const moreRect = more.getBoundingClientRect();
            const onThirdLine = moreRect.top >= previewRect.top + previewLineHeight * 1.5;
            const thirdLineLimit = Math.max(previewRect.width / 2, moreRect.width);
            return previewRect.height <= previewLineHeight * 3 + 0.5
                && (!onThirdLine || moreRect.right - previewRect.left <= thirdLineLimit + 0.5);
        };
        let low = 0;
        let high = text.length;
        while (low < high) {
            const middle = Math.ceil((low + high) / 2);
            excerpt.textContent = text.slice(0, middle).join('').trimEnd();
            if (fits()) {
                low = middle;
            } else {
                high = middle - 1;
            }
        }
        if (low < text.length && low > 0 && !/\s/.test(text[low])) {
            const lastSpace = text.slice(0, low).join('').lastIndexOf(' ');
            if (lastSpace > 0) low = Array.from(text.slice(0, low).join('').slice(0, lastSpace)).length;
        }
        excerpt.textContent = text.slice(0, low).join('').trimEnd();
        while (low > 0 && !fits()) {
            const currentText = text.slice(0, low).join('').trimEnd();
            const lastSpace = currentText.lastIndexOf(' ');
            low = lastSpace > 0 ? Array.from(currentText.slice(0, lastSpace)).length : low - 1;
            excerpt.textContent = text.slice(0, low).join('').trimEnd();
        }
    };

    toggle.addEventListener('click', () => {
        const expanded = toggle.getAttribute('aria-expanded') === 'true';
        toggle.setAttribute('aria-expanded', String(!expanded));
        if (expanded) {
            collapse();
        } else {
            content.hidden = false;
            preview.hidden = true;
            wrapper.appendChild(toggle);
            toggle.textContent = 'Voir moins';
        }
    });

    const observer = new ResizeObserver(() => {
        if (!wrapper.isConnected) {
            observer.disconnect();
        } else if (wrapper.clientWidth && wrapper.clientWidth !== lastWidth) {
            lastWidth = wrapper.clientWidth;
            if (toggle.getAttribute('aria-expanded') === 'false') collapse();
        }
    });
    observer.observe(wrapper);
    if (wrapper.clientWidth) {
        lastWidth = wrapper.clientWidth;
        collapse();
    }
}
