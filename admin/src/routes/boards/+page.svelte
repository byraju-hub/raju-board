<script lang="ts">
	// 게시판 목록 (관리자)
	import { onMount } from 'svelte';
	import { Plus, FileText, Images, SquarePlay, FolderOpen, ExternalLink, ChevronRight } from '@lucide/svelte';
	import { api, errMsg } from '#lib/api.svelte.ts';
	import { href } from '#lib/nav.ts';
	import type { Board } from '#lib/types.ts';

	const KIND_ICON = { normal: FileText, gallery: Images, video: SquarePlay, files: FolderOpen };

	let boards = $state<Board[] | null>(null);
	let error = $state('');
	onMount(async () => {
		try {
			boards = await api.get<Board[]>('/boards');
		} catch (e) {
			error = errMsg(e);
		}
	});
</script>

<div class="page-head">
	<div>
		<h1>게시판</h1>
		<p class="muted small sub">순서가 작은 게시판이 사이트의 게시판 목록에서 먼저 보입니다.</p>
	</div>
	{#if api.isAdmin}<a class="btn primary" href={href('/boards/new')}><Plus />게시판 만들기</a>{/if}
</div>

{#if !api.isAdmin}
	<p class="notice warn">게시판 관리자만 볼 수 있습니다.</p>
{:else if error}
	<p class="notice bad">{error}</p>
{:else if !boards}
	<p class="muted">불러오는 중…</p>
{:else if !boards.length}
	<div class="empty">게시판이 없습니다. [게시판 만들기]로 시작하세요.</div>
{:else}
	<div class="table-wrap">
		<table class="list">
			<thead>
				<tr>
					<th>이름</th>
					<th>종류</th>
					<th>읽기</th>
					<th class="num">글</th>
					<th class="num">순서</th>
					<th><span class="sr">열기</span></th>
				</tr>
			</thead>
			<tbody>
				{#each boards as b (b.id)}
					{@const Icon = KIND_ICON[b.kind]}
					<tr class:off={!b.enabled}>
						<td>
							<div class="name">
								<Icon />
								<span>
									<a href={href(`/boards/${b.id}`)}>{b.name}</a>
									{#if !b.enabled}<span class="tag">사용 안 함</span>{/if}
									<a class="slug small" href={b.url} target="_blank" rel="noopener">/{b.slug}<ExternalLink /></a>
								</span>
							</div>
						</td>
						<td class="small">{api.info?.kinds[b.kind]}</td>
						<td class="small">{api.info?.read_levels[b.read_level]}</td>
						<td class="num small"><a href={href(`/b/${b.id}`)}>{b.post_count ?? 0}</a></td>
						<td class="num small muted">{b.sort_order}</td>
						<td class="go"><a href={href(`/boards/${b.id}`)} aria-label="{b.name} 설정"><ChevronRight /></a></td>
					</tr>
				{/each}
			</tbody>
		</table>
	</div>
{/if}

<style>
	.sub {
		margin: 4px 0 0;
	}
	.name {
		display: flex;
		align-items: center;
		gap: 12px;
	}
	.name > :global(svg.lucide) {
		color: var(--muted);
	}
	.name a:first-child {
		color: var(--ink);
		font-weight: 500;
	}
	.name a:first-child:hover {
		color: var(--accent-text);
		text-decoration: none;
	}
	.slug {
		display: inline-flex;
		align-items: center;
		gap: 2px;
		margin-left: 8px;
		color: var(--muted);
	}
	.slug :global(svg.lucide) {
		width: 13px;
		height: 13px;
	}
	.tag {
		margin-left: 6px;
	}
	tr.off td {
		color: var(--muted);
	}
	.go {
		width: 40px;
		text-align: right;
	}
	.go a {
		display: inline-flex;
		color: var(--line-strong);
	}
	tr:hover .go a {
		color: var(--accent-text);
	}
	@media (max-width: 640px) {
		th:nth-child(3),
		td:nth-child(3),
		th:nth-child(5),
		td:nth-child(5) {
			display: none;
		}
	}
</style>
