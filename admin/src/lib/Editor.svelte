<script lang="ts">
	// 본문 편집기 (TipTap). 서버가 저장할 때 허용 목록으로 다시 정리하므로, 여기서는 그 목록 안의 기능만 둔다.
	import { onMount, onDestroy } from 'svelte';
	import { stickyIn } from './embed.ts';
	import { Editor } from '@tiptap/core';
	import StarterKit from '@tiptap/starter-kit';
	import Image from '@tiptap/extension-image';
	import TextAlign from '@tiptap/extension-text-align';
	import Youtube from '@tiptap/extension-youtube';
	import { Placeholder } from '@tiptap/extensions';
	import { Bold, Italic, Underline, Strikethrough, AlignLeft, AlignCenter, AlignRight, List, ListOrdered, TextQuote, Minus, Link, ImagePlus, SquarePlay, Undo2, Redo2, LoaderCircle } from '@lucide/svelte';

	let {
		value = '',
		onchange,
		onimage
	}: {
		value?: string;
		onchange: (html: string) => void;
		/** 사진 넣기. 올린 뒤 본문에 넣을 주소를 돌려준다. 없으면 사진 단추를 숨긴다(갤러리는 사진을 따로 관리). */
		onimage?: (file: File) => Promise<string | null>;
	} = $props();

	let el: HTMLDivElement;
	let fileInput = $state<HTMLInputElement>();
	let editor = $state<Editor | null>(null);
	let tick = $state(0); // 단추의 눌림 상태를 다시 그리기 위한 값
	let busy = $state(0);

	// 저장된 본문은 <div><iframe> 모양이라(서버가 data- 속성을 지움) 그 모양도 영상으로 읽는다
	const YoutubeBody = Youtube.extend({
		parseHTML() {
			return [{ tag: 'div[data-youtube-video] iframe' }, { tag: 'iframe[src*="youtube"]' }];
		}
	});

	async function insertImages(files: File[]) {
		if (!onimage || !editor) return;
		for (const f of files) {
			if (!f.type.startsWith('image/')) continue;
			busy++;
			try {
				const src = await onimage(f);
				if (src) editor.chain().focus().setImage({ src, alt: '' }).run();
			} finally {
				busy--;
			}
		}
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
				YoutubeBody.configure({ nocookie: true, width: 640, height: 360, modestBranding: true, rel: 0 }),
				Placeholder.configure({ placeholder: '본문을 적어 주세요.' })
			],
			editorProps: {
				attributes: { class: 'rb-body', 'aria-label': '본문', spellcheck: 'false' },
				handlePaste: (_v, e) => {
					const files = Array.from(e.clipboardData?.files ?? []).filter((f) => f.type.startsWith('image/'));
					if (!files.length || !onimage) return false;
					insertImages(files);
					return true;
				},
				handleDrop: (_v, e) => {
					const files = Array.from((e as DragEvent).dataTransfer?.files ?? []).filter((f) => f.type.startsWith('image/'));
					if (!files.length || !onimage) return false;
					e.preventDefault();
					insertImages(files);
					return true;
				}
			},
			onTransaction: () => tick++,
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
	const run = (fn: (c: ReturnType<Editor['chain']>) => ReturnType<Editor['chain']>) => editor && fn(editor.chain().focus()).run();

	function link() {
		if (!editor) return;
		const prev = (editor.getAttributes('link').href as string) ?? '';
		const url = prompt('연결할 주소 (비우면 연결을 없앱니다)', prev || 'https://');
		if (url === null) return;
		if (url.trim() === '' || url.trim() === 'https://') run((c) => c.extendMarkRange('link').unsetLink());
		else run((c) => c.extendMarkRange('link').setLink({ href: url.trim(), target: /^https?:/.test(url) ? '_blank' : null }));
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
			{@render tool('사진 넣기 (붙여 넣거나 끌어다 놓아도 됩니다)', undefined, () => fileInput?.click(), busy ? LoaderCircle : ImagePlus, busy > 0)}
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
		<span class="grow"></span>
		{@render tool('되돌리기 (Ctrl+Z)', undefined, () => run((c) => c.undo()), Undo2, !canUndo)}
		{@render tool('다시 하기 (Ctrl+Y)', undefined, () => run((c) => c.redo()), Redo2, !canRedo)}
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
