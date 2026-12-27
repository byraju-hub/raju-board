<script lang="ts">
	// 글 목록: 게시판·상태로 거르고 찾기. 휴지통에서는 되살리기·완전히 지우기.
	import { onMount, untrack } from 'svelte';
	import { api, errMsg } from './api.svelte.ts';
	import { toast } from './toast.svelte.ts';
	import { href, go } from './nav.ts';
	import { date, STATE_LABEL } from './fmt.ts';
	import { Plus, Search, Pin, RotateCcw, Trash2, ChevronLeft, ChevronRight, ChevronDown, ExternalLink, FilePlus2 } from '@lucide/svelte';
	import type { Board, PostList, PostRow } from './types.ts';

	let { boardId = 0 }: { boardId?: number } = $props();

	let boards = $state<Board[]>([]);
	let status = $state('all');
	let q = $state('');
	let pageNo = $state(1);
	let list = $state<PostList | null>(null);
	let loading = $state(false);
	let error = $state('');
	let board = $state(0);

	const current = $derived(boards.find((b) => b.id === board) ?? null);
	const writable = $derived(boards.filter((b) => b.can_write && b.enabled));
	const isEditorOf = (id: number) => {
		const r = boards.find((b) => b.id === id)?.my_role;
		return r === 'admin' || r === 'editor';
	};

	$effect(() => {
		board = boardId;
	});

	async function loadBoards() {
		try {
			boards = await api.get<Board[]>('/boards');
		} catch (e) {
			error = errMsg(e);
		}
	}

	let seq = 0;
	async function load() {
		const my = ++seq;
		loading = true;
		error = '';
		const qs = new URLSearchParams({ status, page: String(pageNo) });
		if (board) qs.set('board', String(board));
		if (q.trim()) qs.set('q', q.trim());
		try {
			const r = await api.get<PostList>('/posts?' + qs);
			if (my === seq) {
				list = r;
				picked = [];
			}
		} catch (e) {
			if (my === seq) error = errMsg(e);
		} finally {
			if (my === seq) loading = false;
		}
	}

	onMount(loadBoards);
	$effect(() => {
		// 거르는 값이 바뀌면 다시 불러온다 (찾는 말은 [찾기]를 눌렀을 때만)
		void [board, status, pageNo];
		untrack(load);
	});

	function setStatus(s: string) {
		status = s;
		pageNo = 1;
	}
	function pickBoard(id: number) {
		pageNo = 1;
		go(id ? `/b/${id}` : '/');
	}
	function search(e: SubmitEvent) {
		e.preventDefault();
		pageNo = 1;
		load();
	}

	async function restore(p: PostRow) {
		try {
			await api.post(`/posts/${p.id}/restore`);
			toast.show('글을 되살렸습니다. 지우기 전 상태(게시 또는 임시 저장)로 돌아갔습니다.');
			load();
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}
	async function destroy(p: PostRow) {
		if (!confirm(`"${p.title || '(제목 없음)'}" 글을 완전히 지울까요? 사진과 첨부파일도 함께 지워지고 되돌릴 수 없습니다.`)) return;
		try {
			await api.post(`/posts/${p.id}/destroy`);
			toast.show('완전히 지웠습니다.');
			load();
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	// 휴지통에서 여러 글을 골라 한꺼번에 되살리기·완전히 지우기
	let picked = $state<number[]>([]);
	let bulkBusy = $state(false);
	const pickedRows = $derived(list?.items.filter((p) => picked.includes(p.id)) ?? []);
	const restorable = $derived(pickedRows.filter((p) => p.can_restore));
	const destroyable = $derived(pickedRows.filter((p) => isEditorOf(p.board_id)));
	const allPicked = $derived(!!list?.items.length && picked.length === list.items.length);
	function togglePick(id: number) {
		picked = picked.includes(id) ? picked.filter((x) => x !== id) : [...picked, id];
	}
	function toggleAll() {
		picked = allPicked ? [] : (list?.items.map((p) => p.id) ?? []);
	}
	/** 고른 글마다 차례로 부른다. 하나가 실패해도 나머지는 계속하고, 끝나면 몇 개를 했는지 알린다. */
	async function bulk(rows: PostRow[], path: (p: PostRow) => string, done: string) {
		bulkBusy = true;
		let ok = 0;
		let lastErr = '';
		for (const p of rows) {
			try {
				await api.post(path(p));
				ok++;
			} catch (e) {
				lastErr = errMsg(e);
			}
		}
		bulkBusy = false;
		toast.show(lastErr ? `${ok}개를 ${done}. ${rows.length - ok}개는 하지 못했습니다: ${lastErr}` : `${ok}개를 ${done}.`, !!lastErr);
		load();
	}
	function bulkRestore() {
		const skip = pickedRows.length - restorable.length;
		if (skip && !confirm(`편집자가 지운 글 ${skip}개는 되살릴 수 없어 빼고 ${restorable.length}개만 되살립니다. 계속할까요?`)) return;
		bulk(restorable, (p) => `/posts/${p.id}/restore`, '되살렸습니다 (지우기 전 상태로)');
	}
	function bulkDestroy() {
		const n = destroyable.length;
		const skip = pickedRows.length - n;
		if (!confirm(`고른 글 ${n}개를 완전히 지울까요? 사진과 첨부파일도 함께 지워지고 되돌릴 수 없습니다.` + (skip ? ` (편집자가 아닌 게시판의 글 ${skip}개는 빼고 지웁니다)` : ''))) return;
		bulk(destroyable, (p) => `/posts/${p.id}/destroy`, '완전히 지웠습니다');
	}

	// 휴지통 비우기 (관리자): 모든 게시판의 휴지통 글을 사진·첨부와 함께 한 번에
	let emptying = $state(false);
	async function emptyTrash() {
		if (!confirm('모든 게시판의 휴지통을 비울까요? 휴지통의 글이 사진·첨부파일과 함께 완전히 지워지고 되돌릴 수 없습니다.')) return;
		emptying = true;
		try {
			const r = await api.post<{ posts: number }>('/storage/empty-trash');
			toast.show(`휴지통의 글 ${r.posts}개를 완전히 지웠습니다.`);
			pageNo = 1;
			load();
		} catch (e) {
			toast.show(errMsg(e), true);
		} finally {
			emptying = false;
		}
	}

	// 새 글 메뉴 (게시판을 고르지 않았을 때)
	let menuOpen = $state(false);
	function closeMenu(e: MouseEvent) {
		if (!(e.target as HTMLElement).closest('.new-menu')) menuOpen = false;
	}

	const TABS: [string, string][] = [
		['all', '전체'],
		['published', '게시됨'],
		['scheduled', '예약'],
		['draft', '임시 저장'],
		['trash', '휴지통']
	];
</script>

<svelte:window onclick={closeMenu} onkeydown={(e) => e.key === 'Escape' && (menuOpen = false)} />

<div class="page-head">
	<div>
		<h1>{current ? current.name : '모든 글'}</h1>
		{#if current}
			<a class="small view" href={current.url} target="_blank" rel="noopener"><ExternalLink />게시판 보기</a>
		{/if}
	</div>
	<div class="row">
		<select aria-label="게시판 고르기" value={board} onchange={(e) => pickBoard(Number(e.currentTarget.value))} class="board-pick">
			<option value={0}>모든 게시판</option>
			{#each boards as b (b.id)}
				<option value={b.id}>{b.name}{b.enabled ? '' : ' (사용 안 함)'}</option>
			{/each}
		</select>
		{#if current?.can_write}
			<a class="btn primary" href={href(`/b/${current.id}/new`)}><Plus />새 글</a>
		{:else if !current && writable.length}
			<div class="new-menu">
				<button class="primary" aria-expanded={menuOpen} aria-haspopup="menu" onclick={() => (menuOpen = !menuOpen)}><Plus />새 글<ChevronDown /></button>
				{#if menuOpen}
					<div class="menu" role="menu">
						<p class="small muted">어느 게시판에 쓸까요</p>
						{#each writable as b (b.id)}
							<a role="menuitem" href={href(`/b/${b.id}/new`)} onclick={() => (menuOpen = false)}><FilePlus2 />{b.name}</a>
						{/each}
					</div>
				{/if}
			</div>
		{/if}
	</div>
</div>

{#if !boards.length && !loading && !error}
	<div class="empty">
		{#if api.isAdmin}
			아직 게시판이 없습니다. <a href={href('/boards/new')}>게시판 만들기</a>
		{:else}
			글을 쓸 수 있는 게시판이 없습니다. 게시판 관리자에게 작성자 역할을 받으면 여기에 보입니다.
		{/if}
	</div>
{:else}
	<div class="bar">
		<div class="tabs" role="group" aria-label="글 상태">
			{#each TABS as [k, label] (k)}
				<button aria-pressed={status === k} onclick={() => setStatus(k)}>{label}</button>
			{/each}
		</div>
		<form class="row" onsubmit={search}>
			<label class="search">
				<Search />
				<input type="search" placeholder="제목이나 글쓴이" aria-label="찾을 말" bind:value={q} />
			</label>
		</form>
	</div>

	{#if status === 'trash'}
		<div class="trash-note">
			{#if picked.length}
				<p class="small"><b>{picked.length}개</b>를 골랐습니다.</p>
				<div class="row">
					{#if restorable.length}<button class="sm" onclick={bulkRestore} disabled={bulkBusy}><RotateCcw />되살리기</button>{/if}
					{#if destroyable.length}<button class="sm danger" onclick={bulkDestroy} disabled={bulkBusy}><Trash2 />완전히 지우기</button>{/if}
					<button class="sm ghost" onclick={() => (picked = [])} disabled={bulkBusy}>고르기 취소</button>
				</div>
			{:else}
				<p class="muted small">휴지통의 글은 설정한 날짜가 지나면 사진·첨부와 함께 저절로 지워집니다. 여러 글을 고르면 한꺼번에 되살리거나 지울 수 있습니다.</p>
				{#if api.isAdmin && list && list.total > 0}
					<button class="danger sm" onclick={emptyTrash} disabled={emptying}><Trash2 />휴지통 비우기</button>
				{/if}
			{/if}
		</div>
	{/if}

	{#if error}
		<p class="notice bad">{error}</p>
	{:else if list && !list.items.length}
		<div class="empty">{q ? '찾는 글이 없습니다.' : status === 'all' ? '아직 글이 없습니다.' : `${TABS.find((t) => t[0] === status)?.[1]} 글이 없습니다.`}</div>
	{:else if list}
		<div class="table-wrap" class:dim={loading}>
			<table class="list">
				<thead>
					<tr>
						{#if status === 'trash'}<th class="pick"><input type="checkbox" checked={allPicked} onchange={toggleAll} aria-label="이 쪽의 글 모두 고르기" /></th>{/if}
						<th>제목</th>
						{#if !board}<th class="col-board">게시판</th>{/if}
						<th class="col-author">글쓴이</th>
						<th class="col-date">{status === 'trash' ? '지운 날' : '날짜'}</th>
						<th class="num col-views">조회</th>
						{#if status === 'trash'}<th><span class="sr">할 일</span></th>{/if}
					</tr>
				</thead>
				<tbody>
					{#each list.items as p (p.id)}
						<tr class:on={picked.includes(p.id)}>
							{#if status === 'trash'}<td class="pick"><input type="checkbox" checked={picked.includes(p.id)} onchange={() => togglePick(p.id)} aria-label="{p.title || '(제목 없음)'} 고르기" /></td>{/if}
							<td class="title">
								<span class="t">
									{#if p.pinned && p.state !== 'trash'}<span class="pin" title="상단 고정"><Pin /><span class="sr">상단 고정</span></span>{/if}
									{#if status === 'trash'}
										<span class="name">{p.title || '(제목 없음)'}</span>
									{:else}
										<a class="name" href={href(`/p/${p.id}`)}>{p.title || '(제목 없음)'}</a>
									{/if}
									{#if p.state !== 'published' && status !== 'trash'}<span class="tag {p.state}">{STATE_LABEL[p.state]}</span>{/if}
								</span>
							</td>
							{#if !board}<td class="muted small col-board">{p.board_name}</td>{/if}
							<td class="small col-author">{p.author_name}</td>
							<td class="small muted col-date">
								{#if status === 'trash'}{date(p.deleted_at)}{:else if p.state === 'scheduled'}{date(p.published_at, true)}{:else}{date(p.state === 'draft' ? p.updated_at : p.published_at)}{/if}
							</td>
							<td class="num small muted col-views">{p.views}</td>
							{#if status === 'trash'}
								<td class="actions">
									{#if p.can_restore}<button class="sm" onclick={() => restore(p)}><RotateCcw />되살리기</button>{:else}<span class="small muted">편집자가 지움</span>{/if}
									{#if isEditorOf(p.board_id)}<button class="sm danger" onclick={() => destroy(p)}><Trash2 />완전히 지우기</button>{/if}
								</td>
							{/if}
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
		{#if list.pages > 1}
			<nav class="pager" aria-label="쪽">
				<button class="sm ghost icon-btn" aria-label="이전 쪽" disabled={pageNo <= 1} onclick={() => pageNo--}><ChevronLeft /></button>
				<span class="small muted">{list.page} / {list.pages}</span>
				<button class="sm ghost icon-btn" aria-label="다음 쪽" disabled={pageNo >= list.pages} onclick={() => pageNo++}><ChevronRight /></button>
			</nav>
		{/if}
	{:else}
		<p class="muted">불러오는 중…</p>
	{/if}
{/if}

<style>
	.view {
		display: inline-flex;
		align-items: center;
		gap: 4px;
		margin-top: 4px;
		color: var(--ink-2);
	}
	.board-pick {
		width: auto;
		min-width: 160px;
	}
	.new-menu {
		position: relative;
	}
	.menu {
		position: absolute;
		right: 0;
		top: calc(100% + 6px);
		z-index: 10;
		min-width: 220px;
		padding: 8px;
		background: var(--panel);
		border: 1px solid var(--line);
		border-radius: var(--r-m);
		box-shadow: 0 8px 24px rgb(23 32 51 / 0.1);
		animation: drop 0.15s var(--ease);
	}
	.menu p {
		margin: 4px 8px 6px;
	}
	.menu a {
		display: flex;
		align-items: center;
		gap: 10px;
		min-height: 36px;
		padding: 0 8px;
		border-radius: 6px;
		color: var(--ink);
		font-size: 14px;
	}
	.menu a :global(svg.lucide) {
		color: var(--muted);
	}
	.menu a:hover {
		background: var(--hover);
		text-decoration: none;
	}
	@keyframes drop {
		from {
			opacity: 0;
			transform: translateY(-4px);
		}
	}
	.bar {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 8px 16px;
		flex-wrap: wrap;
		margin-bottom: 16px;
	}
	.trash-note {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 8px 16px;
		flex-wrap: wrap;
		margin-bottom: 12px;
	}
	.trash-note p {
		margin: 0;
	}
	.bar .tabs {
		margin-bottom: 0;
	}
	.bar .search {
		width: 240px;
	}
	.title {
		min-width: 240px;
	}
	.t {
		display: flex;
		align-items: center;
		gap: 8px;
	}
	.t .name {
		color: var(--ink);
		font-weight: 500;
	}
	.t a.name:hover {
		color: var(--accent-text);
		text-decoration: none;
	}
	.pin {
		display: inline-flex;
		color: var(--accent-text);
	}
	.pin :global(svg.lucide) {
		width: 16px;
		height: 16px;
	}
	.col-date {
		white-space: nowrap;
		width: 110px;
	}
	.col-author {
		white-space: nowrap;
		width: 110px;
	}
	.col-board {
		white-space: nowrap;
		width: 120px;
	}
	.col-views {
		width: 64px;
	}
	.actions {
		white-space: nowrap;
		text-align: right;
	}
	.actions button + button {
		margin-left: 4px;
	}
	.pick {
		width: 36px;
	}
	.pick input {
		width: 18px;
		height: 18px;
		margin: 0;
		vertical-align: middle;
		accent-color: var(--accent);
	}
	tr.on {
		background: var(--accent-tint);
	}
	.dim {
		opacity: 0.55;
	}
	.pager {
		display: flex;
		justify-content: center;
		align-items: center;
		gap: 8px;
		margin-top: 24px;
	}
	@media (max-width: 760px) {
		.col-board,
		.col-author,
		.col-views {
			display: none;
		}
		.bar .search {
			width: 100%;
		}
		.bar form {
			flex: 1 0 100%;
		}
	}
</style>
