<script lang="ts">
	// 글쓰기·고치기. 임시 저장 글은 고치는 대로 저절로 저장하고, 게시된 글은 [저장]을 눌러야 바뀐다(방문자가 보는 글이 반쯤 고친 채로 바뀌지 않도록).
	import { onMount, onDestroy, untrack } from 'svelte';
	import { page } from '$app/state';
	import { beforeNavigate } from '$app/navigation';
	import { api, errMsg, ApiError, embed, publicBoardUrl, leaveTo } from '#lib/api.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { href, go } from '#lib/nav.ts';
	import { date, toLocalInput, fromLocalInput, STATE_LABEL } from '#lib/fmt.ts';
	import Editor from '#lib/Editor.svelte';
	import Photos from '#lib/Photos.svelte';
	import Attachments from '#lib/Attachments.svelte';
	import { shrinkImage } from '#lib/resize.ts';
	import { stickyIn } from '#lib/embed.ts';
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

	// 같이 고치는 사람이 있을 때: 불러온(마지막으로 저장한) 시각을 같이 보내 서버가 먼저 바뀐 글을 덮어쓰지 않게 한다
	let baseAt = '';
	let force = false;
	let conflict = $state(false);
	let editor = $state<Editor>();
	let photos = $state<Photos>();
	let attach = $state<Attachments>();
	// 올리고 있는 본문 사진·갤러리 사진·첨부파일 수. 다 올라갈 때까지 저장을 미룬다 (저장하고 화면을 떠나면 올리던 것이 끊긴다)
	let inlineBusy = $state(0);
	let photoBusy = $state(0);
	let fileBusy = $state(0);
	const uploading = $derived(inlineBusy + photoBusy + fileBusy);
	// 글을 바꾸는 요청은 한 번에 하나씩 보낸다. 그래야 다음 요청이 앞 요청의 수정 시각(baseAt)을 들고 가 스스로와 충돌하지 않는다
	let queue: Promise<unknown> = Promise.resolve();
	function putPost(data: () => Record<string, unknown>): Promise<Post> {
		const run = queue.then(async () => {
			const p = await api.put<Post>(`/posts/${post!.id}`, data());
			baseAt = p.updated_at;
			return p;
		});
		queue = run.catch(() => {});
		return run;
	}
	let editorKey = $state(0); // 본문을 바깥에서 바꿨을 때(되살리기, 최신 글 불러오기) 편집기를 새로 열어 내용을 갱신
	// 저장하지 못한 내용은 브라우저에 보관한다 (로그인이 풀리거나 창이 닫혀도 되살릴 수 있게)
	const bakKey = $derived(`rb_bak_${post?.id ?? id}`);
	let offer = $state<{ t: number; title: string; body: string; author: string } | null>(null);
	function keepLocal() {
		try {
			// 고친 내용이 있을 때만 쓴다. 지우는 것은 저장에 성공했거나 사용자가 버리겠다고 했을 때뿐이다 (열 때 비어 보인다고 지우면 되살릴 수 없다)
			if (dirty && post && !isTrash) localStorage.setItem(bakKey, JSON.stringify({ t: Date.now(), title, body, author }));
		} catch {
			/* 저장소를 못 쓰면 보관하지 못할 뿐 */
		}
	}
	function dropLocal() {
		try {
			localStorage.removeItem(bakKey);
		} catch {
			/* */
		}
	}
	function checkLocal(p: Post) {
		try {
			const raw = localStorage.getItem(bakKey);
			const b = raw ? JSON.parse(raw) : null;
			offer = b && (b.title !== p.title || b.body !== p.body) ? b : null;
			if (!offer) dropLocal();
		} catch {
			offer = null;
		}
	}
	function restoreLocal() {
		if (!offer) return;
		title = offer.title;
		body = offer.body;
		author = offer.author || author;
		offer = null;
		editorKey++;
	}

	// 이미 게시했던(또는 예약 시각이 지난) 글을 내린 것: 다시 게시할 때 그 시각을 그대로 쓸지 고른다
	let prior = $state('');
	let keepDate = $state(true);

	let saved = ''; // 마지막으로 저장한 게시 시각 (게시된 글에서 시각을 고쳤는지 비교)
	const snapshot = () => JSON.stringify([title, body, author, videoUrl, videoTitle, pinned, pinnedUntil, schedule, when]);
	const dirty = $derived.by(() => snapshot() !== savedSnap);
	let savedSnap = $state('');

	const isDraft = $derived(post?.state === 'draft');
	const isTrash = $derived(post?.state === 'trash');
	// 올렸지만 본문에 없는 사진 (갤러리는 사진을 따로 보여 주므로 해당 없음)
	const unused = $derived(board && board.kind !== 'gallery' ? images.filter((f) => !body.includes(`${f.inline}"`)) : []);
	const future = $derived(!!when && new Date(when) > new Date());

	/** 서버에 저장된 글을 받아 둔다 (고치는 칸은 건드리지 않음) */
	function accept(p: Post) {
		post = p;
		saved = toLocalInput(p.published_at);
		if (p.published_at && new Date(p.published_at.replace(' ', 'T')) <= new Date()) prior = p.published_at;
		conflict = false;
	}

	function fill(p: Post) {
		accept(p);
		title = p.title;
		body = p.body;
		author = p.author_name;
		videoUrl = p.video_id ? `https://youtu.be/${p.video_id}` : '';
		videoTitle = p.video_title ?? '';
		videoThumb = p.video_id ? `https://i.ytimg.com/vi/${p.video_id}/hqdefault.jpg` : '';
		pinned = !!p.pinned;
		pinnedUntil = toLocalInput(p.pinned_until);
		when = toLocalInput(p.published_at);
		schedule = p.state === 'scheduled' || (p.state === 'draft' && !!p.published_at && new Date(p.published_at.replace(' ', 'T')) > new Date());
		coverId = p.cover_file_id;
		images = p.images;
		files = p.files;
		savedSnap = snapshot();
		baseAt = p.updated_at;
	}

	async function load() {
		error = '';
		try {
			const p = await api.get<Post>(`/posts/${id}`);
			board = await api.get<Board>(`/boards/${p.board_id}`);
			fill(p);
			editorKey++;
			checkLocal(p);
		} catch (e) {
			error = errMsg(e);
		}
	}
	// 틀 안에서 새 글이 만들어지면 바깥 화면 주소를 그 글의 것으로 (새로고침해도 같은 글)
	$effect(() => {
		if (embed && post) window.parent.postMessage({ rb: 'post', id: post.id }, location.origin);
	});

	onMount(() => {
		load();
		window.addEventListener('rb-before-login', keepLocal);
		return () => window.removeEventListener('rb-before-login', keepLocal);
	});

	/** 보낼 값. status 를 주면 상태도 바꾼다. */
	function payload(status?: 'draft' | 'published') {
		const d: Record<string, unknown> = { title: title.trim(), body, author_name: author.trim() };
		if (baseAt && !force) d.base_updated_at = baseAt;
		if (board?.kind === 'video') {
			d.video_url = videoUrl.trim();
			if (videoTitle.trim()) d.video_title = videoTitle.trim();
		}
		if (post?.can_pin) {
			d.pinned = pinned;
			d.pinned_until = pinned ? fromLocalInput(pinnedUntil) : '';
		}
		if (post?.status === 'draft') {
			// 게시 전: 예약을 켜면 그 시각, 끄면 비움(게시할 때 지금으로). 게시했던 글이면 원래 시각을 지킨다
			d.published_at = schedule ? fromLocalInput(when) : status === 'published' && !keepDate ? '' : prior;
		} else if (when !== saved) {
			d.published_at = fromLocalInput(when); // 이미 게시된 글(게시를 내릴 때도): 시각을 고쳤을 때만
		}
		if (status) d.status = status;
		return d;
	}

	async function save(status?: 'draft' | 'published', quiet = false) {
		if (!post || saving) return false;
		if (uploading) {
			if (!quiet) toast.show('사진이나 파일을 올리는 중입니다. 다 올라간 뒤 다시 눌러 주세요.', true);
			return false;
		}
		if (schedule && status === 'published' && !when) {
			toast.show('예약할 시각을 골라 주세요.', true);
			return false;
		}
		saving = true;
		saveError = '';
		let snap = '';
		try {
			const p = await putPost(() => {
				snap = snapshot();
				return payload(status);
			});
			const more = snapshot() !== snap;
			if (more || uploading || quiet) {
				// 저장하는 동안 더 고쳤거나 파일을 올리기 시작했으면 화면의 내용은 그대로 두고, 저장한 시점까지만 저장된 것으로 친다
				// 저절로 저장할 때도 쓰던 칸을 건드리지 않는다 (제목 끝의 빈칸이 지워지는 것 같은 일이 없게)
				accept(p);
				savedSnap = snap;
				if (!more) dropLocal();
			} else {
				fill(p);
				dropLocal();
			}
			if (p.warnings?.length) toast.show(p.warnings[0], true);
			savedAt = new Date().toTimeString().slice(0, 5);
			if (!quiet) {
				if (status === 'published') toast.show(p.state === 'scheduled' ? `${date(p.published_at, true)}에 게시됩니다.` : '게시했습니다.');
				else if (status === 'draft') toast.show(post.state === 'draft' ? '임시 저장했습니다.' : '게시를 내렸습니다. 임시 저장 상태입니다.');
				else toast.show('저장했습니다.');
			}
			return true;
		} catch (e) {
			saveError = errMsg(e);
			// 값이 잘못돼 거절된 것은 고치기 전에는 다시 보내도 같다. 연결이 끊기거나 서버가 잠깐 멈춘 것은 15초 뒤 다시 해 본다
			if (e instanceof ApiError && e.status >= 400 && e.status < 500) refused = snap;
			else retryAt = Date.now() + 15000;
			if (e instanceof ApiError && e.code === 'conflict') conflict = true; // 저절로 저장은 멈추고, 아래 안내에서 고르게 한다
			else if (!quiet) toast.show(saveError, true);
			return false;
		} finally {
			saving = false;
		}
	}

	/** [게시하기]·[저장]: 저장하고 글 목록으로. 저장하는 사이 더 고쳤거나 알릴 것이 있으면(빠진 사진, 예약 게시) 이 화면에 남는다. */
	async function saveAndLeave(status?: 'published') {
		if (!(await save(status)) || !post || dirty || uploading || post.warnings?.length || post.state !== 'published') return;
		if (embed) leaveTo(publicBoardUrl(board?.slug));
		else go(`/b/${post.board_id}`);
	}

	/** 다른 곳에서 먼저 바뀐 글: 내 내용으로 덮어쓰기 */
	async function overwrite() {
		force = true;
		const ok = await save();
		force = false;
		if (ok) saveError = '';
	}

	/** 다른 곳에서 먼저 바뀐 글: 내 내용을 버리고 최신 글 불러오기 */
	async function reloadLatest() {
		if (!confirm('지금 고친 내용은 사라지고 서버의 최신 글을 불러옵니다. 계속할까요?')) return;
		dropLocal();
		saveError = '';
		await load();
	}

	// 임시 저장 글: 고치고 3초 동안 손을 멈추면 저절로 저장. 쉬지 않고 써도 20초에 한 번은 저장한다
	// 글자를 칠 때마다, 저장이 끝나거나 실패할 때마다 다시 예약한다 (한 번 저장하고 멈추지 않게)
	let timer: ReturnType<typeof setTimeout> | undefined;
	let since = 0; // 저장하지 않은 내용이 생긴 때
	let retryAt = 0;
	let refused = '';
	$effect(() => {
		const now = snapshot();
		const ready = dirty && isDraft && !uploading && !saving && !conflict;
		untrack(() => {
			clearTimeout(timer);
			if (!ready) {
				since = 0;
				return;
			}
			if (now === refused) return;
			const t = Date.now();
			since ||= t;
			const wait = Math.max(retryAt - t, Math.min(3000, Math.max(0, since + 20000 - t)));
			timer = setTimeout(() => save(undefined, true), wait);
		});
	});
	onDestroy(() => clearTimeout(timer));

	// 아무것도 쓰지 않고 나오면 빈 임시 저장 글은 지운다 (관리 화면 안에서 옮길 때).
	// 창을 닫거나 새로고침하거나 사이트로 돌아갈 때는 지우지 않는다: 새로고침이나 뒤로 가기로 같은 글이 다시 열리기 때문. 남은 빈 글은 목록에 보이지 않고 하루 뒤 서버가 지운다
	/** 아무것도 쓰지 않았는가: 제목·본문 글자·본문 사진·영상·사진·첨부가 모두 없다 (편집기의 빈 줄 <p></p> 은 빈 것으로 본다) */
	function isBlank() {
		const text = body.replace(/<[^>]*>/g, '').replace(/&nbsp;|\s/g, '');
		return !title.trim() && !text && !/<(img|iframe|video)\b/i.test(body) && !images.length && !files.length && !post?.video_id && !videoUrl.trim();
	}
	function discardIfBlank() {
		if (!post || !isDraft || post.published_at || dirty) return;
		if (isBlank()) api.discardEmpty(post.id);
	}
	onDestroy(discardIfBlank);

	// 고치는 동안 내용을 브라우저에도 보관 (손을 멈추고 1초 뒤)
	let keepTimer: ReturnType<typeof setTimeout> | undefined;
	$effect(() => {
		snapshot();
		const d = dirty;
		untrack(() => {
			clearTimeout(keepTimer);
			if (d) keepTimer = setTimeout(keepLocal, 1000);
		});
	});
	onDestroy(() => clearTimeout(keepTimer));

	// 저장하지 않은 내용이 있으면 떠나기 전에 묻는다
	beforeNavigate((nav) => {
		if (uploading) {
			if (!confirm('사진이나 파일을 아직 올리는 중입니다. 떠나면 남은 것은 글에 들어가지 않을 수 있습니다. 떠날까요?')) nav.cancel();
			else keepLocal(); // 올리는 중에는 저장하지 않으므로, 쓰던 글은 이 브라우저에 남겨 되살릴 수 있게
			return;
		}
		if (!dirty || !post || isTrash) return;
		if (isDraft) {
			keepLocal();
			// 저장하는 중이면 그 뒤에 이어서 한 번 더 (저장이 시작된 뒤에 고친 것까지)
			if (saving) putPost(() => payload()).then(dropLocal, () => {});
			else save(undefined, true);
			return;
		}
		if (!confirm('저장하지 않은 내용이 있습니다. 이 화면을 떠날까요?')) nav.cancel();
	});
	function onBeforeUnload(e: BeforeUnloadEvent) {
		if ((dirty || uploading) && post && !isTrash) e.preventDefault();
	}
	function onKey(e: KeyboardEvent) {
		// 한글 입력 상태의 맥에서는 key 가 'ㄴ' 이라 자판 자리(code)로도 본다
		if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 's' || (e.code === 'KeyS' && !/^[a-z]$/i.test(e.key)))) {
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
		const before = coverId;
		coverId = fid;
		try {
			const p = await putPost(() => (baseAt ? { cover_file_id: fid, base_updated_at: baseAt } : { cover_file_id: fid }));
			coverId = p.cover_file_id;
		} catch (e) {
			coverId = before;
			if (e instanceof ApiError && e.code === 'conflict') {
				saveError = errMsg(e);
				conflict = true;
			} else toast.show(errMsg(e), true);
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

	/** 첨부로 고르거나 편집기 밖에 놓은 사진도 글 내용에 보이게: 갤러리는 사진 칸, 그 밖에는 본문 끝 */
	function addPhotos(list: File[]) {
		if (board?.kind === 'gallery') photos?.addFiles(list);
		else editor?.insertImages(list, 'end');
	}
	// 화면 아무 데나 놓아도 받는다 (그냥 두면 브라우저가 그 파일을 열면서 쓰던 글이 닫힌다)
	const hasFiles = (e: DragEvent) => !!e.dataTransfer?.types.includes('Files');
	function onDragOver(e: DragEvent) {
		if (hasFiles(e)) e.preventDefault();
	}
	function onDrop(e: DragEvent) {
		if (e.defaultPrevented || !hasFiles(e)) return; // 편집기나 사진 칸이 이미 받았다
		e.preventDefault();
		if (!isTrash) attach?.addFiles(Array.from(e.dataTransfer?.files ?? []));
	}

	async function trash() {
		if (!post) return;
		const empty = isBlank();
		if (!empty && !confirm('이 글을 휴지통으로 옮길까요? 휴지통에서 되살릴 수 있습니다.')) return;
		try {
			await api.del(`/posts/${post.id}`);
			savedSnap = snapshot(); // 떠날 때 묻지 않도록
			dropLocal();
			toast.show(empty ? '빈 글을 지웠습니다.' : '휴지통으로 옮겼습니다.');
			if (embed) leaveTo(publicBoardUrl(board?.slug));
			else go(`/b/${post.board_id}`);
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	async function restore() {
		if (!post) return;
		try {
			fill(await api.post<Post>(`/posts/${post.id}/restore`));
			editorKey++;
			toast.show(isDraft ? '되살렸습니다. 임시 저장 상태입니다.' : '되살렸습니다. 지우기 전 상태로 돌아갔습니다.');
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	/** 미리 보기는 저장하지 않는다. 고친 내용이 있으면 그 내용을 보내 화면만 그려 본다 (게시된 글이 반쯤 고친 채로 바뀌지 않게) */
	function preview() {
		if (!post) return;
		if (dirty) api.openForm(`${post.url}/preview`, { title: title.trim(), body, author_name: author.trim(), video_url: videoUrl.trim(), video_title: videoTitle.trim() });
		else window.open(post.url, '_blank', 'noopener');
	}
</script>

<svelte:window onbeforeunload={onBeforeUnload} onkeydown={onKey} ondragover={onDragOver} ondrop={onDrop} />

{#if error}
	<p class="notice bad"><CircleAlert />{error}</p>
	<a href={embed ? publicBoardUrl() : href('/')} target={embed ? '_top' : undefined}>글 목록으로</a>
{:else if !post || !board}
	<p class="muted">불러오는 중…</p>
{:else}
	<div class="page-head">
		<div>
			<a class="back" href={embed ? publicBoardUrl(board.slug) : href(`/b/${board.id}`)} target={embed ? '_top' : undefined}><ArrowLeft />{board.name}</a>
			<h1 class="row">
				{post.state === 'draft' && !post.published_at && !post.title ? '새 글' : '글 고치기'}
				<span class="tag {post.state}">{STATE_LABEL[post.state]}</span>
			</h1>
		</div>
		<div class="status small" aria-live="polite">
			{#if uploading}
				<LoaderCircle class="spin" />올리는 중 ({uploading}개 남음)
			{:else if saving}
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

	{#if conflict}
		<div class="notice bad" role="alert">
			<CircleAlert />
			<span class="grow">다른 곳(다른 창이나 다른 사람)에서 이 글이 먼저 바뀌어 저장하지 않았습니다. 내 내용은 그대로 남아 있습니다.</span>
			<button class="sm" onclick={overwrite}>내 내용으로 덮어쓰기</button>
			<button class="sm" onclick={reloadLatest}>최신 글 불러오기</button>
		</div>
	{/if}
	{#if offer}
		<div class="notice warn">
			<RotateCcw />
			<span class="grow">저장하지 못한 내용이 이 브라우저에 남아 있습니다 ({new Date(offer.t).toLocaleString('ko-KR')}). 되살릴까요?</span>
			<button class="sm" onclick={restoreLocal}>되살리기</button>
			<button class="sm" onclick={() => { offer = null; dropLocal(); }}>버리기</button>
		</div>
	{/if}

	{#if isTrash}
		<div class="notice warn">
			<Trash2 />
			<span class="grow">{post.can_restore ? '휴지통에 있는 글입니다. 되살리면 지우기 전 상태(게시 또는 임시 저장)로 돌아가고, 그 뒤에 고칠 수 있습니다.' : '게시판 편집자가 지운 글입니다. 되살리려면 편집자에게 부탁해 주세요.'}</span>
			{#if post.can_restore}<button class="sm" onclick={restore}><RotateCcw />되살리기</button>{/if}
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
								{#if videoMsg}<span class="hint bad-text">{videoMsg}</span>{:else}<span class="hint">유튜브의 [공유] 주소를 붙여 넣으세요. 라이브·쇼츠 주소도 됩니다. 영상 없이 글만 올려도 됩니다.</span>{/if}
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
					<Photos bind:this={photos} postId={post.id} bind:images bind:busy={photoBusy} {coverId} oncover={setCover} />
				</section>
			{/if}

			<section class="block">
				{#if board.kind === 'gallery' || board.kind === 'video'}<h2><FileText />설명</h2>{/if}
				{#key editorKey}
					<Editor bind:this={editor} bind:uploading={inlineBusy} value={body} onchange={(h) => (body = h)} onimage={board.kind === 'gallery' ? undefined : uploadInline} onfiles={(l) => attach?.addFiles(l)} />
				{/key}
				{#if unused.length && !uploading && !isTrash}
					<div class="unused">
						<span class="small muted grow">올렸지만 본문에 없는 사진 {unused.length}장. 누르면 본문 끝에 들어갑니다.</span>
						{#if unused.length > 1}<button type="button" class="sm" onclick={() => editor?.appendImages(unused.map((f) => f.inline))}>모두 본문에 넣기</button>{/if}
						<div class="thumbs">
							{#each unused as f (f.id)}
								<button type="button" title="{f.name} 본문에 넣기" onclick={() => editor?.appendImages([f.inline])}><img src={f.thumb} alt="{f.name} 본문에 넣기" loading="lazy" /></button>
							{/each}
						</div>
					</div>
				{/if}
			</section>

			<section class="block">
				<h2><Paperclip />첨부파일</h2>
				<Attachments bind:this={attach} onphotos={board.kind === 'files' ? undefined : addPhotos} postId={post.id} bind:files bind:busy={fileBusy} exts={api.info?.file_exts ?? []} limit={api.info?.upload_limit ?? 0} />
			</section>
		</div>

		<aside class="side" use:stickyIn={16}>
			<section class="panel">
				<div class="acts">
					{#if isDraft}
						<button class="primary" onclick={() => saveAndLeave('published')} disabled={saving || !!uploading || isTrash}>
							{#if schedule && future}<CalendarClock />예약 게시{:else}<Send />게시하기{/if}
						</button>
						<button onclick={() => save('draft')} disabled={saving || !!uploading || isTrash}><Save />임시 저장</button>
					{:else if !isTrash}
						<button class="primary" onclick={() => saveAndLeave()} disabled={saving || !!uploading || !dirty}><Save />저장</button>
						<button onclick={() => confirm('게시를 내리고 임시 저장 상태로 돌릴까요? 방문자에게 보이지 않게 됩니다.') && save('draft')} disabled={saving || !!uploading}><EyeOff />게시 내리기</button>
					{/if}
					<button onclick={preview} disabled={isTrash}><Eye />미리 보기</button>
				</div>

				<div class="group">
					{#if isDraft}
						<label class="check"><input type="checkbox" bind:checked={schedule} disabled={isTrash} />예약 게시</label>
						{#if schedule}
							<input type="datetime-local" bind:value={when} aria-label="게시할 시각" />
							<span class="hint">게시하기를 누르면 이 시각에 방문자에게 보입니다.</span>
						{:else if prior}
							<label class="check"><input type="checkbox" bind:checked={keepDate} disabled={isTrash} />원래 게시 시각 그대로</label>
							<span class="hint">{keepDate ? `다시 게시해도 ${date(prior, true)}로 남습니다.` : '게시하기를 누른 시각으로 바뀝니다.'}</span>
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
						<input type="text" bind:value={author} maxlength="50" disabled={isTrash || !post.can_pin} title={post.can_pin ? '' : '글쓴이 이름은 게시판 편집자만 바꿀 수 있습니다'} />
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
					<button class="ghost sm trash" onclick={trash}><Trash2 />{isBlank() ? '빈 글 지우기' : '휴지통으로'}</button>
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
	.unused {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 8px 12px;
		margin-top: 12px;
	}
	.thumbs {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
		width: 100%;
	}
	.thumbs button {
		padding: 0;
		width: 72px;
		height: 72px;
		overflow: hidden;
	}
	.thumbs img {
		width: 100%;
		height: 100%;
		object-fit: cover;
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
