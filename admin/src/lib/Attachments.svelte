<script lang="ts">
	// 첨부파일: 올리기, 순서, 지우기. onphotos 를 주면 고른 것 중 사진은 첨부하지 않고 넘겨서 글 내용에 보이게 한다.
	import { api, errMsg } from './api.svelte.ts';
	import { toast } from './toast.svelte.ts';
	import { size } from './fmt.ts';
	import { isPhoto } from './resize.ts';
	import type { FileItem } from './types.ts';
	import { Paperclip, FileText, ChevronUp, ChevronDown, Trash2, X } from '@lucide/svelte';

	let { postId, files = $bindable(), busy = $bindable(0), exts, limit, onphotos }: { postId: number; files: FileItem[]; busy?: number; exts: string[]; limit: number; onphotos?: (files: File[]) => void } = $props();

	type Job = { key: number; name: string; progress: number; error: string };
	let jobs = $state<Job[]>([]);
	let input = $state<HTMLInputElement>();
	let key = 0;

	export async function addFiles(all: File[]) {
		const photos = onphotos ? all.filter(isPhoto) : [];
		if (photos.length) onphotos?.(photos);
		const list = all.filter((f) => !photos.includes(f));
		busy += list.length; // 남은 수를 바깥에 알려 저장을 미루게 한다
		for (const f of list) {
			const job: Job = { key: ++key, name: f.name, progress: 0, error: '' };
			jobs.push(job);
			const j = jobs[jobs.length - 1];
			const ext = f.name.split('.').pop()?.toLowerCase() ?? '';
			if (!exts.includes(ext)) {
				j.error = `'${ext}' 파일은 올릴 수 없습니다. (설정에서 허용한 형식만)`;
				busy--;
				continue;
			}
			if (f.size > limit) {
				j.error = `파일이 너무 큽니다. ${size(limit)}까지 올릴 수 있습니다.`;
				busy--;
				continue;
			}
			try {
				const r = await api.upload<FileItem>(`/posts/${postId}/files`, f, f.name, { kind: 'file' }, (p) => (j.progress = p));
				files.push(r);
				jobs = jobs.filter((x) => x.key !== j.key);
			} catch (e) {
				j.error = errMsg(e);
				toast.show(`${j.name}: ${j.error}`, true);
			}
			busy--;
		}
	}

	async function move(i: number, d: number) {
		const k = i + d;
		if (k < 0 || k >= files.length) return;
		const list = [...files];
		[list[i], list[k]] = [list[k], list[i]];
		const before = files;
		files = list;
		try {
			const all = await api.put<FileItem[]>(`/posts/${postId}/files/order`, { ids: list.map((f) => f.id) });
			files = all.filter((f) => f.kind === 'file');
		} catch (e) {
			files = before;
			toast.show(errMsg(e), true);
		}
	}

	async function remove(f: FileItem) {
		if (!confirm(`"${f.name}" 파일을 지울까요?`)) return;
		try {
			await api.del(`/files/${f.id}`);
			files = files.filter((x) => x.id !== f.id);
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}
</script>

<div class="att">
	<div class="head">
		<button type="button" onclick={() => input?.click()}><Paperclip />파일 첨부</button>
		<span class="muted small">한 파일 {size(limit)}까지 · {exts.join(', ')}{#if onphotos}<br />사진은 첨부하면 글 내용에 바로 보입니다.{/if}</span>
		<input
			bind:this={input}
			type="file"
			multiple
			hidden
			accept={exts.map((x) => '.' + x).join(',') + (onphotos ? ',image/*' : '')}
			onchange={(e) => {
				const list = Array.from(e.currentTarget.files ?? []);
				e.currentTarget.value = '';
				addFiles(list);
			}}
		/>
	</div>
	{#if files.length || jobs.length}
		<ul>
			{#each files as f, i (f.id)}
				<li>
					<FileText />
					<a class="name" href={f.url} target="_blank" rel="noopener">{f.name}</a>
					<span class="muted small meta">{size(f.size)}{f.downloads ? ` · 내려받기 ${f.downloads}` : ''}</span>
					<span class="tools">
						<button type="button" class="ghost sm icon-btn" title="위로" aria-label="위로" disabled={i === 0} onclick={() => move(i, -1)}><ChevronUp /></button>
						<button type="button" class="ghost sm icon-btn" title="아래로" aria-label="아래로" disabled={i === files.length - 1} onclick={() => move(i, 1)}><ChevronDown /></button>
						<button type="button" class="ghost sm icon-btn del" title="지우기" aria-label="{f.name} 지우기" onclick={() => remove(f)}><Trash2 /></button>
					</span>
				</li>
			{/each}
			{#each jobs as j (j.key)}
				<li class:bad={!!j.error}>
					<FileText />
					<span class="name">{j.name}</span>
					{#if j.error}
						<span class="small meta">{j.error}</span>
						<button type="button" class="ghost sm icon-btn" aria-label="닫기" onclick={() => (jobs = jobs.filter((x) => x.key !== j.key))}><X /></button>
					{:else}
						<progress max="1" value={j.progress}></progress>
					{/if}
				</li>
			{/each}
		</ul>
	{/if}
</div>

<style>
	.head {
		display: flex;
		align-items: center;
		gap: 8px 12px;
		flex-wrap: wrap;
	}
	ul {
		list-style: none;
		margin: 16px 0 0;
		padding: 0;
		border-top: 1px solid var(--line-strong);
	}
	li {
		display: flex;
		align-items: center;
		gap: 10px;
		min-height: 48px;
		padding: 4px 0;
		border-bottom: 1px solid var(--line);
	}
	li > :global(svg.lucide) {
		color: var(--muted);
		width: 16px;
		height: 16px;
	}
	li.bad {
		color: var(--err-ink);
	}
	.name {
		flex: 1;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		color: var(--ink);
	}
	a.name:hover {
		color: var(--accent-text);
		text-decoration: none;
	}
	.meta {
		flex: none;
	}
	.tools {
		display: flex;
		gap: 2px;
	}
	.del:hover:not(:disabled) {
		color: var(--err-ink);
		background: var(--err-bg);
	}
	progress {
		flex: 1;
		max-width: 240px;
		height: 6px;
		accent-color: var(--accent);
	}
</style>
