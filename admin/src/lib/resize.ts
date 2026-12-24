// 사진을 올리기 전에 브라우저에서 줄인다 (긴 변 2560px, JPEG). 휴대폰 사진(10MB 안팎)을 1MB 안팎으로 줄여 올리는 시간을 아낀다.
// 서버가 다시 WebP 보기용(1920px)·목록용(480px)으로 만들고 원본은 버리므로, 여기서는 넉넉하게 줄인다.
// 브라우저가 읽지 못하는 형식은 그대로 올리고 서버가 판단한다 (HEIC 는 사파리만 읽을 수 있어 JPEG 로 바꿔 올린다).

const MAX = 2560;

/** 본문이나 갤러리에 넣을 수 있는 사진인가 (HEIC 는 윈도에서 형식이 비어 오기도 해서 이름도 본다. SVG 는 서버가 받지 않는다) */
export const isPhoto = (f: File) => (f.type.startsWith('image/') && f.type !== 'image/svg+xml') || /\.(jpe?g|png|gif|webp|heic|heif)$/i.test(f.name);

export async function shrinkImage(file: File): Promise<{ blob: Blob; name: string }> {
	if (!/^image\/(jpeg|png|webp|bmp|heic|heif)$/.test(file.type)) return { blob: file, name: file.name };
	let bmp: ImageBitmap;
	try {
		bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
	} catch {
		return { blob: file, name: file.name };
	}
	const scale = Math.min(1, MAX / Math.max(bmp.width, bmp.height));
	// 이미 작고 가벼우면 그대로 (PNG 의 투명 배경도 지킨다)
	if (scale === 1 && file.size < 3 * 1024 * 1024) {
		bmp.close();
		return { blob: file, name: file.name };
	}
	const w = Math.round(bmp.width * scale);
	const h = Math.round(bmp.height * scale);
	const canvas = document.createElement('canvas');
	canvas.width = w;
	canvas.height = h;
	const ctx = canvas.getContext('2d');
	if (!ctx) return { blob: file, name: file.name };
	ctx.fillStyle = '#fff'; // 투명한 부분은 흰 바탕으로 (JPEG)
	ctx.fillRect(0, 0, w, h);
	ctx.imageSmoothingQuality = 'high';
	ctx.drawImage(bmp, 0, 0, w, h);
	bmp.close();
	const blob = await new Promise<Blob | null>((r) => canvas.toBlob(r, 'image/jpeg', 0.9));
	if (!blob || blob.size >= file.size) return { blob: file, name: file.name };
	return { blob, name: file.name.replace(/\.[^.]+$/, '') + '.jpg' };
}
