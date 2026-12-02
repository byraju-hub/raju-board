// 화면에 보이는 날짜·크기 모양

/** '2026-12-24 19:30:00' → '12월 24일 19:30' (올해가 아니면 '2025. 12. 24.') */
export function date(s: string | null | undefined, withTime = false): string {
	if (!s) return '';
	const d = new Date(s.replace(' ', 'T'));
	if (isNaN(d.getTime())) return s;
	const now = new Date();
	const hm = `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
	const day = d.getFullYear() === now.getFullYear() ? `${d.getMonth() + 1}월 ${d.getDate()}일` : `${d.getFullYear()}. ${d.getMonth() + 1}. ${d.getDate()}.`;
	return withTime ? `${day} ${hm}` : day;
}

/** DB 시각 → <input type="datetime-local"> 값 */
export const toLocalInput = (s: string | null | undefined) => (s ? s.replace(' ', 'T').slice(0, 16) : '');

/** <input type="datetime-local"> 값 → 서버에 보낼 값 */
export const fromLocalInput = (s: string) => (s ? s.replace('T', ' ') : '');

export function size(n: number): string {
	if (n < 1024) return `${n}B`;
	if (n < 1024 * 1024) return `${(n / 1024).toFixed(0)}KB`;
	if (n < 1024 * 1024 * 1024) return `${(n / 1024 / 1024).toFixed(1)}MB`;
	return `${(n / 1024 / 1024 / 1024).toFixed(2)}GB`;
}

export const STATE_LABEL: Record<string, string> = { published: '게시됨', scheduled: '예약', draft: '임시 저장', trash: '휴지통' };
export const ROLE_LABEL: Record<string, string> = { admin: '관리자', editor: '편집자', writer: '작성자', reader: '열람자' };
export const ROLE_HINT: Record<string, string> = {
	editor: '그 게시판의 모든 글을 고치고, 상단 고정과 완전히 지우기를 할 수 있습니다.',
	writer: '글을 쓰고 자기 글을 고칠 수 있습니다.',
	reader: '"지정한 사람만" 게시판을 읽을 수 있습니다.'
};
