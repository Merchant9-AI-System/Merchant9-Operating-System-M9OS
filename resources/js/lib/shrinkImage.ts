/**
 * Kecilkan gambar telefon sebelum muat naik (sisi terpanjang `maxSide`, JPEG) supaya beberapa gambar tidak melebihi
 * had muat naik pelayan. Gagal dibaca -> fail asal dipulangkan (pelayan tetap mengesahkan jenis & saiz).
 */
export async function shrinkImage(file: File, maxSide = 1600, quality = 0.8): Promise<File> {
    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d')?.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();

        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));

        return blob && blob.size < file.size ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
    } catch {
        return file;
    }
}

/** Pratonton sebagai `data:` URL - CSP aplikasi tidak membenarkan `blob:` pada img-src. */
export function readAsDataUrl(file: File): Promise<string> {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(file);
    });
}
