// 화면 아래에 잠깐 보이는 알림
class Toast {
	text = $state('');
	bad = $state(false);
	private t: ReturnType<typeof setTimeout> | undefined;
	show(text: string, bad = false) {
		this.text = text;
		this.bad = bad;
		clearTimeout(this.t);
		this.t = setTimeout(() => (this.text = ''), bad ? 6000 : 2500);
	}
}
export const toast = new Toast();
