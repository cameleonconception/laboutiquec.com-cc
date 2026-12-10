async function requestSageTextTranslations(texts, url) {
    const response = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ texts })
    });
    const data = await response.json();

    if (!response.ok || !data?.success) {
        throw new Error(data?.error || `La traduction des détails a échoué (HTTP ${response.status}).`);
    }
    if (!Array.isArray(data.translations) || data.translations.length !== texts.length) {
        throw new Error('La réponse de traduction des détails est invalide.');
    }
    return data.translations;
}

async function translateSageColors(colors, url) {
    const encoder = new TextEncoder();
    const translatedColors = new Map();
    let batch = [];
    let batchSize = 0;

    const translateBatch = async () => {
        if (batch.length === 0) return;
        try {
            const translations = await requestSageTextTranslations(batch, url);
            batch.forEach((color, index) => {
                if (typeof translations[index] === 'string' && translations[index].trim()) {
                    translatedColors.set(color, translations[index]);
                } else {
                    console.error('Traduction de couleur Sage invalide :', color);
                }
            });
        } catch (error) {
            console.error('Impossible de traduire les couleurs Sage :', error);
        }
        batch = [];
        batchSize = 0;
    };

    for (const color of new Set(colors)) {
        if (typeof color !== 'string' || !color.trim()) continue;
        const size = encoder.encode(color).length;
        if (size > 10000) {
            console.error('Couleur Sage trop longue pour être traduite :', color);
            continue;
        }
        if (batch.length === 40 || batchSize + size > 20000) {
            await translateBatch();
        }
        batch.push(color);
        batchSize += size;
    }
    await translateBatch();
    return translatedColors;
}
