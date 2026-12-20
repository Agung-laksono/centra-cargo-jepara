/**
 * Kompres HTMLCanvasElement menjadi File avatar ringan (WebP/JPEG, target <= maxBytes).
 *
 * @param {HTMLCanvasElement} sourceCanvas
 * @param {{ maxBytes?: number }} [options]
 * @returns {Promise<{ file: File, previewUrl: string, sizeBytes: number }>}
 */
export async function compressCanvasToAvatarFile(sourceCanvas, { maxBytes = 65 * 1024 } = {}) {
    const renderBlob = (canvas, mimeType, quality) =>
        new Promise((resolve) => {
            canvas.toBlob((blob) => resolve(blob), mimeType, quality);
        });

    const scaleDownCanvas = (canvas, targetDim) => {
        const scaled = document.createElement('canvas');
        scaled.width = targetDim;
        scaled.height = targetDim;
        const ctx = scaled.getContext('2d');
        ctx.drawImage(canvas, 0, 0, targetDim, targetDim);
        return scaled;
    };

    const supportsWebp = await canEncodeWebp();
    const mimeType = supportsWebp ? 'image/webp' : 'image/jpeg';
    const ext = supportsWebp ? 'webp' : 'jpg';

    let workingCanvas = sourceCanvas;
    if (mimeType === 'image/jpeg') {
        const flat = document.createElement('canvas');
        flat.width = sourceCanvas.width;
        flat.height = sourceCanvas.height;
        const ctx = flat.getContext('2d');
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(0, 0, flat.width, flat.height);
        ctx.drawImage(sourceCanvas, 0, 0);
        workingCanvas = flat;
    }

    let blob = null;
    for (const q of [0.8, 0.68, 0.56, 0.44]) {
        const candidate = await renderBlob(workingCanvas, mimeType, q);
        if (!candidate) continue;
        blob = candidate;
        if (candidate.size <= maxBytes) break;
    }

    if (blob && blob.size > maxBytes && workingCanvas.width > 280) {
        const smallerCanvas = scaleDownCanvas(workingCanvas, 280);
        const smaller = await renderBlob(smallerCanvas, mimeType, 0.55);
        if (smaller && smaller.size < blob.size) {
            blob = smaller;
        }
    }

    if (!blob) {
        throw new Error('Gagal mengompres gambar.');
    }

    const file = new File([blob], `avatar-${Date.now()}.${ext}`, { type: mimeType });
    const previewUrl = URL.createObjectURL(blob);

    return { file, previewUrl, sizeBytes: blob.size };
}

/**
 * Kompres dan crop-tengah gambar menjadi avatar persegi ringan (maks 400x400, target <= 65 KB).
 *
 * @param {File|Blob|string} source - File, Blob, atau data URL gambar
 * @param {{ size?: number, maxBytes?: number }} [options]
 * @returns {Promise<{ file: File, previewUrl: string, sizeBytes: number }>}
 */
export async function compressAvatarImage(source, { size = 400, maxBytes = 65 * 1024 } = {}) {
    const { image, revoke } = await loadImageElement(source);

    try {
        const srcW = image.naturalWidth || image.width;
        const srcH = image.naturalHeight || image.height;
        if (!srcW || !srcH) {
            throw new Error('Dimensi gambar tidak valid.');
        }

        const cropSize = Math.min(srcW, srcH);
        const sx = Math.floor((srcW - cropSize) / 2);
        const sy = Math.floor((srcH - cropSize) / 2);
        const targetDim = Math.min(cropSize, size);

        const canvas = document.createElement('canvas');
        canvas.width = targetDim;
        canvas.height = targetDim;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(image, sx, sy, cropSize, cropSize, 0, 0, targetDim, targetDim);

        return await compressCanvasToAvatarFile(canvas, { maxBytes });
    } finally {
        revoke();
    }
}

export function loadImageElement(source) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        let objectUrl = null;

        const revoke = () => {
            if (objectUrl) {
                URL.revokeObjectURL(objectUrl);
                objectUrl = null;
            }
        };

        img.onload = () => resolve({ image: img, revoke });
        img.onerror = () => {
            revoke();
            reject(new Error('Gagal membaca file gambar.'));
        };

        if (typeof source === 'string') {
            img.src = source;
        } else if (source instanceof Blob) {
            objectUrl = URL.createObjectURL(source);
            img.src = objectUrl;
        } else {
            reject(new Error('Sumber gambar tidak dikenali.'));
        }
    });
}

let cachedWebpSupport = null;
function canEncodeWebp() {
    if (cachedWebpSupport !== null) return Promise.resolve(cachedWebpSupport);
    try {
        const canvas = document.createElement('canvas');
        canvas.width = 2;
        canvas.height = 2;
        cachedWebpSupport = canvas.toDataURL('image/webp').startsWith('data:image/webp');
    } catch (e) {
        cachedWebpSupport = false;
    }
    return Promise.resolve(cachedWebpSupport);
}
