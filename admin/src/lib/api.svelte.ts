// 서버 호출과 로그인 상태. 로그인·비밀번호 확인은 통합 로그인(raju-auth)이 맡는다.
// 서버가 401 과 주소를 돌려주면 그 주소로 보내고, 돌아온 뒤 보던 화면(# 뒤 주소)을 다시 연다.
import type { Accent, FontUse, Me, MePayload } from './types.ts';

const RETURN_KEY = 'rb_admin_return';

/** 사이트 틀 안(iframe)에서 열렸는가: 방문자 화면의 글쓰기·고치기. 관리 메뉴는 숨기고, 돌아가는 곳은 사이트의 게시판 목록이다. */
import { embed } from './embed.ts';
export { embed };
if (embed) document.documentElement.classList.add('embed');

/** 관리 API 주소. 운영: /board/admin/ 옆의 /board/api. 개발(npm run dev): /board/api 를 시험 사이트로 넘긴다. */
function apiBase(): string {
	if (import.meta.env.DEV) return '/board/api';
	const dir = location.pathname.replace(/[^/]*$/, ''); // /board/admin/
	return dir.replace(/admin\/$/, '') + 'api';
}

export class ApiError extends Error {
	constructor(
		public code: string,
		message: string,
		public status: number
	) {
		super(message);
	}
}

type Json<T> = { ok: boolean; data?: T; error?: { code: string; message: string; url?: string } };

class Api {
	ready = $state(false);
	info = $state<MePayload | null>(null);
	me = $state<Me | null>(null);
	fatal = $state('');
	private csrf = '';

	get isAdmin() {
		return !!this.me?.is_admin;
	}

	private goLogin(url: string) {
		window.dispatchEvent(new Event('rb-before-login')); // 쓰던 글을 브라우저에 보관할 기회
		if (embed) {
			// 틀 안에서는 바깥 화면을 다시 열면 서버가 로그인으로 보냈다가 이 글쓰기 화면으로 되돌려 준다
			window.top!.location.href = window.top!.location.href;
			return;
		}
		try {
			sessionStorage.setItem(RETURN_KEY, location.hash);
		} catch {
			/* 저장소를 못 쓰면 첫 화면으로 돌아온다 */
		}
		location.href = url;
	}

	private async read<T>(res: Response): Promise<T> {
		let json: Json<T> | null = null;
		try {
			json = await res.json();
		} catch {
			/* 호스팅이 요청을 막아 JSON 이 아닌 응답이 온 경우 */
		}
		if (!json) throw new ApiError('bad_response', `서버 응답을 읽지 못했습니다. (${res.status})`, res.status);
		if (!json.ok) {
			if (res.status === 401 && json.error?.url) this.goLogin(json.error.url);
			throw new ApiError(json.error?.code ?? 'error', json.error?.message ?? '요청을 처리하지 못했습니다.', res.status);
		}
		return json.data as T;
	}

	/** 아무것도 쓰지 않고 나온 새 글을 지운다. 창을 닫는 중에도 보내지도록 keepalive. 실패해도 조용히 넘어간다(하루 뒤 서버가 정리). */
	discardEmpty(id: number) {
		try {
			void fetch(apiBase() + `/posts/${id}/discard-empty`, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrf },
				body: '{}'
			}).catch(() => {});
		} catch {
			/* 무시 */
		}
	}

	async call<T = unknown>(method: string, path: string, body?: unknown): Promise<T> {
		let res: Response;
		try {
			res = await fetch(apiBase() + path, {
				method,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', ...(method === 'GET' ? {} : { 'X-CSRF-Token': this.csrf }) },
				body: body === undefined ? undefined : JSON.stringify(body)
			});
		} catch {
			throw new ApiError('network', '서버에 연결하지 못했습니다. 인터넷 연결을 확인해 주세요.', 0);
		}
		return this.read<T>(res);
	}

	get = <T = unknown>(path: string) => this.call<T>('GET', path);
	post = <T = unknown>(path: string, body: unknown = {}) => this.call<T>('POST', path, body);
	put = <T = unknown>(path: string, body: unknown = {}) => this.call<T>('PUT', path, body);
	del = <T = unknown>(path: string) => this.call<T>('DELETE', path);

	/** 파일 올리기. 진행률(0~1)을 onProgress 로 알린다. */
	upload<T = unknown>(path: string, file: Blob, name: string, fields: Record<string, string>, onProgress?: (p: number) => void): Promise<T> {
		return new Promise((resolve, reject) => {
			const fd = new FormData();
			for (const [k, v] of Object.entries(fields)) fd.append(k, v);
			fd.append('file', file, name.normalize('NFC')); // 맥은 한글 이름을 자모로 풀어 준다
			const xhr = new XMLHttpRequest();
			xhr.open('POST', apiBase() + path);
			xhr.setRequestHeader('X-CSRF-Token', this.csrf);
			xhr.upload.onprogress = (e) => e.lengthComputable && onProgress?.(e.loaded / e.total);
			xhr.onerror = () => reject(new ApiError('network', '올리는 중에 연결이 끊겼습니다.', 0));
			xhr.onload = () => {
				const res = new Response(xhr.responseText, { status: xhr.status, headers: { 'Content-Type': 'application/json' } });
				this.read<T>(res).then(resolve, reject);
			};
			xhr.send(fd);
		});
	}

	/** 파일 지우기. 다른 글도 쓰는 사진이면 한 번 더 묻는다. 지웠으면 true */
	async removeFile(id: number): Promise<boolean> {
		try {
			await this.del(`/files/${id}`);
		} catch (e) {
			if (!(e instanceof ApiError && e.code === 'in_use')) throw e;
			if (!confirm(`${e.message} 그래도 지울까요?`)) return false;
			await this.del(`/files/${id}?force=1`);
		}
		return true;
	}

	/** 새 창에 양식(POST)으로 연다. 누른 자리에서 바로 열어야 사파리가 새 창을 막지 않으므로 기다리는 일이 없다. */
	openForm(url: string, fields: Record<string, string>) {
		const f = document.createElement('form');
		f.method = 'post';
		f.action = url;
		f.target = '_blank';
		f.rel = 'noopener';
		for (const [name, value] of Object.entries({ ...fields, csrf: this.csrf })) {
			const i = document.createElement('textarea'); // input 은 줄바꿈을 지운다
			i.name = name;
			i.value = value;
			f.append(i);
		}
		f.hidden = true;
		document.body.append(f);
		f.submit();
		f.remove();
	}

	/** 처음 열 때: 로그인 상태와 설정을 받는다. 로그인이 필요하면 통합 로그인으로 보낸다. */
	async boot() {
		try {
			const p = await this.get<MePayload>('/me');
			this.info = p;
			applyAccent(p.accent);
			applyFont(p.font);
			this.csrf = p.csrf ?? '';
			this.me = p.me;
			if (!p.me && p.login) {
				if (p.login.reason === 'forbidden') this.fatal = p.login.message || '이 프로그램을 쓸 권한이 없습니다.';
				else return this.goLogin(p.login.url);
			}
			// 로그인하고 돌아왔으면 보던 화면으로
			const back = sessionStorage.getItem(RETURN_KEY);
			if (back) {
				sessionStorage.removeItem(RETURN_KEY);
				if (back.startsWith('#/') && back !== location.hash) location.hash = back;
			}
		} catch (e) {
			this.fatal = e instanceof ApiError && e.code === 'not_installed' ? '게시판을 아직 설치하지 않았습니다. 설치 화면(/board/install/)을 먼저 열어 주세요.' : (e as Error).message;
		} finally {
			this.ready = true;
		}
	}

	async logout() {
		try {
			const r = await this.post<{ url: string }>('/auth/logout');
			location.href = r.url;
		} catch (e) {
			alert((e as Error).message);
		}
	}
}

export const api = new Api();

/** 사이트 색을 화면 전체에 (서버가 대비를 맞춘 글자색까지 계산해 준다) */
export function applyAccent(a: Accent | undefined) {
	if (!a) return;
	const r = document.documentElement.style;
	r.setProperty('--accent', a.accent);
	r.setProperty('--accent-ink', a.ink);
	r.setProperty('--accent-text', a.text);
}

/** 웹폰트 CSS 를 한 번만 불러온다 */
export function loadFontCss(url: string | null) {
	if (!url || document.querySelector(`link[data-font="${CSS.escape(url)}"]`)) return;
	const l = document.createElement('link');
	l.rel = 'stylesheet';
	l.href = url;
	l.dataset.font = url;
	document.head.append(l);
}

/** 고른 글꼴을 관리 화면 전체와 편집기 본문에 (방문자 화면과 같은 글꼴) */
export function applyFont(f: FontUse | undefined) {
	if (!f) return;
	loadFontCss(f.css);
	const r = document.documentElement.style;
	// '사이트 글꼴 따르기'는 관리 화면에서는 기본 글꼴로 둔다 (사이트 틀이 없다)
	if (f.family === 'inherit' || f.key === '') {
		r.removeProperty('--font');
		r.removeProperty('--content-font');
	} else {
		r.setProperty('--font', f.family);
		r.setProperty('--content-font', f.family);
	}
}

/** 사이트의 게시판 목록 주소 (머리글·바닥글이 있는 화면) */
export const publicBoardUrl = (slug?: string) => (api.info?.board_url ?? '') + (slug ?? '');

/** 틀 안에서는 바깥 화면 전체를 옮긴다 */
export const leaveTo = (url: string) => {
	(window.top ?? window).location.href = url;
};

/** 실패한 호출의 메시지 */
export const errMsg = (e: unknown) => (e instanceof Error ? e.message : String(e));
