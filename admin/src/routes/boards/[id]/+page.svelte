<script lang="ts">
	// 게시판 만들기·고치기, 게시판 역할(편집자·작성자·열람자), 초대 링크
	import { untrack } from 'svelte';
	import { page } from '$app/state';
	import { api, errMsg } from '#lib/api.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { href, go } from '#lib/nav.ts';
	import { BOARD_ICONS, boardIcon } from '#lib/icons.ts';
	import { ROLE_LABEL, ROLE_HINT } from '#lib/fmt.ts';
	import type { Board, Kind, Member, ReadLevel, Role, UserHit } from '#lib/types.ts';
	import { ArrowLeft, ExternalLink, List, Settings2, Plus, Save, Trash2, Users, UserMinus, UserPlus, Search, Link2, Copy, FileText, Images, SquarePlay, FolderOpen } from '@lucide/svelte';

	const KIND_ICON = { normal: FileText, gallery: Images, video: SquarePlay, files: FolderOpen };
	const KIND_HINT = { normal: '글과 본문 사진', gallery: '사진 여러 장, 바둑판 목록', video: '유튜브 영상, 썸네일 목록', files: '첨부파일 중심' };

	const isNew = $derived(page.params.id === 'new');
	const id = $derived(Number(page.params.id) || 0);

	let board = $state<Board | null>(null);
	let error = $state('');
	let saving = $state(false);

	let f = $state({
		name: '',
		slug: '',
		kind: 'normal' as Kind,
		description: '',
		read_level: 'public' as ReadLevel,
		comment_level: 'off',
		per_page: 15,
		sort_order: 100,
		enabled: true,
		show_author: true,
		show_views: true,
		icon: ''
	});

	const DefIcon = $derived(boardIcon({ kind: f.kind }));
	const CurIcon = $derived(BOARD_ICONS.find((x) => x.key === f.icon)?.icon ?? DefIcon);

	function fill(b: Board) {
		board = b;
		f = {
			name: b.name,
			slug: b.slug,
			kind: b.kind,
			description: b.description,
			read_level: b.read_level,
			comment_level: b.comment_level,
			per_page: b.per_page,
			sort_order: b.sort_order,
			enabled: !!b.enabled,
			show_author: b.options?.show_author !== false,
			show_views: b.options?.show_views !== false,
			icon: b.options?.icon ?? ''
		};
	}

	$effect(() => {
		const n = isNew;
		const i = id;
		untrack(async () => {
			error = '';
			board = null;
			members = [];
			invite = '';
			if (n) return;
			try {
				fill(await api.get<Board>(`/boards/${i}`));
				members = await api.get<Member[]>(`/boards/${i}/members`);
			} catch (e) {
				error = errMsg(e);
			}
		});
	});

	// 종류에 맞는 한 쪽 글 수 (새 게시판에서 종류를 바꾸면)
	function setKind(k: Kind) {
		if (isNew && f.per_page === (f.kind === 'gallery' ? 12 : 15)) f.per_page = k === 'gallery' ? 12 : 15;
		f.kind = k;
	}

	async function save(e: SubmitEvent) {
		e.preventDefault();
		saving = true;
		const data = {
			name: f.name.trim(),
			slug: f.slug.trim().toLowerCase(),
			kind: f.kind,
			description: f.description.trim(),
			read_level: f.read_level,
			comment_level: f.comment_level,
			per_page: Number(f.per_page),
			sort_order: Number(f.sort_order),
			enabled: f.enabled,
			options: { ...(board?.options ?? {}), show_author: f.show_author, show_views: f.show_views, icon: f.icon }
		};
		try {
			if (isNew) {
				const b = await api.post<Board>('/boards', data);
				toast.show('게시판을 만들었습니다.');
				go(`/boards/${b.id}`, true);
			} else {
				const wasPublic = board?.read_level === 'public';
				fill(await api.put<Board>(`/boards/${id}`, data));
				toast.show(wasPublic !== (f.read_level === 'public') ? '저장했습니다. 사진의 공개 위치도 함께 옮겼습니다.' : '저장했습니다.');
			}
		} catch (e) {
			toast.show(errMsg(e), true);
		} finally {
			saving = false;
		}
	}

	async function remove() {
		if (!board || !confirm(`"${board.name}" 게시판을 지울까요?`)) return;
		try {
			await api.del(`/boards/${board.id}`);
			toast.show('게시판을 지웠습니다.');
			go('/boards', true);
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	// ----- 역할 -----
	let members = $state<Member[]>([]);
	let q = $state('');
	let hits = $state<UserHit[]>([]);
	let searched = $state(false);
	let addRole = $state<Role>('writer');

	async function findUsers(e: SubmitEvent) {
		e.preventDefault();
		try {
			hits = await api.get<UserHit[]>(`/users?q=${encodeURIComponent(q.trim())}`);
			searched = true;
		} catch (err) {
			toast.show(errMsg(err), true);
		}
	}
	async function setRole(accountId: number, role: Role | '') {
		try {
			members = await api.post<Member[]>(`/boards/${id}/members`, { account_id: accountId, role });
			toast.show(role ? `${ROLE_LABEL[role]}(으)로 정했습니다.` : '역할을 뺐습니다.');
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	// ----- 초대 -----
	let invRole = $state<Role>('writer');
	let invDays = $state(7);
	let invUses = $state(1);
	let invite = $state('');
	async function makeInvite() {
		try {
			const r = await api.post<{ url: string }>(`/boards/${id}/invite`, { role: invRole, days: Number(invDays), max_uses: Number(invUses) });
			invite = r.url;
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}
	async function copy() {
		try {
			await navigator.clipboard.writeText(invite);
			toast.show('링크를 복사했습니다.');
		} catch {
			toast.show('복사하지 못했습니다. 링크를 직접 골라 복사해 주세요.', true);
		}
	}
</script>

<div class="page-head">
	<div>
		<a class="back" href={href('/boards')}><ArrowLeft />게시판</a>
		<h1>{isNew ? '게시판 만들기' : (board?.name ?? '게시판')}</h1>
	</div>
	{#if board}
		<div class="row">
			<a class="btn" href={board.url} target="_blank" rel="noopener"><ExternalLink />게시판 보기</a>
			<a class="btn" href={href(`/b/${board.id}`)}><List />글 목록</a>
		</div>
	{/if}
</div>

{#if !api.isAdmin}
	<p class="notice warn">게시판 관리자만 볼 수 있습니다.</p>
{:else if error}
	<p class="notice bad">{error}</p>
{:else if !isNew && !board}
	<p class="muted">불러오는 중…</p>
{:else}
	<form class="panel" onsubmit={save}>
		<h2><Settings2 />기본 설정</h2>
		<div class="grid2">
			<label class="field">
				<span>이름</span>
				<input type="text" bind:value={f.name} maxlength="50" required placeholder="예: 교회 소식" />
			</label>
			<label class="field">
				<span>주소</span>
				<input type="text" bind:value={f.slug} maxlength="40" required pattern="[a-zA-Z][a-zA-Z0-9\-]*" placeholder="예: news" />
				<span class="hint">/board/<b>{f.slug || '…'}</b> · 영문 소문자로 시작, 영문·숫자·- 만</span>
			</label>
		</div>

		<div class="field">
			<span class="field-label">종류</span>
			<div class="kinds">
				{#each Object.entries(api.info?.kinds ?? {}) as [k, label] (k)}
					{@const Icon = KIND_ICON[k as Kind]}
					<label class="kind" class:on={f.kind === k}>
						<input type="radio" name="kind" value={k} checked={f.kind === k} onchange={() => setKind(k as Kind)} disabled={!isNew && !!board?.post_count && board.kind !== k} />
						<Icon />
						<span>
							<b>{label}</b>
							<span class="small muted">{KIND_HINT[k as Kind]}</span>
						</span>
					</label>
				{/each}
			</div>
			{#if !isNew && board?.post_count}<span class="hint">글이 있는 게시판은 종류를 바꿀 수 없습니다.</span>{/if}
		</div>

		<label class="field">
			<span>설명</span>
			<input type="text" bind:value={f.description} maxlength="300" placeholder="게시판 제목 아래 보이는 한 줄 (선택)" />
		</label>

		<div class="field">
			<span class="field-label">아이콘</span>
			<div class="iconpick" role="radiogroup" aria-label="게시판 아이콘">
				<button type="button" class="ic" class:on={f.icon === ''} role="radio" aria-checked={f.icon === ''} title="종류에 따른 기본" onclick={() => (f.icon = '')}><DefIcon /><span>기본</span></button>
				{#each BOARD_ICONS as it (it.key)}
					{@const I = it.icon}
					<button type="button" class="ic" class:on={f.icon === it.key} role="radio" aria-checked={f.icon === it.key} title={it.label} onclick={() => (f.icon = it.key)}><I /><span>{it.label}</span></button>
				{/each}
			</div>
			<span class="hint">게시판 목록과, 사이트에서 게시판 제목 아래 설명 앞에 보입니다. 지금 고른 것: <CurIcon class="inl" /> {f.icon === '' ? '종류에 따른 기본' : BOARD_ICONS.find((x) => x.key === f.icon)?.label}</span>
		</div>

		<div class="grid2">
			<label class="field">
				<span>읽기 권한</span>
				<select bind:value={f.read_level}>
					{#each Object.entries(api.info?.read_levels ?? {}) as [k, label] (k)}
						<option value={k}>{label}</option>
					{/each}
				</select>
				<span class="hint">
					{#if f.read_level === 'public'}로그인하지 않은 방문자도 읽습니다. 메인 화면의 최근 글에도 나옵니다.
					{:else if f.read_level === 'login'}통합 로그인을 한 사람이면 누구나 읽습니다.
					{:else if f.read_level === 'member'}교인 확인을 마친 계정만 읽습니다.
					{:else}아래에서 역할을 준 사람(열람자 이상)만 읽습니다.{/if}
				</span>
			</label>
			<label class="field">
				<span>댓글</span>
				<select bind:value={f.comment_level}>
					{#each Object.entries(api.info?.comment_levels ?? {}) as [k, label] (k)}
						<option value={k}>{label}</option>
					{/each}
				</select>
				<span class="hint">댓글 화면은 다음 버전에서 엽니다. 지금은 설정만 저장됩니다.</span>
			</label>
		</div>

		<div class="grid2">
			<label class="field">
				<span>한 쪽에 보일 글 수</span>
				<input type="number" bind:value={f.per_page} min="4" max="100" />
			</label>
			<label class="field">
				<span>순서</span>
				<input type="number" bind:value={f.sort_order} min="0" max="9999" />
				<span class="hint">작을수록 앞에 보입니다.</span>
			</label>
		</div>

		<div class="checks">
			<label class="check"><input type="checkbox" bind:checked={f.enabled} />사용함</label>
			<label class="check"><input type="checkbox" bind:checked={f.show_author} />글쓴이 보이기</label>
			<label class="check"><input type="checkbox" bind:checked={f.show_views} />조회수 보이기</label>
		</div>

		<div class="foot">
			<button type="submit" class="primary" disabled={saving}>{#if isNew}<Plus />만들기{:else}<Save />저장{/if}</button>
			{#if board}
				<span class="grow"></span>
				<button type="button" class="ghost danger" onclick={remove} disabled={!!board.post_count} title={board.post_count ? '글이 있는 게시판은 지울 수 없습니다' : ''}><Trash2 />게시판 지우기</button>
			{/if}
		</div>
	</form>

	{#if board}
		<section class="panel">
			<h2><Users />역할</h2>
			<dl class="roles small">
				{#each ['editor', 'writer', 'reader'] as r (r)}
					<dt>{ROLE_LABEL[r]}</dt>
					<dd>{ROLE_HINT[r]}</dd>
				{/each}
			</dl>
			<p class="muted small">관리자는 모든 게시판을 다룹니다. 그 밖의 사람은 여기서 역할을 받아야 글을 쓸 수 있습니다.</p>

			{#if members.length}
				<ul class="people">
					{#each members as m (m.account_id)}
						<li>
							<span class="avatar">{(m.name ?? '?').slice(0, 1)}</span>
							<span class="who">{m.name ?? '(알 수 없음)'} <span class="muted small">{m.login_id ?? ''}</span></span>
							<select value={m.role} onchange={(e) => setRole(m.account_id, e.currentTarget.value as Role)} aria-label="{m.name} 역할">
								<option value="editor">편집자</option>
								<option value="writer">작성자</option>
								<option value="reader">열람자</option>
							</select>
							<button class="ghost sm icon-btn del" title="역할 빼기" aria-label="{m.name} 역할 빼기" onclick={() => confirm(`${m.name}님의 역할을 뺄까요?`) && setRole(m.account_id, '')}><UserMinus /></button>
						</li>
					{/each}
				</ul>
			{:else}
				<p class="empty-line small muted">아직 역할을 받은 사람이 없습니다.</p>
			{/if}

			<h3>사람 더하기</h3>
			<form class="row" onsubmit={findUsers}>
				<label class="search grow" style="max-width:280px">
					<Search />
					<input type="search" placeholder="이름이나 아이디" aria-label="찾을 사람" bind:value={q} />
				</label>
				<select bind:value={addRole} style="width:auto" aria-label="줄 역할">
					<option value="editor">편집자로</option>
					<option value="writer">작성자로</option>
					<option value="reader">열람자로</option>
				</select>
				<button type="submit">찾기</button>
			</form>
			{#if searched}
				{#if hits.length}
					<ul class="people">
						{#each hits as h (h.account_id)}
							<li>
								<span class="avatar">{h.name.slice(0, 1)}</span>
								<span class="who">{h.name} <span class="muted small">{h.login_id}</span></span>
								{#if h.member_verified}<span class="tag published">교인 확인</span>{/if}
								{#if members.some((m) => m.account_id === h.account_id)}
									<span class="small muted">{ROLE_LABEL[members.find((m) => m.account_id === h.account_id)!.role]}</span>
								{:else}
									<button class="sm" onclick={() => setRole(h.account_id, addRole)}><UserPlus />{ROLE_LABEL[addRole]}로 더하기</button>
								{/if}
							</li>
						{/each}
					</ul>
				{:else}
					<p class="empty-line small muted">찾는 사람이 없습니다.</p>
				{/if}
				<p class="hint">게시판에 한 번 이상 들어온 사람만 찾을 수 있습니다. 처음인 사람은 아래의 초대 링크를 보내 주세요.</p>
			{/if}

			<h3>초대 링크</h3>
			<p class="muted small">
				링크를 받은 사람이 통합 로그인에 가입하거나 로그인하면 이 게시판의 역할을 받습니다.
				초대 링크로 들어온 계정은 교인 확인도 함께 되니, 교인에게만 보내 주세요.
			</p>
			<div class="row">
				<select bind:value={invRole} style="width:auto" aria-label="초대할 역할">
					<option value="editor">편집자</option>
					<option value="writer">작성자</option>
					<option value="reader">열람자</option>
				</select>
				<label class="row small">기한 <input type="number" bind:value={invDays} min="1" max="30" style="width:72px" />일</label>
				<label class="row small">인원 <input type="number" bind:value={invUses} min="1" max="100" style="width:72px" />명</label>
				<button onclick={makeInvite}><Link2 />링크 만들기</button>
			</div>
			{#if invite}
				<div class="invite">
					<input type="text" readonly value={invite} aria-label="초대 링크" onfocus={(e) => e.currentTarget.select()} />
					<button class="primary" onclick={copy}><Copy />복사</button>
				</div>
			{/if}
		</section>
	{/if}
{/if}

<style>
	.iconpick { display: grid; grid-template-columns: repeat(auto-fill, minmax(84px, 1fr)); gap: 6px; }
	.ic { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 10px 4px 8px; border: 1px solid var(--line-strong); border-radius: var(--r-s); background: transparent; color: var(--ink-2); font-size: 12px; line-height: 1.3; text-align: center; cursor: pointer; transition: border-color 0.15s var(--ease), background-color 0.15s var(--ease); }
	.ic:hover { border-color: var(--accent); }
	.ic.on { border-color: var(--accent); background: var(--accent-tint); color: var(--ink); box-shadow: inset 0 0 0 1px var(--accent); }
	.ic > :global(svg.lucide) { width: 20px; height: 20px; }
	.hint :global(svg.inl) { width: 15px; height: 15px; vertical-align: -3px; }
	.kinds {
		display: grid;
		grid-template-columns: repeat(4, 1fr);
		gap: 8px;
	}
	.kind {
		display: flex;
		align-items: flex-start;
		gap: 10px;
		padding: 12px;
		border: 1px solid var(--line-strong);
		border-radius: var(--r-s);
		cursor: pointer;
		transition:
			border-color 0.15s var(--ease),
			background-color 0.15s var(--ease);
	}
	.kind > :global(svg.lucide) {
		color: var(--muted);
		margin-top: 2px;
	}
	.kind > span {
		display: flex;
		flex-direction: column;
		line-height: 1.4;
		gap: 2px;
	}
	.kind b {
		font-weight: 500;
	}
	.kind:hover {
		border-color: #a9b2c4;
	}
	.kind.on {
		border-color: var(--accent);
		background: var(--accent-tint);
	}
	.kind.on > :global(svg.lucide) {
		color: var(--accent-text);
	}
	.kind input {
		position: absolute;
		opacity: 0;
		pointer-events: none;
	}
	.kind:has(input:focus-visible) {
		outline: 2px solid var(--accent);
		outline-offset: 2px;
	}
	.kind:has(input:disabled) {
		opacity: 0.45;
		cursor: default;
	}
	.checks {
		display: flex;
		gap: 12px 24px;
		flex-wrap: wrap;
		margin-bottom: 24px;
	}
	.foot {
		display: flex;
		align-items: center;
		gap: 8px;
		border-top: 1px solid var(--line);
		padding-top: 20px;
	}
	.roles {
		display: grid;
		grid-template-columns: auto 1fr;
		gap: 4px 16px;
		margin: 0 0 12px;
	}
	.roles dt {
		font-weight: 500;
	}
	.roles dd {
		margin: 0;
		color: var(--ink-2);
	}
	.people {
		list-style: none;
		margin: 12px 0 0;
		padding: 0;
		border-top: 1px solid var(--line-strong);
	}
	.people li {
		display: flex;
		align-items: center;
		gap: 12px;
		min-height: 56px;
		padding: 8px 0;
		border-bottom: 1px solid var(--line);
	}
	.people select {
		width: 120px;
		height: 36px;
		font-size: 14px;
	}
	.avatar {
		width: 32px;
		height: 32px;
		border-radius: 50%;
		background: var(--raised);
		color: var(--ink-2);
		font-size: 14px;
		font-weight: 600;
		display: inline-flex;
		align-items: center;
		justify-content: center;
		flex: none;
	}
	.who {
		flex: 1;
		min-width: 0;
	}
	.del:hover:not(:disabled) {
		color: var(--err-ink);
		background: var(--err-bg);
	}
	.empty-line {
		padding: 16px 0;
		margin: 0;
		border-top: 1px solid var(--line-strong);
		border-bottom: 1px solid var(--line);
	}
	h3 {
		margin-top: 32px;
	}
	.invite {
		display: flex;
		gap: 8px;
		margin-top: 12px;
	}
	@media (max-width: 760px) {
		.kinds {
			grid-template-columns: 1fr 1fr;
		}
	}
</style>
