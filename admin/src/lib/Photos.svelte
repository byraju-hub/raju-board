<script lang="ts">
	// 갤러리 글의 사진: 여러 장 올리기(브라우저에서 먼저 줄임), 순서 바꾸기(끌어 놓기·화살표), 설명, 대표 사진, 지우기
	import { api, errMsg } from './api.svelte.ts';
	import { toast } from './toast.svelte.ts';
	import { shrinkImage, isPhoto } from './resize.ts';
	import type { FileItem } from './types.ts';
	import { ImagePlus, ChevronLeft, ChevronRight, Star, Trash2, X } from '@lucide/svelte';

	let {
		postId,
		images = $bindable(),
		busy = $bindable(0),
		coverId,
		oncover
	}: { postId: number; images: FileItem[]; busy?: number; coverId: number | null; oncover: (id: number) => void } = $props();

	type Job = { key: number; name: string; progress: number; error: string };
	let jobs = $state<Job[]>([]);
	let input = $state<HTMLInputElement>();
	let dragOver = $state(false);
	let dragId = $state<number | null>(null);
	let key = 0;

	export async function addFiles(files: File[]) {
		const list = files.filter(isPhoto);
		if (!list.length) return;
		const mine = list.map((f) => ({ key: ++key, name: f.name, progress: 0, error: '' }));
		jobs.push(...mine);
		// 남은 수를 바깥에 알려 저장을 미루게 한다. 마지막 하나는 순서와 대표 사진까지 정한 뒤에 뺀다
		busy += list.length;
		let left = list.length;
		// 두 장씩 동시에 올린다 (순서는 고른 순서대로 붙도록 끝난 뒤 맞춘다)
		const results: (FileItem | null)[] = new Array(list.length).fill(null);
		let next = 0;
		const worker = async () => {
			while (next < list.length) {
				const i = next++;
				const job = jobs.find((j) => j.key === mine[i].key)!;
				try {
					const { blob, name } = await shrinkImage(list[i]);
					results[i] = await api.upload<FileItem>(`/posts/${postId}/files`, blob, name, { kind: 'image' }, (p) => (job.progress = p));
					images.push(results[i]!);
					jobs = jobs.filter((j) => j.key !== job.key);
				} catch (e) {
					job.error = errMsg(e);
					toast.show(`${job.name}: ${job.error}`, true);
				}
				if (--left) busy--;
			}
		};
		await Promise.all([worker(), worker()]);
		const ok = results.filter((r): r is FileItem => !!r);
		if (ok.length > 1) {
			// 고른 순서대로
			const others = images.filter((f) => !ok.some((o) => o.id === f.id));
			await saveOrder([...others, ...ok]);
		}
		if (!coverId && images.length) oncover(images[0].id);
		busy--;
	}

	async function saveOrder(list: FileItem[]) {
		const before = images;
		images = list;
		try {
			const all = await api.put<FileItem[]>(`/posts/${postId}/files/order`, { ids: list.map((f) => f.id) });
			images = all.filter((f) => f.kind === 'image');
		} catch (e) {
			images = before;
			toast.show(errMsg(e), true);
		}
	}

	function move(i: number, d: number) {
		const j = i + d;
		if (j < 0 || j >= images.length) return;
		const list = [...images];
		[list[i], list[j]] = [list[j], list[i]];
		saveOrder(list);
	}

	function dropOn(target: FileItem) {
		if (dragId === null || dragId === target.id) return;
		const list = [...images];
		const from = list.findIndex((f) => f.id === dragId);
		const to = list.findIndex((f) => f.id === target.id);
		const [it] = list.splice(from, 1);
		list.splice(to, 0, it); // 끌어 놓은 사진의 자리로
		dragId = null;
		saveOrder(list);
	}

	async function caption(f: FileItem, v: string) {
		if (v === f.caption) return;
		try {
			const r = await api.put<FileItem>(`/files/${f.id}`, { caption: v });
			f.caption = r.caption;
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	async function remove(f: FileItem) {
		if (!confirm('이 사진을 지울까요?')) return;
		try {
			if (!(await api.removeFile(f.id))) return;
			images = images.filter((x) => x.id !== f.id);
			if (coverId === f.id && images.length) oncover(images[0].id);
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}
</script>

<div
	class="drop"
	class:over={dragOver}
	role="region"
	aria-label="사진"
	ondragover={(e) => {
		if (e.dataTransfer?.types.includes('Files')) {
			e.preventDefault();
			dragOver = true;
		}
	}}
	ondragleave={() => (dragOver = false)}
	ondrop={(e) => {
		dragOver = false;
		if (!e.dataTransfer?.files.length) return;
		e.preventDefault();
		addFiles(Array.from(e.dataTransfer.files));
	}}
>
	<div class="head">
		<button type="button" class="primary" onclick={() => input?.click()}><ImagePlus />사진 올리기</button>
		<span class="muted small">여러 장을 한꺼번에 고르거나 여기에 끌어다 놓으세요. 사진을 끌어서 순서를 바꿉니다.</span>
		{#if images.length}<span class="count small">{images.length}장</span>{/if}
		<input
			bind:this={input}
			type="file"
			accept="image/*"
			multiple
			hidden
			onchange={(e) => {
				const files = Array.from(e.currentTarget.files ?? []);
				e.currentTarget.value = '';
				addFiles(files);
			}}
		/>
	</div>

	{#if jobs.length}
		<ul class="jobs">
			{#each jobs as j (j.key)}
				<li class:bad={!!j.error}>
					<span class="name">{j.name}</span>
					{#if j.error}
						<span class="grow">{j.error}</span>
						<button type="button" class="ghost sm icon-btn" aria-label="닫기" onclick={() => (jobs = jobs.filter((x) => x.key !== j.key))}><X /></button>
					{:else}
						<progress max="1" value={j.progress}></progress>
					{/if}
				</li>
			{/each}
		</ul>
	{/if}

	{#if images.length}
		<ol class="grid">
			{#each images as f, i (f.id)}
				<li
					draggable="true"
					class:dragging={dragId === f.id}
					ondragstart={(e) => {
						dragId = f.id;
						e.dataTransfer?.setData('text/plain', String(f.id));
					}}
					ondragend={() => (dragId = null)}
					ondragover={(e) => dragId !== null && e.preventDefault()}
					ondrop={(e) => {
						if (dragId === null) return;
						e.preventDefault();
						e.stopPropagation();
						dropOn(f);
					}}
				>
					<div class="thumb">
						<img src={f.thumb} alt={f.caption || `사진 ${i + 1}`} loading="lazy" draggable="false" />
						{#if coverId === f.id}<span class="cover">대표 사진</span>{/if}
					</div>
					<input type="text" placeholder="사진 설명" aria-label="사진 {i + 1} 설명" value={f.caption} maxlength="300" onchange={(e) => caption(f, e.currentTarget.value.trim())} />
					<div class="tools">
						<button type="button" class="ghost sm icon-btn" title="앞으로" aria-label="앞으로" disabled={i === 0} onclick={() => move(i, -1)}><ChevronLeft /></button>
						<button type="button" class="ghost sm icon-btn" title="뒤로" aria-label="뒤로" disabled={i === images.length - 1} onclick={() => move(i, 1)}><ChevronRight /></button>
						{#if coverId !== f.id}<button type="button" class="ghost sm" onclick={() => oncover(f.id)}><Star />대표로</button>{/if}
						<button type="button" class="ghost sm icon-btn del" title="지우기" aria-label="사진 {i + 1} 지우기" onclick={() => remove(f)}><Trash2 /></button>
					</div>
				</li>
			{/each}
		</ol>
	{/if}
</div>

<style>
	.drop {
		border: 1px dashed var(--line-strong);
		border-radius: var(--r-m);
		padding: 16px;
		transition:
			background-color 0.15s var(--ease),
			border-color 0.15s var(--ease);
	}
	.drop.over {
		border-color: var(--accent);
		background: var(--accent-tint);
	}
	.head {
		display: flex;
		align-items: center;
		gap: 8px 12px;
		flex-wrap: wrap;
	}
	.count {
		margin-left: auto;
		color: var(--ink-2);
	}
	.jobs {
		list-style: none;
		margin: 12px 0 0;
		padding: 0;
		font-size: 13px;
	}
	.jobs li {
		display: flex;
		align-items: center;
		gap: 12px;
		min-height: 32px;
	}
	.jobs li.bad {
		color: var(--err-ink);
	}
	.jobs .name {
		max-width: 240px;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.jobs progress {
		flex: 1;
		max-width: 240px;
		height: 6px;
		accent-color: var(--accent);
	}
	.grid {
		list-style: none;
		margin: 16px 0 0;
		padding: 0;
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(176px, 1fr));
		gap: 16px;
	}
	.grid li {
		cursor: grab;
		transition: opacity 0.15s var(--ease);
	}
	.grid li.dragging {
		opacity: 0.35;
	}
	.thumb {
		position: relative;
		aspect-ratio: 4 / 3;
		background: var(--raised);
		border-radius: var(--r-s);
		overflow: hidden;
		margin-bottom: 8px;
	}
	.thumb img {
		width: 100%;
		height: 100%;
		object-fit: cover;
		display: block;
	}
	.cover {
		position: absolute;
		left: 8px;
		top: 8px;
		background: var(--accent);
		color: var(--accent-ink);
		font-size: 12px;
		font-weight: 500;
		padding: 2px 6px;
		border-radius: 4px;
	}
	.grid input {
		height: 36px;
		font-size: 14px;
		margin-bottom: 4px;
	}
	.tools {
		display: flex;
		align-items: center;
		gap: 2px;
	}
	.tools .del {
		margin-left: auto;
	}
	.tools .del:hover:not(:disabled) {
		color: var(--err-ink);
		background: var(--err-bg);
	}
</style>
