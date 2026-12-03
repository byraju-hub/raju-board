// 사이트 틀 안(iframe)에서 열린 편집기: 바깥 화면의 스크롤 하나만 쓰도록 높이를 알려 주고, 바깥이 알려 주는 보이는 영역을 받는다.
// (iframe 안에는 스크롤이 없으므로 sticky·fixed 는 바깥이 알려 준 위치로 직접 맞춘다.)

/** 사이트 틀 안에서 열렸는가: 방문자 화면의 글쓰기·고치기 */
export const embed = typeof window !== 'undefined' && window.parent !== window && new URLSearchParams(location.search).has('embed');

/** 바깥 화면에서 지금 보이는 영역 (이 문서 기준 위·아래 위치) */
export const view = { top: 0, bottom: 800 };
const subs = new Set<() => void>();
export const onView = (fn: () => void) => {
	subs.add(fn);
	return () => subs.delete(fn);
};

/** 시작: 높이를 바깥에 알리고, 보이는 영역을 받는다 */
export function startEmbed() {
	if (!embed) return;
	const send = () => window.parent.postMessage({ rb: 'height', h: Math.ceil(document.body.getBoundingClientRect().height) }, location.origin);
	window.addEventListener('message', (e) => {
		if (e.source !== window.parent || e.origin !== location.origin) return;
		const d = e.data;
		if (d && d.rb === 'view') {
			view.top = Number(d.top) || 0;
			view.bottom = Number(d.bottom) || 0;
			subs.forEach((f) => f());
		}
	});
	new ResizeObserver(send).observe(document.body);
	send();
}

/** 위로 붙는 요소(sticky)를 틀 안에서 흉내 낸다. 틀 밖이면 CSS 의 sticky 가 그대로 일한다. */
export function stickyIn(node: HTMLElement, top = 8) {
	if (!embed) return;
	node.style.position = 'relative';
	node.style.top = 'auto';
	let cur = 0;
	const run = () => {
		const parent = node.parentElement;
		if (!parent) return;
		const nat = node.getBoundingClientRect().top - cur;
		const room = parent.getBoundingClientRect().bottom - nat - node.offsetHeight;
		cur = Math.max(0, Math.min(view.top + top - nat, room));
		node.style.transform = cur ? `translateY(${cur}px)` : '';
	};
	const off = onView(run);
	const ro = new ResizeObserver(run);
	if (node.parentElement) ro.observe(node.parentElement);
	run();
	return {
		destroy() {
			off();
			ro.disconnect();
		}
	};
}
