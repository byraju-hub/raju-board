<script lang="ts">
	// 글쓰기·고치기. 임시 저장 글은 고치는 대로 저절로 저장하고, 게시된 글은 [저장]을 눌러야 바뀐다(방문자가 보는 글이 반쯤 고친 채로 바뀌지 않도록).
	import { onMount, onDestroy, untrack } from 'svelte';
	import { page } from '$app/state';
	import { beforeNavigate } from '$app/navigation';
	import { api, errMsg } from '#lib/api.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { href, go } from '#lib/nav.ts';
	import { date, toLocalInput, fromLocalInput, STATE_LABEL } from '#lib/fmt.ts';
	import Editor from '#lib/Editor.svelte';
	import Photos from '#lib/Photos.svelte';
	import Attachments from '#lib/Attachments.svelte';
	import { shrinkImage } from '#lib/resize.ts';
	import { ArrowLeft, Check, CircleAlert, LoaderCircle, Trash2, RotateCcw, CalendarClock, SquarePlay, Images, FileText, Paperclip, Send, Save, EyeOff, Eye, ExternalLink } from '@lucide/svelte';
	import type { Board, FileItem, Post } from '#lib/types.ts';

	const id = $derived(Number(page.params.id));

	let post = $state<Post | null>(null);
	let board = $state<Board | null>(null);
	let error = $state('');
	let saving = $state(false);
	let savedAt = $state('');
	let saveError = $state('');

	// 고치는 값
	let title = $state('');
	let body = $state('');
	let author = $state('');
	let videoUrl = $state('');
	let videoTitle = $state('');
	let videoThumb = $state('');
	let videoMsg = $state('');
	let pinned = $state(false);
	let pinnedUntil = $state('');
	let schedule = $state(false);
	let when = $state('');
	let coverId = $state<number | null>(null);
	let images = $state<FileItem[]>([]);
	let files = $state<FileItem[]>([]);

	let saved = ''; // 마지막으로 저장한 게시 시각 (게시된 글에서 시각을 고쳤는지 비교)
	const snapshot = () => JSON.stringify([title, body, author, videoUrl, videoTitle, pinned, pinnedUntil, schedule, when]);
	const dirty = $derived.by(() => snapshot() !== savedSnap);
	let savedSnap = $state('');

	const isDraft = $derived(post?.state === 'draft');
	const isTrash = $derived(post?.state === 'trash');
	const future = $derived(!!when && new Date(when) > new Date());

	function fill(p: Post) {
		post = p;
		title = p.title;
		body = p.body;
		author = p.author_name;
		videoUrl = p.video_id ? `https://youtu.be/${p.video_id}` : '';
		videoTitle = p.video_title ?? '';
		videoThumb = p.video_id ? `https://i.ytimg.com/vi/${p.video_id}/hqdefault.jpg` : '';
		pinned = !!p.pinned;
		pinnedUntil = toLocalInput(p.pinned_until);
		when = toLocalInput(p.published_at);
		schedule = p.state === 'scheduled' || (p.state === 'draft' && !!p.published_at);
		coverId = p.cover_file_id;
		images = p.images;
		files = p.files;
		saved = toLocalInput(p.published_at);
		savedSnap = snapshot();
	}

	async function load() {
		error = '';
		try {
			const p = await api.get<Post>(`/posts/${id}`);
			board = await api.get<Board>(`/boards/${p.board_id}`);
			fill(p);
		} catch (e) {
			error = errMsg(e);
		}
	}
	onMount(load);

	/** 보낼 값. status 를 주면 상태도 바꾼다. */
	function payload(status?: 'draft' | 'published') {
		const d: Record<string, unknown> = { title: title.trim(), body, author_name: author.trim() };
		if (board?.kind === 'video') {
			d.video_url = videoUrl.trim();
			if (videoTitle.trim()) d.video_title = videoTitle.trim();
		}
		if (post?.can_pin) {
			d.pinned = pinned;
			d.pinned_until = pinned ? fromLocalInput(pinnedUntil) : '';
		}
		const target = status ?? post?.status;
		if (target === 'draft' || post?.status === 'draft') {
			// 게시 전: 예약을 켜면 그 시각, 끄면 비움(게시할 때 지금으로)
			d.published_at = schedule ? fromLocalInput(when) : '';
		} else if (when !== saved) {
			d.published_at = fromLocalInput(when); // 이미 게시된 글: 시각을 고쳤을 때만
		}
		if (status) d.status = status;
		return d;
	}

	async function save(status?: 'draft' | 'published', quiet = false) {
		if (!post || saving) return false;
		if (schedule && status === 'published' && !when) {
			toast.show('예약할 시각을 골라 주세요.', true);
			return false;
		}
		saving = true;
		saveError = '';
		const snap = snapshot();
		try {
			const p = await api.put<Post>(`/posts/${post.id}`, payload(status));
			if (snapshot() !== snap) {
				// 저장하는 동안 더 고쳤으면 고친 내용은 그대로 두고, 저장한 시점까지만 저장된 것으로 친다
				post = p;
				saved = toLocalInput(p.published_at);
				savedSnap = snap;
			} else {
				fill(p);
			}
			savedAt = new Date().toTimeString().slice(0, 5);
			if (!quiet) {
				if (status === 'published') toast.show(p.state === 'scheduled' ? `${date(p.published_at, true)}에 게시됩니다.` : '게시했습니다.');
				else if (status === 'draft') toast.show(post.state === 'draft' ? '임시 저장했습니다.' : '게시를 내렸습니다. 임시 저장 상태입니다.');
				else toast.show('저장했습니다.');
			}
			return true;
		} catch (e) {
			saveError = errMsg(e);
			if (!quiet) toast.show(saveError, true);
			return false;
		} finally {
			saving = false;
		}
	}

	// 임시 저장 글: 고치고 3초 동안 손을 멈추면 저절로 저장
	let timer: ReturnType<typeof setTimeout> | undefined;
	$effect(() => {
		const d = dirty;
		const draft = isDraft;
		untrack(() => {
			clearTimeout(timer);
			if (d && draft) timer = setTimeout(() => save(undefined, true), 3000);
		});
	});
	onDestroy(() => clearTimeout(timer));

	// 저장하지 않은 내용이 있으면 떠나기 전에 묻는다
	beforeNavigate((nav) => {
		if (!dirty || !post || isTrash) return;
		if (isDraft) {
			save(undefined, true);
			return;
		}
		if (!confirm('저장하지 않은 내용이 있습니다. 이 화면을 떠날까요?')) nav.cancel();
	});
	function onBeforeUnload(e: BeforeUnloadEvent) {
		if (dirty && post && !isTrash) e.preventDefault();
	}
	function onKey(e: KeyboardEvent) {
		if ((e.ctrlKey || e.metaKey) && e.key === 's') {
			e.preventDefault();
			save();
		}
	}

	async function checkVideo() {
		videoMsg = '';
		const u = videoUrl.trim();
		if (!u) {
			videoThumb = '';
			return;
		}
		try {
			const r = await api.get<{ id: string; title: string | null; thumb: string }>(`/youtube?url=${encodeURIComponent(u)}`);
			videoThumb = r.thumb;
			if (r.title && !videoTitle) videoTitle = r.title;
			if (r.title && !title.trim()) title = r.title;
		} catch (e) {
			videoThumb = '';
			videoMsg = errMsg(e);
		}
	}

	async function setCover(fid: number) {
		if (!post) return;
		coverId = fid;
		try {
			const p = await api.put<Post>(`/posts/${post.id}`, { cover_file_id: fid });
			coverId = p.cover_file_id;
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	async function uploadInline(f: File): Promise<string | null> {
		if (!post) return null;
		try {
			const { blob, name } = await shrinkImage(f);
			const r = await api.upload<FileItem>(`/posts/${post.id}/files`, blob, name, { kind: 'image' });
			images.push(r);
			if (!coverId) coverId = r.id;
			return r.inline;
		} catch (e) {
			toast.show(errMsg(e), true);
			return null;
		}
	}

	async function trash() {
		if (!post) return;
		const empty = !title.trim() && !body && !images.length && !files.length;
		if (!empty && !confirm('이 글을 휴지통으로 옮길까요? 휴지통에서 되살릴 수 있습니다.')) return;
		try {
			await api.del(`/posts/${post.id}`);
			savedSnap = snapshot(); // 떠날 때 묻지 않도록
			toast.show(empty ? '빈 글을 지웠습니다.' : '휴지통으로 옮겼습니다.');
			go(`/b/${post.board_id}`);
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	async function restore() {
		if (!post) return;
		try {
			fill(await api.post<Post>(`/posts/${post.id}/restore`));
			toast.show('되살렸습니다. 임시 저장 상태입니다.');
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	async function preview() {
		if (dirty && !(await save(undefined, true))) return;
		if (post) window.open(post.url, '_blank', 'noopener');
	}
</script>

<svelte:window onbeforeunload={onBeforeUnload} onkeydown={onKey} />

{#if error}
	<p class="notice bad"><CircleAlert />{error}</p>
	<a href={href('/')}>글 목록으로</a>
{:else if !post || !board}
	<p class="muted">불러오는 중…</p>
{:else}
	<div class="page-head">
		<div>
			<a class="back" href={href(`/b/${board.id}`)}><ArrowLeft />{board.name}</a>
			<h1 class="row">
				{post.state === 'draft' && !post.published_at && !post.title ? '새 글' : '글 고치기'}
				<span class="tag {post.state}">{STATE_LABEL[post.state]}</span>
			</h1>
		</div>
		<div class="status small" aria-live="polite">
			{#if saving}
				<LoaderCircle class="spin" />저장하는 중
			{:else if saveError}
				<span class="bad-text" title={saveError}><CircleAlert />저장하지 못했습니다</span>
			{:else if dirty}
				{isDraft ? '고치는 중' : '저장하지 않은 내용이 있습니다'}
			{:else if savedAt}
				<Check />{savedAt} 저장됨
			{/if}
		</div>
	</div>

	{#if isTrash}
		<div class="notice warn">
			<Trash2 />
			<span class="grow">휴지통에 있는 글입니다. 되살리면 임시 저장 상태로 돌아가고, 그 뒤에 고칠 수 있습니다.</span>
			<button class="sm" onclick={restore}><RotateCcw />되살리기</button>
		</div>
	{:else if post.state === 'scheduled'}
		<p class="notice"><CalendarClock />{date(post.published_at, true)}에 게시될 예정입니다. 그 전에는 방문자에게 보이지 않습니다.</p>
	{/if}

	<div class="layout" class:locked={isTrash}>
		<div class="main">
			<input class="title" type="text" placeholder="제목" aria-label="제목" bind:value={title} maxlength="200" disabled={isTrash} />

			{#if board.kind === 'video'}
				<section class="block">
					<h2><SquarePlay />유튜브 영상</h2>
					<div class="video">
						<div class="grow">
							<label class="field">
								<span>영상 주소</span>
								<input type="url" placeholder="https://www.youtube.com/watch?v=…" bind:value={videoUrl} onchange={checkVideo} disabled={isTrash} />
								{#if videoMsg}<span class="hint bad-text">{videoMsg}</span>{:else}<span class="hint">유튜브의 [공유] 주소를 붙여 넣으세요. 라이브·쇼츠 주소도 됩니다.</span>{/if}
							</label>
							<label class="field last">
								<span>영상 제목</span>
								<input type="text" bind:value={videoTitle} maxlength="200" disabled={isTrash} />
								<span class="hint">비우면 유튜브의 제목을 씁니다.</span>
							</label>
						</div>
						{#if videoThumb}<img src={videoThumb} alt="영상 미리보기" />{/if}
					</div>
				</section>
			{/if}

			{#if board.kind === 'gallery'}
				<section class="block">
					<h2><Images />사진</h2>
					<Photos postId={post.id} bind:images {coverId} oncover={setCover} />
				</section>
			{/if}

			<section class="block">
				{#if board.kind === 'gallery' || board.kind === 'video'}<h2><FileText />설명</h2>{/if}
				<Editor value={post.body} onchange={(h) => (body = h)} onimage={board.kind === 'gallery' ? undefined : uploadInline} />
			</section>

			<section class="block">
				<h2><Paperclip />첨부파일</h2>
				<Attachments postId={post.id} bind:files exts={api.info?.file_exts ?? []} limit={api.info?.upload_limit ?? 0} />
			</section>
		</div>

		<aside class="side">
			<section class="panel">
				<div class="acts">
					{#if isDraft}
						<button class="primary" onclick={() => save('published')} disabled={saving || isTrash}>
							{#if schedule && future}<CalendarClock />예약 게시{:else}<Send />게시하기{/if}
						</button>
						<button onclick={() => save('draft')} disabled={saving || isTrash}><Save />임시 저장</button>
					{:else if !isTrash}
						<button class="primary" onclick={() => save()} disabled={saving || !dirty}><Save />저장</button>
						<button onclick={() => confirm('게시를 내리고 임시 저장 상태로 돌릴까요? 방문자에게 보이지 않게 됩니다.') && save('draft')} disabled={saving}><EyeOff />게시 내리기</button>
					{/if}
					<button onclick={preview} disabled={isTrash}><Eye />미리 보기</button>
				</div>

				<div class="group">
					{#if isDraft}
						<label class="check"><input type="checkbox" bind:checked={schedule} disabled={isTrash} />예약 게시</label>
						{#if schedule}
							<input type="datetime-local" bind:value={when} aria-label="게시할 시각" />
							<span class="hint">게시하기를 누르면 이 시각에 방문자에게 보입니다.</span>
						{/if}
					{:else if !isTrash}
						<label class="field last">
							<span>게시 시각</span>
							<input type="datetime-local" bind:value={when} />
							<span class="hint">앞으로의 시각으로 바꾸면 그때까지 숨겨집니다.</span>
						</label>
					{/if}
				</div>

				{#if post.can_pin}
					<div class="group">
						<label class="check"><input type="checkbox" bind:checked={pinned} disabled={isTrash} />상단 고정</label>
						{#if pinned}
							<label class="field last until">
								<span>고정 기한</span>
								<input type="datetime-local" bind:value={pinnedUntil} />
								<span class="hint">비우면 직접 풀 때까지 고정됩니다.</span>
							</label>
						{/if}
					</div>
				{/if}

				<div class="group">
					<label class="field last">
						<span>글쓴이 이름</span>
						<input type="text" bind:value={author} maxlength="50" disabled={isTrash} />
						<span class="hint">예: 교육부</span>
					</label>
				</div>

				<dl class="facts small">
					<dt>처음 쓴 날</dt>
					<dd>{date(post.created_at, true)}</dd>
					{#if post.views}<dt>조회</dt>
						<dd>{post.views}</dd>{/if}
				</dl>
				<a class="small visit" href={post.url} target="_blank" rel="noopener"><ExternalLink />방문자 화면</a>

				{#if !isTrash}
					<button class="ghost sm trash" onclick={trash}><Trash2 />{!title.trim() && !body && !images.length && !files.length ? '빈 글 지우기' : '휴지통으로'}</button>
				{/if}
			</section>
		</aside>
	</div>
{/if}

<style>
	.layout {
		display: grid;
		grid-template-columns: minmax(0, 1fr) 280px;
		gap: 32px;
		align-items: start;
	}
	.locked .main {
		opacity: 0.6;
		pointer-events: none;
	}
	.title {
		height: 56px;
		font-size: 22px;
		font-weight: 600;
		padding: 0 16px;
		border-radius: var(--r-m);
		margin-bottom: 24px;
	}
	.block {
		margin-bottom: 32px;
	}
	.block h2 {
		font-size: 15px;
		margin-bottom: 12px;
	}
	.field.last {
		margin-bottom: 0;
	}
	.video {
		display: flex;
		gap: 20px;
		align-items: flex-start;
	}
	.video .field:first-child {
		margin-bottom: 16px;
	}
	.video img {
		width: 208px;
		border-radius: var(--r-s);
		margin-top: 26px;
	}
	.side {
		position: sticky;
		top: 88px;
	}
	.side .panel {
		padding: 20px;
		margin: 0;
	}
	.acts {
		display: flex;
		flex-direction: column;
		gap: 8px;
	}
	.group {
		border-top: 1px solid var(--line);
		margin-top: 20px;
		padding-top: 20px;
	}
	.group input[type='datetime-local'] {
		margin-top: 8px;
	}
	.until {
		margin-top: 12px;
	}
	.facts {
		display: grid;
		grid-template-columns: auto 1fr;
		gap: 4px 12px;
		margin: 20px 0 8px;
		padding-top: 20px;
		border-top: 1px solid var(--line);
		color: var(--muted);
	}
	.facts dd {
		margin: 0;
		color: var(--ink-2);
		text-align: right;
	}
	.visit {
		display: inline-flex;
		align-items: center;
		gap: 4px;
	}
	.trash {
		width: 100%;
		margin-top: 16px;
		color: var(--err-ink);
	}
	.trash:hover:not(:disabled) {
		background: var(--err-bg);
	}
	.status {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		min-height: 24px;
		color: var(--muted);
	}
	.status :global(svg.lucide) {
		width: 16px;
		height: 16px;
	}
	.status :global(.spin) {
		animation: spin 1s linear infinite;
	}
	@keyframes spin {
		to {
			transform: rotate(360deg);
		}
	}
	.bad-text {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		color: var(--err-ink);
	}
	@media (max-width: 920px) {
		.layout {
			grid-template-columns: 1fr;
			gap: 24px;
		}
		.side {
			position: static;
		}
		.video {
			flex-direction: column;
		}
		.video img {
			margin-top: 0;
		}
	}
</style>
