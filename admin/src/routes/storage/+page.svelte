<script lang="ts">
	// 저장공간 관리 (관리자): 사용량, 큰 파일, 정리(쓰지 않는 사진·고아 파일·빈 기록), 휴지통 비우기
	import { onMount } from 'svelte';
	import { HardDrive, Image, FileText, Database, Trash2, ScanSearch, Eraser, ChevronLeft, ChevronRight, TriangleAlert, CircleCheck, FileQuestion, ImageOff } from '@lucide/svelte';
	import { api, errMsg } from '#lib/api.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { href } from '#lib/nav.ts';
	import { date, size } from '#lib/fmt.ts';
	import type { StorageFile, StorageScan, StorageSummary } from '#lib/types.ts';

	let sum = $state<StorageSummary | null>(null);
	let error = $state('');

	async function loadSummary() {
		try {
			sum = await api.get<StorageSummary>('/storage');
			if (api.info) api.info.storage = { used: sum.used, quota: sum.quota, level: sum.level };
		} catch (e) {
			error = errMsg(e);
		}
	}

	// ----- 큰 파일 -----
	let kind = $state('');
	let pageNo = $state(1);
	let big = $state<{ items: StorageFile[]; total: number; page: number; pages: number } | null>(null);
	async function loadBig() {
		try {
			big = await api.get(`/storage/files?kind=${kind}&page=${pageNo}`);
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}
	function setKind(k: string) {
		kind = k;
		pageNo = 1;
		loadBig();
	}
	async function removeFile(f: StorageFile) {
		if (!confirm(`"${f.name}" (${size(f.size)})을(를) 지울까요? 글에서도 사라지고 되돌릴 수 없습니다.`)) return;
		try {
			if (!(await api.removeFile(f.id))) return;
			toast.show('파일을 지웠습니다.');
			loadBig();
			loadSummary();
		} catch (e) {
			toast.show(errMsg(e), true);
		}
	}

	// ----- 휴지통 -----
	let emptying = $state(false);
	async function emptyTrash() {
		if (!sum || !confirm(`휴지통의 글 ${sum.trash.posts}개를 사진·첨부와 함께 지금 완전히 지울까요? 되돌릴 수 없습니다.`)) return;
		emptying = true;
		try {
			const r = await api.post<{ posts: number; bytes: number; summary: StorageSummary }>('/storage/empty-trash');
			sum = r.summary;
			toast.show(`휴지통을 비웠습니다. ${size(r.bytes)}를 확보했습니다.`);
			loadBig();
		} catch (e) {
			toast.show(errMsg(e), true);
		} finally {
			emptying = false;
		}
	}

	// ----- 정리 -----
	let scan = $state<StorageScan | null>(null);
	let scanning = $state(false);
	let cleaning = $state(false);
	let pick = $state({ unused: new Set<number>(), orphans: new Set<string>(), missing: new Set<number>() });
	async function runScan() {
		scanning = true;
		try {
			scan = await api.get<StorageScan>('/storage/scan');
			// 처음에는 모두 고른 상태
			pick = {
				unused: new Set(scan.unused.items.map((f) => f.id)),
				orphans: new Set(scan.orphans.items.map((f) => f.path)),
				missing: new Set(scan.missing.items.map((f) => f.id))
			};
		} catch (e) {
			toast.show(errMsg(e), true);
		} finally {
			scanning = false;
		}
	}
	function toggle<T>(set: Set<T>, v: T) {
		const n = new Set(set);
		if (n.has(v)) n.delete(v);
		else n.add(v);
		return n;
	}
	const pickedCount = $derived(pick.unused.size + pick.orphans.size + pick.missing.size);
	const pickedBytes = $derived(
		scan
			? scan.unused.items.filter((f) => pick.unused.has(f.id)).reduce((a, f) => a + f.size, 0) +
					scan.orphans.items.filter((f) => pick.orphans.has(f.path)).reduce((a, f) => a + f.size, 0)
			: 0
	);
	async function clean() {
		if (!pickedCount || !confirm(`고른 ${pickedCount}개를 정리할까요? 파일이 지워지고 되돌릴 수 없습니다.`)) return;
		cleaning = true;
		try {
			const r = await api.post<{ unused: number; orphans: number; missing: number; bytes: number; summary: StorageSummary }>('/storage/clean', {
				unused: [...pick.unused],
				orphans: [...pick.orphans],
				missing: [...pick.missing]
			});
			sum = r.summary;
			toast.show(`${r.unused + r.orphans + r.missing}개를 정리하고 ${size(r.bytes)}를 확보했습니다.`);
			await runScan();
			loadBig();
		} catch (e) {
			toast.show(errMsg(e), true);
		} finally {
			cleaning = false;
		}
	}

	onMount(() => {
		if (!api.isAdmin) return;
		loadSummary();
		loadBig();
	});

	const barMax = $derived(sum ? Math.max(1, ...sum.boards.map((b) => b.bytes)) : 1);
	const STATE: Record<string, string> = { draft: '임시 저장', scheduled: '예약', trash: '휴지통', published: '' };
</script>

<div class="page-head">
	<div>
		<h1>저장공간</h1>
		<p class="muted small sub">사진과 첨부파일이 차지하는 공간을 보고 정리합니다. 사진은 원본 없이 WebP 두 장(보기용·목록용)으로 저장됩니다.</p>
	</div>
</div>

{#if !api.isAdmin}
	<p class="notice warn">게시판 관리자만 볼 수 있습니다.</p>
{:else if error}
	<p class="notice bad">{error}</p>
{:else if !sum}
	<p class="muted">불러오는 중…</p>
{:else}
	<!-- 사용량 -->
	<section class="panel">
		<h2><HardDrive />사용량</h2>
		<div class="usage">
			<p class="figure"><b>{size(sum.used)}</b><span class="muted"> / {size(sum.quota)}</span><span class="pct {sum.level}">{sum.percent}%</span></p>
			<div class="bar {sum.level}" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow={sum.percent} aria-label="저장 공간 사용률">
				<span style="width: {Math.min(100, sum.percent)}%"></span>
			</div>
			{#if sum.level === 'full'}
				<p class="notice bad"><TriangleAlert />저장 공간이 거의 찼습니다. 98%가 되면 사진과 파일을 더 올릴 수 없습니다. 아래에서 정리하거나 설정의 전체 저장 공간을 늘려 주세요.</p>
			{:else if sum.level === 'warn'}
				<p class="notice warn"><TriangleAlert />저장 공간의 80%를 넘었습니다. 큰 파일과 휴지통을 정리해 두면 좋습니다.</p>
			{/if}
			<p class="hint">전체 저장 공간은 <a href={href('/settings')}>설정</a>에서 바꿉니다. 호스팅 용량보다 조금 작게 정하세요.</p>
		</div>

		<div class="split">
			<div>
				<h3>종류별</h3>
				<dl class="facts">
					<dt><Image />사진</dt>
					<dd>{sum.kinds.image.count.toLocaleString()}장</dd>
					<dd class="num">{size(sum.kinds.image.bytes)}</dd>
					<dt><FileText />첨부파일</dt>
					<dd>{sum.kinds.file.count.toLocaleString()}개</dd>
					<dd class="num">{size(sum.kinds.file.bytes)}</dd>
					<dt><Database />데이터베이스</dt>
					<dd class="muted small">{sum.db.all !== null ? `전체 ${size(sum.db.all)}` : '알 수 없음'}</dd>
					<dd class="num">{sum.db.board !== null ? size(sum.db.board) : '—'}</dd>
				</dl>
				<p class="hint">데이터베이스는 게시판 표의 크기입니다(파일 공간과 따로 계산). "전체"는 같은 데이터베이스의 다른 프로그램을 합친 값입니다.</p>
			</div>
			<div>
				<h3>게시판별</h3>
				<ul class="boards">
					{#each sum.boards as b (b.id)}
						<li>
							<span class="name">{b.name}</span>
							<span class="track"><span style="width: {(b.bytes / barMax) * 100}%"></span></span>
							<span class="num">{size(b.bytes)}</span>
						</li>
					{/each}
				</ul>
			</div>
		</div>

		<div class="trash">
			<Trash2 />
			<span class="grow">
				휴지통: 글 {sum.trash.posts}개 · {size(sum.trash.bytes)}
				<span class="muted small">{sum.trash.days}일이 지나면 저절로 지워집니다.</span>
			</span>
			<button class="danger sm" onclick={emptyTrash} disabled={!sum.trash.posts || emptying}><Eraser />지금 비우기</button>
		</div>
	</section>

	<!-- 큰 파일 -->
	<section class="panel">
		<h2><FileText />큰 파일</h2>
		<div class="tabs" role="group" aria-label="파일 종류">
			<button aria-pressed={kind === ''} onclick={() => setKind('')}>전체</button>
			<button aria-pressed={kind === 'image'} onclick={() => setKind('image')}>사진</button>
			<button aria-pressed={kind === 'file'} onclick={() => setKind('file')}>첨부파일</button>
		</div>
		{#if !big}
			<p class="muted">불러오는 중…</p>
		{:else if !big.items.length}
			<div class="empty">파일이 없습니다.</div>
		{:else}
			<ul class="files">
				{#each big.items as f (f.id)}
					<li>
						<span class="thumb">
							{#if f.thumb}<img src={f.thumb} alt="" loading="lazy" />{:else}<FileText />{/if}
						</span>
						<span class="what">
							<a class="fname" href={f.url} target="_blank" rel="noopener">{f.name}</a>
							<span class="small muted">
								{f.board_name ?? '?'} ·
								{#if f.post_id}<a href={href(`/p/${f.post_id}`)}>{f.post_title || '(제목 없음)'}</a>{/if}
								{#if f.post_state && STATE[f.post_state]}<span class="tag {f.post_state}">{STATE[f.post_state]}</span>{/if}
							</span>
						</span>
						<span class="small muted when">{date(f.created_at)}</span>
						<span class="num">{size(f.size)}</span>
						<button class="ghost sm icon-btn del" title="지우기" aria-label="{f.name} 지우기" onclick={() => removeFile(f)}><Trash2 /></button>
					</li>
				{/each}
			</ul>
			{#if big.pages > 1}
				<nav class="pager" aria-label="쪽">
					<button class="sm ghost icon-btn" aria-label="이전 쪽" disabled={pageNo <= 1} onclick={() => (pageNo--, loadBig())}><ChevronLeft /></button>
					<span class="small muted">{big.page} / {big.pages}</span>
					<button class="sm ghost icon-btn" aria-label="다음 쪽" disabled={pageNo >= big.pages} onclick={() => (pageNo++, loadBig())}><ChevronRight /></button>
				</nav>
			{/if}
		{/if}
	</section>

	<!-- 정리 -->
	<section class="panel">
		<h2><ScanSearch />정리</h2>
		<p class="muted small">
			지워도 되는 파일을 찾습니다. 찾기만 하고 바로 지우지는 않습니다. 방금 올린 파일은 글을 쓰는 중일 수 있어 하루가 지난 것만 고릅니다.
		</p>
		<button onclick={runScan} disabled={scanning}><ScanSearch />{scanning ? '찾는 중…' : scan ? '다시 찾기' : '찾기'}</button>

		{#if scan}
			{#if !scan.unused.items.length && !scan.orphans.items.length && !scan.missing.items.length}
				<p class="notice ok"><CircleCheck />정리할 것이 없습니다.</p>
			{:else}
				{#if scan.unused.items.length}
					<div class="group">
						<label class="check head">
							<input
								type="checkbox"
								checked={pick.unused.size === scan.unused.items.length}
								onchange={(e) => (pick.unused = e.currentTarget.checked ? new Set(scan!.unused.items.map((f) => f.id)) : new Set())}
							/>
							<b>본문에서 쓰지 않는 사진</b>
							<span class="muted small">{scan.unused.items.length}개 · {size(scan.unused.bytes)}</span>
						</label>
						<p class="hint">본문에 넣었다가 본문에서 지운 사진입니다. 글에는 보이지 않는데 파일만 남아 있습니다. 휴지통 글의 사진은 되살릴 수 있어 넣지 않았습니다.</p>
						<ul class="cands">
							{#each scan.unused.items as f (f.id)}
								<li>
									<input type="checkbox" checked={pick.unused.has(f.id)} onchange={() => (pick.unused = toggle(pick.unused, f.id))} aria-label="{f.name} 고르기" />
									<span class="thumb sm">{#if f.thumb}<img src={f.thumb} alt="" loading="lazy" />{:else}<ImageOff />{/if}</span>
									<span class="what">
										<span>{f.name}</span>
										<span class="small muted">{f.board_name} · {#if f.post_id}<a href={href(`/p/${f.post_id}`)}>{f.post_title || '(제목 없음)'}</a>{/if}</span>
									</span>
									<span class="num small">{size(f.size)}</span>
								</li>
							{/each}
						</ul>
					</div>
				{/if}

				{#if scan.orphans.items.length}
					<div class="group">
						<label class="check head">
							<input
								type="checkbox"
								checked={pick.orphans.size === scan.orphans.items.length}
								onchange={(e) => (pick.orphans = e.currentTarget.checked ? new Set(scan!.orphans.items.map((f) => f.path)) : new Set())}
							/>
							<b>기록 없는 파일</b>
							<span class="muted small">{scan.orphans.items.length}개 · {size(scan.orphans.bytes)}</span>
						</label>
						<p class="hint">파일 폴더(attach)에는 있는데 어느 글에도 속하지 않는 파일입니다. 올리다 끊겼거나, 손으로 복사한 파일일 수 있습니다.</p>
						<ul class="cands">
							{#each scan.orphans.items as f (f.path)}
								<li>
									<input type="checkbox" checked={pick.orphans.has(f.path)} onchange={() => (pick.orphans = toggle(pick.orphans, f.path))} aria-label="{f.path} 고르기" />
									<span class="thumb sm"><FileQuestion /></span>
									<span class="what"><span class="mono small">{f.path}</span><span class="small muted">{date(f.modified, true)}</span></span>
									<span class="num small">{size(f.size)}</span>
								</li>
							{/each}
						</ul>
					</div>
				{/if}

				{#if scan.missing.items.length}
					<div class="group">
						<label class="check head">
							<input
								type="checkbox"
								checked={pick.missing.size === scan.missing.items.length}
								onchange={(e) => (pick.missing = e.currentTarget.checked ? new Set(scan!.missing.items.map((f) => f.id)) : new Set())}
							/>
							<b>파일이 없는 기록</b>
							<span class="muted small">{scan.missing.items.length}개</span>
						</label>
						<p class="hint">글에는 붙어 있는데 실제 파일이 사라진 것입니다. 글에서 깨진 사진이나 내려받기 오류로 보입니다. 정리하면 글에서 빠집니다.</p>
						<ul class="cands">
							{#each scan.missing.items as f (f.id)}
								<li>
									<input type="checkbox" checked={pick.missing.has(f.id)} onchange={() => (pick.missing = toggle(pick.missing, f.id))} aria-label="{f.name} 고르기" />
									<span class="thumb sm"><ImageOff /></span>
									<span class="what">
										<span>{f.name}</span>
										<span class="small muted">{f.board_name} · {#if f.post_id}<a href={href(`/p/${f.post_id}`)}>{f.post_title || '(제목 없음)'}</a>{/if}</span>
									</span>
								</li>
							{/each}
						</ul>
					</div>
				{/if}

				<div class="go">
					<button class="primary" onclick={clean} disabled={!pickedCount || cleaning}><Eraser />고른 {pickedCount}개 정리{pickedBytes ? ` (${size(pickedBytes)})` : ''}</button>
					{#if scan.unused.items.length >= scan.limit || scan.orphans.items.length >= scan.limit}
						<span class="small muted">한 번에 {scan.limit}개까지 보입니다. 정리한 뒤 다시 찾으면 나머지가 보입니다.</span>
					{/if}
				</div>
			{/if}
			<p class="hint">폴더의 실제 파일 크기 {size(scan.disk)} · 기록된 크기 {size(scan.recorded)}</p>
		{/if}
	</section>
{/if}

<style>
	.sub {
		margin: 4px 0 0;
	}
	h3 {
		margin: 0 0 12px;
		color: var(--ink-2);
	}
	.figure {
		display: flex;
		align-items: baseline;
		gap: 4px;
		margin: 0 0 12px;
		font-variant-numeric: tabular-nums;
	}
	.figure b {
		font-size: 28px;
		font-weight: 600;
		letter-spacing: -0.01em;
	}
	.pct {
		margin-left: auto;
		font-weight: 500;
		color: var(--ink-2);
	}
	.pct.warn {
		color: var(--warn-ink);
	}
	.pct.full {
		color: var(--err-ink);
	}
	.bar {
		height: 10px;
		border-radius: 5px;
		background: var(--raised);
		overflow: hidden;
		margin-bottom: 12px;
	}
	.bar span {
		display: block;
		height: 100%;
		min-width: 2px;
		border-radius: 5px;
		background: var(--accent);
		transition: width 0.4s var(--ease);
	}
	.bar.warn span {
		background: #c98a12;
	}
	.bar.full span {
		background: var(--err-ink);
	}
	.usage .notice {
		margin: 12px 0 0;
	}
	.notice.ok {
		background: var(--ok-bg);
		color: var(--ok-ink);
		margin: 16px 0 0;
	}
	.split {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: 24px 40px;
		margin-top: 28px;
		padding-top: 24px;
		border-top: 1px solid var(--line);
	}
	.facts {
		display: grid;
		grid-template-columns: 1fr auto auto;
		gap: 0 16px;
		margin: 0;
		border-top: 1px solid var(--line-strong);
	}
	.facts dt,
	.facts dd {
		display: flex;
		align-items: center;
		min-height: 44px;
		margin: 0;
		border-bottom: 1px solid var(--line);
	}
	.facts dt {
		gap: 8px;
	}
	.facts dt :global(svg.lucide) {
		color: var(--muted);
		width: 16px;
		height: 16px;
	}
	.facts dd {
		color: var(--ink-2);
		font-size: 14px;
	}
	.num {
		justify-content: flex-end;
		text-align: right;
		font-variant-numeric: tabular-nums;
		white-space: nowrap;
	}
	.boards {
		list-style: none;
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--line-strong);
	}
	.boards li {
		display: grid;
		grid-template-columns: minmax(80px, 1fr) 2fr auto;
		align-items: center;
		gap: 12px;
		min-height: 44px;
		border-bottom: 1px solid var(--line);
		font-size: 14px;
	}
	.boards .name {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.track {
		height: 6px;
		border-radius: 3px;
		background: var(--raised);
		overflow: hidden;
	}
	.track span {
		display: block;
		height: 100%;
		border-radius: 3px;
		background: var(--line-strong);
	}
	.boards li:first-child .track span {
		background: var(--accent);
	}
	.boards .num {
		min-width: 64px;
		color: var(--ink-2);
	}
	.trash {
		display: flex;
		align-items: center;
		gap: 10px;
		margin-top: 24px;
		padding-top: 20px;
		border-top: 1px solid var(--line);
		flex-wrap: wrap;
	}
	.trash > :global(svg.lucide) {
		color: var(--muted);
	}
	.files,
	.cands {
		list-style: none;
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--line-strong);
	}
	.files li,
	.cands li {
		display: flex;
		align-items: center;
		gap: 12px;
		min-height: 60px;
		padding: 8px 0;
		border-bottom: 1px solid var(--line);
	}
	.cands li {
		min-height: 52px;
	}
	.thumb {
		width: 44px;
		height: 44px;
		border-radius: 6px;
		background: var(--raised);
		display: inline-flex;
		align-items: center;
		justify-content: center;
		overflow: hidden;
		flex: none;
		color: var(--muted);
	}
	.thumb.sm {
		width: 36px;
		height: 36px;
	}
	.thumb img {
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
	.what {
		flex: 1;
		min-width: 0;
		display: flex;
		flex-direction: column;
		line-height: 1.45;
	}
	.what > span:first-child,
	.fname {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.fname {
		color: var(--ink);
		font-weight: 500;
	}
	.fname:hover {
		color: var(--accent-text);
		text-decoration: none;
	}
	.what .tag {
		margin-left: 4px;
	}
	.when {
		white-space: nowrap;
	}
	.files .num {
		min-width: 72px;
		font-weight: 500;
	}
	.del:hover:not(:disabled) {
		color: var(--err-ink);
		background: var(--err-bg);
	}
	.pager {
		display: flex;
		justify-content: center;
		align-items: center;
		gap: 8px;
		margin-top: 16px;
	}
	.group {
		margin-top: 28px;
	}
	.group .head {
		gap: 10px;
		margin-bottom: 4px;
	}
	.group .head b {
		font-weight: 600;
	}
	.group .hint {
		margin: 0 0 12px;
	}
	.cands input[type='checkbox'] {
		width: 18px;
		height: 18px;
		margin: 0;
		accent-color: var(--accent);
		flex: none;
	}
	.mono {
		font-family: ui-monospace, 'Cascadia Mono', Consolas, monospace;
	}
	.go {
		display: flex;
		align-items: center;
		gap: 12px;
		flex-wrap: wrap;
		margin-top: 20px;
	}
	@media (max-width: 760px) {
		.split {
			grid-template-columns: 1fr;
		}
		.when {
			display: none;
		}
	}
</style>
