// 글쓰기 화면 자동 시험: 시험 사이트를 진짜 크롬으로 열어 글을 쓰고, 저장된 결과를 API 로 확인한다.
// 직접 돌리지 않고 php tests/run.php --editor 가 시험 사이트를 띄운 뒤 부른다. 크롬이 설치되어 있어야 한다.
import { chromium } from 'playwright-core';

const BASE = process.argv[2] ?? 'http://127.0.0.1:8096';
const [ID, PW] = ['admin', 'admin-pass-1']; // tests/run.php 가 만든 시험 계정
let pass = 0;
let fail = 0;
const ok = (cond, what, extra = '') => {
	if (cond) pass++;
	else fail++;
	console.log(`  ${cond ? '✓' : '✗'} ${what}${cond || extra === '' ? '' : `\n      ${typeof extra === 'string' ? extra : JSON.stringify(extra)}`}`);
};

const browser = await chromium.launch({ channel: 'chrome' });
const ctx = await browser.newContext({ locale: 'ko-KR' });
const page = await ctx.newPage();
page.setDefaultTimeout(15000);
page.on('dialog', (d) => d.accept());

await page.goto(`${BASE}/auth/login?app=board&return=%2Fboard%2Fadmin%2F&level=2`);
await page.fill('input[name=login_id]', ID);
await page.fill('input[type=password]', PW);
await page.press('input[type=password]', 'Enter');
await page.waitForURL('**/board/admin/**');

const csrf = (await (await ctx.request.get(`${BASE}/board/api/me`)).json()).data.csrf;
const api = async (method, path, data) => (await ctx.request.fetch(`${BASE}/board/api${path}`, { method, data, headers: { 'X-CSRF-Token': csrf } })).json();
const get = async (id) => (await api('GET', `/posts/${id}`)).data;
const create = async (data) => (await api('POST', '/posts', data)).data;
const boards = (await api('GET', '/boards')).data;
const notice = boards.find((b) => b.kind === 'normal' && b.read_level === 'public' && b.enabled);
const gallery = boards.find((b) => b.kind === 'gallery' && b.enabled);

/** 조건이 맞을 때까지 기다린다 (최대 ms) */
const until = async (fn, ms) => {
	for (const end = Date.now() + ms; Date.now() < end; await page.waitForTimeout(300)) if (await fn()) return true;
	return !!(await fn());
};
const title = page.locator('input.title');
const button = (name) => page.locator('.acts').getByRole('button', { name, exact: true });
const open = async (id) => {
	await page.goto('about:blank');
	await page.goto(`${BASE}/board/admin/#/p/${id}`);
	await title.waitFor();
};
const wait = (ms) => new Promise((f) => setTimeout(f, ms));

/** 단색 사진 (브라우저의 canvas 로 만든다) */
const photo = async (name, color) => ({
	name,
	mimeType: 'image/jpeg',
	buffer: Buffer.from(
		await page.evaluate((c) => {
			const cv = document.createElement('canvas');
			cv.width = cv.height = 80;
			const x = cv.getContext('2d');
			x.fillStyle = c;
			x.fillRect(0, 0, 80, 80);
			return cv.toDataURL('image/jpeg').split(',')[1];
		}, color),
		'base64'
	)
});

const tests = {
	async '저절로 저장'() {
		const p = await create({ board_id: notice.id });
		await open(p.id);
		// 저장이 도는 동안에도 계속 고친다: 저장을 느리게 만들어 겹치게 한다
		const slow = async (r) => {
			await wait(1500);
			await r.continue();
		};
		await page.route(`**/api/posts/${p.id}`, slow);
		await Promise.all([page.waitForRequest((r) => r.method() === 'PUT'), title.pressSequentially('첫 글자')]);
		await title.pressSequentially(' 그리고 더 쓴 글자 ', { delay: 60 });
		ok(await until(async () => (await get(p.id)).title === '첫 글자 그리고 더 쓴 글자', 10000), '저장하는 동안 더 쓴 내용도 이어서 저절로 저장', (await get(p.id)).title);
		await page.waitForTimeout(1000);
		ok((await title.inputValue()) === '첫 글자 그리고 더 쓴 글자 ', '저절로 저장이 쓰던 칸을 바꾸지 않음 (제목 끝의 빈칸)', await title.inputValue());
		await page.unroute(`**/api/posts/${p.id}`, slow);

		// 연결이 끊겨 실패해도, 아무것도 누르지 않아도 다시 저장한다
		let sent = 0;
		const drop = (r) => (r.request().method() === 'PUT' && sent++ === 0 ? r.abort() : r.continue());
		await page.route(`**/api/posts/${p.id}`, drop);
		await title.fill('끊긴 뒤에도 저장');
		ok((await until(async () => (await get(p.id)).title === '끊긴 뒤에도 저장', 25000)) && sent >= 2, '저장에 실패하면 잠시 뒤 저절로 다시 저장', { sent });
		await page.unroute(`**/api/posts/${p.id}`, drop);
	},

	async '미리 보기'() {
		const p = await create({ board_id: notice.id, title: '게시된 제목', body: '<p>게시된 본문</p>', status: 'published' });
		await open(p.id);
		await title.fill('고치다 만 제목');
		const [pop] = await Promise.all([ctx.waitForEvent('page'), button('미리 보기').click()]);
		const shown = await pop.locator('.rb-post').innerText();
		ok(shown.includes('고치다 만 제목') && shown.includes('게시된 본문') && shown.includes('저장하지 않은'), '저장하지 않은 내용을 새 창에 보여 줌', shown);
		await pop.close();
		const html = await (await ctx.request.get(BASE + p.url)).text();
		ok((await get(p.id)).title === '게시된 제목' && html.includes('게시된 제목') && !html.includes('고치다 만 제목'), '미리 보기만 해서는 게시된 글이 바뀌지 않음');
	},

	async '게시 내리기와 다시 게시'() {
		const old = '2020-05-05 10:00:07';
		const p = await create({ board_id: notice.id, title: '옛 글', body: '<p>본문</p>', status: 'published', published_at: old });
		await open(p.id);
		await button('게시 내리기').click();
		await button('게시하기').waitFor();
		ok((await get(p.id)).state === 'draft', '게시를 내림');
		await title.fill('옛 글 고침');
		await until(async () => (await get(p.id)).title === '옛 글 고침', 8000);
		await button('게시하기').click();
		await page.waitForURL(`**/#/b/${notice.id}`);
		let now = await get(p.id);
		ok(now.state === 'published' && now.title === '옛 글 고침' && now.published_at === old, '다시 게시해도 원래 게시 시각이 남음 (그 사이 저절로 저장해도)', now.published_at);
		await open(p.id);
		await button('게시 내리기').click();
		await page.getByLabel('원래 게시 시각 그대로').uncheck();
		await button('게시하기').click();
		await page.waitForURL(`**/#/b/${notice.id}`);
		now = await get(p.id);
		ok(now.state === 'published' && !now.published_at.startsWith('2020'), '체크를 끄면 지금 시각으로 게시', now.published_at);
	},

	async '사진 올리기'() {
		const p = await create({ board_id: gallery.id, title: '사진 글' });
		await open(p.id);
		const files = [];
		for (const c of ['red', 'green', 'blue']) files.push(await photo(`${c}.jpg`, c));
		const slow = async (r) => {
			await wait(1200);
			await r.continue();
		};
		await page.route('**/files', slow);
		await page.locator('.drop input[type=file]').setInputFiles(files);
		await page.getByText('올리는 중').waitFor();
		ok(await button('게시하기').isDisabled(), '올리는 동안에는 게시할 수 없음');
		await page.locator('.drop ol li').nth(2).waitFor();
		await page.getByText('올리는 중').waitFor({ state: 'detached' });
		await page.unroute('**/files', slow);
		await page.locator('.drop ol li').nth(1).getByRole('button', { name: '대표로' }).click();
		await title.fill('사진 글 고침');
		await button('게시하기').click();
		await page.waitForURL(`**/#/b/${gallery.id}`);
		const now = await get(p.id);
		const names = now.images.map((f) => f.name).join();
		ok(now.state === 'published' && now.title === '사진 글 고침' && names === 'red.webp,green.webp,blue.webp', '세 장이 고른 순서대로 남고, 혼자 쓰는데 충돌이라고 하지 않음', names);
		ok(now.cover_file_id === now.images[1].id, '고른 대표 사진이 남음', now.cover_file_id);
	},

	async '같이 고칠 때'() {
		const p = await create({ board_id: notice.id, title: '함께', status: 'published' });
		await open(p.id);
		await api('PUT', `/posts/${p.id}`, { title: '다른 사람이 고침' });
		await title.fill('내가 고침');
		await button('저장').click();
		await page.getByRole('button', { name: '내 내용으로 덮어쓰기' }).waitFor();
		ok((await get(p.id)).title === '다른 사람이 고침', '다른 곳에서 먼저 바뀌었으면 덮어쓰지 않고 알림');
		await page.getByRole('button', { name: '내 내용으로 덮어쓰기' }).click();
		ok(await until(async () => (await get(p.id)).title === '내가 고침', 5000), '덮어쓰기를 고르면 내 내용으로 저장');
	},

	async '새 글 새로고침'() {
		await page.goto(`${BASE}/board/${notice.slug}/write`);
		await page.waitForURL(/write\/\d+$/);
		const inner = page.frameLocator('#rb-write-frame').locator('input.title');
		await inner.waitFor();
		await page.reload();
		await inner.waitFor();
		ok(true, '아무것도 쓰지 않고 새로고침해도 편집기가 다시 열림');
		await page.goto(`${BASE}/board/`);
		await page.goBack();
		await inner.waitFor();
		ok(true, '다른 화면에 갔다가 뒤로 와도 편집기가 열림');
	},

	async '표와 링크'() {
		const p = await create({ board_id: notice.id, title: '표' });
		await open(p.id);
		const area = page.locator('.ProseMirror');
		await area.click();
		await page.getByRole('button', { name: '표 넣기' }).click();
		await page.keyboard.type('시간');
		await page.keyboard.press('Tab');
		await page.keyboard.type('장소');
		await page.getByRole('button', { name: '줄 추가' }).click();
		await page.getByRole('button', { name: '칸 지우기' }).click();
		const shape = [await area.locator('tr').count(), await area.locator('tr').first().locator('th').count()].join();
		ok(shape === '4,2', '표를 넣고 줄을 더하고 칸을 지움', shape);
		await page.evaluate(() => {
			const d = new DataTransfer();
			d.setData('text/html', '<table><tr><td>주일예배</td><td>11시</td></tr></table>');
			d.items.add(new File(['x'], 'image.png', { type: 'image/png' }));
			const el = document.querySelector('.ProseMirror');
			getSelection().selectAllChildren(el);
			el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: d, bubbles: true, cancelable: true }));
		});
		// 한글 입력 상태의 맥: key 는 'ㄴ', 자판 자리는 S
		const saved = page.waitForResponse((r) => r.request().method() === 'PUT', { timeout: 1500 });
		await page.evaluate(() => window.dispatchEvent(new KeyboardEvent('keydown', { key: 'ㄴ', code: 'KeyS', metaKey: true, bubbles: true, cancelable: true })));
		ok(await saved.then(() => true, () => false), '한글 입력 상태에서도 Ctrl+S 로 저장');
		const body = (await get(p.id)).body;
		ok(/<td>.*주일예배.*<\/td>\s*<td>.*11시/s.test(body) && !body.includes('<img'), '엑셀에서 복사한 표는 그림이 아니라 표로 들어감', body);
	}
};

for (const [name, run] of Object.entries(tests)) {
	try {
		await run();
	} catch (e) {
		ok(false, `${name}: 끝까지 하지 못함`, String(e.message).split('\n').slice(0, 4).join(' '));
	}
}
await browser.close();
console.log(`  글쓰기 화면: ${fail ? `실패 ${fail}, ` : ''}통과 ${pass}`);
process.exit(fail ? 1 : 0);
