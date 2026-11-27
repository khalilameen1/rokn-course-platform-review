export async function browserDrafts(page, route = '') {
    return page.evaluate(async route => {
        const result = [];
        for (const {name} of await indexedDB.databases()) {
            if (!name?.startsWith('rokn-authoring-')) continue;
            const db = await new Promise((resolve, reject) => {
                const open = indexedDB.open(name);
                open.onsuccess = () => resolve(open.result);
                open.onerror = () => reject(open.error);
            });
            try {
                await new Promise((resolve, reject) => {
                    const tx = db.transaction('drafts');
                    const cursor = tx.objectStore('drafts').openCursor();
                    cursor.onsuccess = () => {
                        if (!cursor.result) return;
                        if (cursor.result.key.includes(route)) result.push(cursor.result.value);
                        cursor.result.continue();
                    };
                    tx.oncomplete = resolve;
                    tx.onerror = () => reject(tx.error);
                });
            } finally { db.close(); }
        }
        return result;
    }, route);
}
