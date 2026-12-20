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

        const renderBlob = (targetDim, mimeType, quality) => {
            const canvas = document.createElement('canvas');
            canvas.width = targetDim;
            canvas.height = targetDim;
            const ctx = canvas.getContext('2d');
            if (mimeType === 'image/jpeg') {
                ctx.fillStyle = '#FFFFFF';
                ctx.fillRect(0, 0, targetDim, targetDim);
            }
            ctx.drawImage(image, sx, sy, cropSize, cropSize, 0, 0, targetDim, targetDim);

            return new Promise((resolve) => {
                canvas.toBlob((blob) => resolve(blob), mimeType, quality);
            });
        };

        const initialDim = Math.min(cropSize, size);
        const supportsWebp = await canEncodeWebp();
        const mimeType = supportsWebp ? 'image/webp' : 'image/jpeg';
        const ext = supportsWebp ? 'webp' : 'jpg';

        let blob = null;
        for (const q of [0.78, 0.66, 0.54, 0.42]) {
            const candidate = await renderBlob(initialDim, mimeType, q);
            if (!candidate) continue;
            blob = candidate;
            if (candidate.size <= maxBytes) break;
        }

        if (blob && blob.size > maxBytes && initialDim > 280) {
            const smaller = await renderBlob(280, mimeType, 0.55);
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
    } finally {
        revoke();
    }
}

function loadImageElement(source) {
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
