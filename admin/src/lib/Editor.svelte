<script lang="ts">
	// 본문 편집기 (TipTap). 서버가 저장할 때 허용 목록으로 다시 정리하므로, 여기서는 그 목록 안의 기능만 둔다.
	import { onMount, onDestroy } from 'svelte';
	import { stickyIn } from './embed.ts';
	import { isPhoto } from './resize.ts';
	import { Editor } from '@tiptap/core';
	import { Selection, TextSelection } from '@tiptap/pm/state';
	import StarterKit from '@tiptap/starter-kit';
	import Image from '@tiptap/extension-image';
	import TextAlign from '@tiptap/extension-text-align';
	import { TableKit } from '@tiptap/extension-table';
	import Youtube from '@tiptap/extension-youtube';
	import { Placeholder } from '@tiptap/extensions';
	import { Bold, Italic, Underline, Strikethrough, AlignLeft, AlignCenter, AlignRight, List, ListOrdered, TextQuote, Minus, Link, ImagePlus, SquarePlay, Undo2, Redo2, LoaderCircle, Table, Trash2 } from '@lucide/svelte';

	let {
		value = '',
		onchange,
		onimage,
		onfiles,
		uploading = $bindable(0)
	}: {
		value?: string;
		onchange: (html: string) => void;
		/** 사진 넣기. 올린 뒤 본문에 넣을 주소를 돌려준다. 없으면 사진 단추를 숨긴다(갤러리는 사진을 따로 관리). */
		onimage?: (file: File) => Promise<string | null>;
		/** 편집기에 끌어다 놓은 것 중 사진이 아닌 파일 (첨부파일로 보낸다) */
		onfiles?: (files: File[]) => void;
		/** 아직 올리고 있는 사진 수. 0 이 아닐 때 저장하면 그 사진이 빠지므로 바깥에서 저장을 막는다. */
		uploading?: number;
	} = $props();

	let el: HTMLDivElement;
	let fileInput = $state<HTMLInputElement>();
	let editor = $state<Editor | null>(null);
	let tick = $state(0); // 단추의 눌림 상태를 다시 그리기 위한 값

	// 저장된 본문은 <div><iframe> 모양이라(서버가 data- 속성을 지움) 그 모양도 영상으로 읽는다
	const YoutubeBody = Youtube.extend({
		parseHTML() {
			return [{ tag: 'div[data-youtube-video] iframe' }, { tag: 'iframe[src*="youtube"]' }];
		}
	});

	// 사진이 들어갈 자리들. 올리는 동안 본문을 고쳐도 자리가 따라 움직인다.
	type Spot = { pos: number; touched?: boolean }; // touched: 올리는 동안 사용자가 본문을 고치거나 커서를 옮겼다
	const spots = new Set<Spot>();

	/**
	 * 사진 한 장을 자리에 넣고, 자리를 그 사진 바로 뒤로 옮긴다.
	 * (setImage 는 넣은 사진을 선택한 상태로 두어, 이어서 넣으면 다음 사진이 앞 사진을 갈아 치운다. 그래서 자리를 따로 센다.)
	 */
	function placeImage(spot: Spot, src: string) {
		if (!editor || editor.isDestroyed) return;
		const { state, view } = editor;
		const at = state.doc.resolve(Math.min(spot.pos, state.doc.content.size));
		let from = at.pos;
		let to = from;
		if (at.depth > 0) {
			const top = at.node(1);
			if (top.isTextblock && !top.childCount) [from, to] = [at.before(1), at.after(1)]; // 빈 줄은 사진으로 바꾼다
			else from = to = at.depth === 1 && at.parentOffset === 0 ? at.before(1) : at.after(1); // 글 가운데를 쪼개지 않고 그 문단 앞이나 뒤에
		}
		const node = state.schema.nodes.image.create({ src, alt: '' });
		view.dispatch(state.tr.replaceWith(from, to, node).setMeta('rbPhoto', true));
		spot.pos = from + node.nodeSize;
	}

	/** 본문의 끝 (마지막 빈 줄은 사진 뒤에 남겨 이어서 쓸 수 있게 그 앞) */
	function endPos() {
		const doc = editor!.state.doc;
		const last = doc.lastChild;
		return last?.isTextblock && !last.childCount ? doc.content.size - last.nodeSize : doc.content.size;
	}

	/** 여러 장을 고른 순서대로 올려 본문에 넣는다. at: 자리, 'end' 본문 끝, 없으면 커서 자리(고른 것이 있으면 그 뒤). */
	export async function insertImages(files: File[], at?: number | 'end') {
		const list = files.filter(isPhoto);
		if (!onimage || !editor || !list.length) return;
		const spot: Spot = { pos: at === 'end' ? endPos() : (at ?? editor.state.selection.to) };
		spots.add(spot);
		uploading += list.length;
		try {
			for (const f of list) {
				try {
					const src = await onimage(f);
					if (src) placeImage(spot, src);
				} finally {
					uploading--;
				}
			}
			// 그동안 손대지 않았으면 커서를 넣은 사진 뒤로 (이어서 넣거나 쓸 때 사진 사이에 끼어들지 않게)
			if (!spot.touched && !editor.isDestroyed) {
				const { state, view } = editor;
				const sel = Selection.near(state.doc.resolve(spot.pos), 1);
				if (sel instanceof TextSelection) view.dispatch(state.tr.setSelection(sel).setMeta('rbPhoto', true));
				if (at !== 'end') view.focus();
			}
		} finally {
			spots.delete(spot);
		}
	}

	/** 이미 올려 둔 사진을 본문 끝에 넣는다 */
	export function appendImages(srcs: string[]) {
		if (!editor) return;
		const spot: Spot = { pos: endPos() };
		for (const s of srcs) placeImage(spot, s);
	}

	onMount(() => {
		editor = new Editor({
			element: el,
			content: value,
			extensions: [
				StarterKit.configure({
					heading: { levels: [2, 3] },
					link: { openOnClick: false, autolink: true, defaultProtocol: 'https', HTMLAttributes: { rel: null, target: null } }
				}),
				Image.configure({ inline: false, allowBase64: false }),
				TextAlign.configure({ types: ['heading', 'paragraph'] }),
				TableKit.configure({ table: { resizable: false } }),
				YoutubeBody.configure({ nocookie: true, width: 640, height: 360, modestBranding: true, rel: 0 }),
				Placeholder.configure({ placeholder: '본문을 적어 주세요.' })
			],
			editorProps: {
				attributes: { class: 'rb-body', 'aria-label': '본문', spellcheck: 'false' },
				handlePaste: (_v, e) => {
					const files = Array.from(e.clipboardData?.files ?? []).filter(isPhoto);
					if (!files.length || !onimage) return false;
					// 엑셀·한글에서 복사한 표에는 표를 찍은 그림도 함께 온다. 표로 넣는다
					if (/<table[\s>]/i.test(e.clipboardData?.getData('text/html') ?? '')) return false;
					insertImages(files);
					return true;
				},
				handleDrop: (v, e) => {
					const files = Array.from((e as DragEvent).dataTransfer?.files ?? []);
					if (!onimage || !files.some(isPhoto)) return false;
					e.preventDefault();
					insertImages(files, v.posAtCoords({ left: (e as DragEvent).clientX, top: (e as DragEvent).clientY })?.pos);
					const rest = files.filter((f) => !isPhoto(f));
					if (rest.length) onfiles?.(rest);
					return true;
				}
			},
			onTransaction: ({ transaction }) => {
				tick++;
				for (const s of spots) {
					if (transaction.docChanged) s.pos = transaction.mapping.map(s.pos);
					if (!transaction.getMeta('rbPhoto') && (transaction.docChanged || transaction.selectionSet)) s.touched = true;
				}
			},
			onUpdate: ({ editor }) => onchange(editor.isEmpty ? '' : editor.getHTML())
		});
	});
	onDestroy(() => editor?.destroy());

	const is = (name: string, attrs?: Record<string, unknown>) => {
		void tick;
		return !!editor?.isActive(name, attrs);
	};
	const isAlign = (a: string) => {
		void tick;
		return !!editor?.isActive({ textAlign: a });
	};
	const canUndo = $derived.by(() => (void tick, !!editor?.can().undo()));
	const canRedo = $derived.by(() => (void tick, !!editor?.can().redo()));
	const canMerge = $derived.by(() => (void tick, !!editor?.can().mergeOrSplit()));
	const run = (fn: (c: ReturnType<Editor['chain']>) => ReturnType<Editor['chain']>) => editor && fn(editor.chain().focus()).run();

	/** 앞을 빼고 적은 주소(www.example.com, 메일 주소)를 온전한 주소로 */
	function fullUrl(u: string) {
		if (/^([a-z][a-z0-9+.-]*:(?!\d)|[/#])/i.test(u)) return u;
		return /^[^\s@/]+@[^\s@/]+$/.test(u) ? `mailto:${u}` : `https://${u}`;
	}
	function link() {
		if (!editor) return;
		const prev = (editor.getAttributes('link').href as string) ?? '';
		const url = prompt('연결할 주소 (비우면 연결을 없앱니다)', prev || 'https://');
		if (url === null) return;
		const u = url.trim();
		if (u === '' || u === 'https://') return run((c) => c.extendMarkRange('link').unsetLink());
		const to = fullUrl(u);
		run((c) => c.extendMarkRange('link').setLink({ href: to, target: /^https?:/i.test(to) ? '_blank' : null }));
	}
	function video() {
		const url = prompt('유튜브 영상 주소');
		if (!url) return;
		if (!editor?.commands.setYoutubeVideo({ src: url.trim() })) alert('유튜브 영상 주소를 알아볼 수 없습니다.');
	}
</script>

{#snippet tool(label: string, pressed: boolean | undefined, onclick: () => void, Icon: typeof Bold, disabled = false)}
	<button type="button" title={label} aria-label={label} aria-pressed={pressed} {onclick} {disabled}><Icon /></button>
{/snippet}
{#snippet word(label: string, onclick: () => void, disabled = false)}
	<button type="button" class="word" {onclick} {disabled}>{label}</button>
{/snippet}

<div class="editor">
	<div class="bar" role="toolbar" aria-label="본문 꾸미기" use:stickyIn={8}>
		<select
			aria-label="글자 모양"
			value={is('heading', { level: 2 }) ? 'h2' : is('heading', { level: 3 }) ? 'h3' : 'p'}
			onchange={(e) => {
				const v = e.currentTarget.value;
				run((c) => (v === 'p' ? c.setParagraph() : c.setHeading({ level: v === 'h2' ? 2 : 3 })));
			}}
		>
			<option value="p">본문</option>
			<option value="h2">큰 제목</option>
			<option value="h3">작은 제목</option>
		</select>
		<span class="sep"></span>
		{@render tool('굵게 (Ctrl+B)', is('bold'), () => run((c) => c.toggleBold()), Bold)}
		{@render tool('기울임 (Ctrl+I)', is('italic'), () => run((c) => c.toggleItalic()), Italic)}
		{@render tool('밑줄 (Ctrl+U)', is('underline'), () => run((c) => c.toggleUnderline()), Underline)}
		{@render tool('취소선', is('strike'), () => run((c) => c.toggleStrike()), Strikethrough)}
		<span class="sep"></span>
		{@render tool('왼쪽 맞춤', isAlign('left'), () => run((c) => c.setTextAlign('left')), AlignLeft)}
		{@render tool('가운데 맞춤', isAlign('center'), () => run((c) => c.setTextAlign('center')), AlignCenter)}
		{@render tool('오른쪽 맞춤', isAlign('right'), () => run((c) => c.setTextAlign('right')), AlignRight)}
		<span class="sep"></span>
		{@render tool('글머리 목록', is('bulletList'), () => run((c) => c.toggleBulletList()), List)}
		{@render tool('번호 목록', is('orderedList'), () => run((c) => c.toggleOrderedList()), ListOrdered)}
		{@render tool('인용', is('blockquote'), () => run((c) => c.toggleBlockquote()), TextQuote)}
		{@render tool('구분선', undefined, () => run((c) => c.setHorizontalRule()), Minus)}
		<span class="sep"></span>
		{@render tool('링크', is('link'), link, Link)}
		{#if onimage}
			{@render tool('사진 넣기 (붙여 넣거나 끌어다 놓아도 됩니다)', undefined, () => fileInput?.click(), uploading ? LoaderCircle : ImagePlus, uploading > 0)}
			<input
				bind:this={fileInput}
				type="file"
				accept="image/*"
				multiple
				hidden
				onchange={(e) => {
					const files = Array.from(e.currentTarget.files ?? []);
					e.currentTarget.value = '';
					insertImages(files);
				}}
			/>
		{/if}
		{@render tool('유튜브 영상 넣기', undefined, video, SquarePlay)}
		{@render tool('표 넣기', is('table'), () => run((c) => c.insertTable({ rows: 3, cols: 3, withHeaderRow: true })), Table, is('table'))}
		<span class="grow"></span>
		{@render tool('되돌리기 (Ctrl+Z)', undefined, () => run((c) => c.undo()), Undo2, !canUndo)}
		{@render tool('다시 하기 (Ctrl+Y)', undefined, () => run((c) => c.redo()), Redo2, !canRedo)}
		{#if is('table')}
			<div class="cells" role="group" aria-label="표 고치기">
				{@render word('줄 추가', () => run((c) => c.addRowAfter()))}
				{@render word('줄 지우기', () => run((c) => c.deleteRow()))}
				<span class="sep"></span>
				{@render word('칸 추가', () => run((c) => c.addColumnAfter()))}
				{@render word('칸 지우기', () => run((c) => c.deleteColumn()))}
				<span class="sep"></span>
				{@render word('합치기·나누기', () => run((c) => c.mergeOrSplit()), !canMerge)}
				{@render word('제목 줄', () => run((c) => c.toggleHeaderRow()))}
				<span class="sep"></span>
				{@render tool('표 지우기', undefined, () => run((c) => c.deleteTable()), Trash2)}
			</div>
		{/if}
	</div>
	<div class="area" bind:this={el}></div>
</div>

<style>
	.editor {
		border: 1px solid var(--line-strong);
		border-radius: var(--r-m);
		background: var(--panel);
		transition: border-color 0.15s var(--ease);
	}
	.editor:focus-within {
		border-color: var(--accent);
	}
	.bar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 2px;
		padding: 6px;
		border-bottom: 1px solid var(--line);
		position: sticky;
		top: 64px;
		background: var(--panel);
		z-index: 5;
		border-radius: var(--r-m) var(--r-m) 0 0;
	}
	.bar button {
		min-height: 32px;
		min-width: 32px;
		padding: 0 6px;
		border: 0;
		border-radius: 6px;
		background: none;
		color: var(--ink-2);
	}
	.bar button:hover:not(:disabled) {
		background: var(--hover);
		color: var(--ink);
	}
	.bar button[aria-pressed='true'] {
		background: var(--accent-tint);
		color: var(--accent-text);
	}
	.bar select {
		width: auto;
		height: 32px;
		padding: 0 6px;
		border: 0;
		font-size: 14px;
		color: var(--ink-2);
	}
	.cells {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 2px;
		flex: 1 0 100%;
		margin-top: 4px;
		padding-top: 4px;
		border-top: 1px solid var(--line);
	}
	.bar .word {
		padding: 0 8px;
		font-size: 13px;
	}
	.sep {
		width: 1px;
		height: 20px;
		background: var(--line);
		margin: 0 4px;
	}
	.grow {
		flex: 1;
	}
	.area :global(.rb-body) {
		min-height: 360px;
		padding: 20px 24px 32px;
		outline: none;
		font-family: var(--content-font, inherit);
		font-size: 16px;
		line-height: 1.8;
		overflow-wrap: anywhere;
	}
	.area :global(.rb-body > *:first-child) {
		margin-top: 0;
	}
	.area :global(.rb-body p) {
		margin: 0 0 1em;
	}
	.area :global(.rb-body h2) {
		font-size: 20px;
		margin: 1.6em 0 0.5em;
	}
	.area :global(.rb-body h3) {
		font-size: 17px;
		margin: 1.4em 0 0.5em;
	}
	.area :global(.rb-body img) {
		max-width: 100%;
		height: auto;
		border-radius: var(--r-s);
	}
	.area :global(.rb-body img.ProseMirror-selectednode) {
		outline: 2px solid var(--accent);
		outline-offset: 2px;
	}
	.area :global(.rb-body iframe) {
		width: 100%;
		max-width: 640px;
		aspect-ratio: 16 / 9;
		height: auto;
		border: 0;
		border-radius: var(--r-s);
	}
	.area :global(.rb-body blockquote) {
		margin: 1.2em 0;
		padding: 0 0 0 16px;
		border-left: 1px solid var(--line-strong);
		color: var(--ink-2);
	}
	.area :global(.rb-body .tableWrapper) {
		margin: 0 0 1em;
		overflow-x: auto;
	}
	.area :global(.rb-body table) {
		width: 100%;
		border-collapse: collapse;
		font-size: 15px;
	}
	.area :global(.rb-body :is(th, td)) {
		position: relative;
		min-width: 64px;
		padding: 8px 12px;
		border: 1px solid var(--line);
		text-align: left;
		vertical-align: top;
		word-break: keep-all;
		overflow-wrap: break-word;
	}
	.area :global(.rb-body th) {
		background: var(--raised);
		font-weight: 600;
	}
	.area :global(.rb-body :is(th, td) > :last-child) {
		margin-bottom: 0;
	}
	.area :global(.rb-body .selectedCell::after) {
		content: '';
		position: absolute;
		inset: 0;
		background: color-mix(in srgb, var(--accent) 14%, transparent);
		pointer-events: none;
	}
	.area :global(.rb-body hr) {
		border: 0;
		border-top: 1px solid var(--line);
		margin: 2em 0;
	}
	.area :global(.rb-body p.is-editor-empty:first-child::before) {
		content: attr(data-placeholder);
		color: var(--muted);
		float: left;
		height: 0;
		pointer-events: none;
	}
	.area :global(.rb-body a) {
		color: var(--accent-text);
		text-decoration: underline;
	}
	@media (max-width: 760px) {
		.bar {
			top: 0;
		}
		.area :global(.rb-body) {
			padding: 16px;
		}
	}
</style>
