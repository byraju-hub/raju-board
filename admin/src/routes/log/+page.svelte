<script lang="ts">
	// 관리 기록 (관리자): 게시판 만들기·권한 바꾸기·글 지우기 같은 관리 작업이 남긴 기록
	import { onMount } from 'svelte';
	import { ChevronLeft, ChevronRight } from '@lucide/svelte';
	import { api, errMsg } from '#lib/api.svelte.ts';
	import { date } from '#lib/fmt.ts';
	import type { LogPage } from '#lib/types.ts';

	let data = $state<LogPage | null>(null);
	let error = $state('');
	let pageNo = $state(1);

	async function load(n: number) {
		error = '';
		try {
			data = await api.get<LogPage>(`/log?page=${n}`);
			pageNo = data.page;
		} catch (e) {
			error = errMsg(e);
		}
	}
	onMount(() => load(1));
</script>

<div class="page-head"><h1>기록</h1></div>

{#if !api.isAdmin}
	<p class="notice warn">게시판 관리자만 볼 수 있습니다.</p>
{:else if error}
	<p class="notice bad">{error}</p>
{:else if !data}
	<p class="muted">불러오는 중…</p>
{:else if !data.items.length}
	<p class="muted">아직 기록이 없습니다.</p>
{:else}
	<p class="muted small">관리 작업 {data.total.toLocaleString('ko-KR')}건. 최근 것부터 보입니다.</p>
	<div class="table-wrap">
		<table class="list">
			<thead>
				<tr><th>시각</th><th>한 사람</th><th>작업</th><th>대상</th><th>내용</th></tr>
			</thead>
			<tbody>
				{#each data.items as r (r.id)}
					<tr>
						<td class="nowrap">{date(r.created_at, true)}</td>
						<td>{r.name ?? (r.account_id ? `계정 ${r.account_id}` : '-')}</td>
						<td>{r.action}</td>
						<td class="muted">{r.target}</td>
						<td class="muted">{r.detail}</td>
					</tr>
				{/each}
			</tbody>
		</table>
	</div>
	{#if data.pages > 1}
		<nav class="pager" aria-label="쪽">
			<button class="ghost sm" disabled={pageNo <= 1} onclick={() => load(pageNo - 1)}><ChevronLeft />이전</button>
			<span class="muted small">{pageNo} / {data.pages}</span>
			<button class="ghost sm" disabled={pageNo >= data.pages} onclick={() => load(pageNo + 1)}>다음<ChevronRight /></button>
		</nav>
	{/if}
{/if}

<style>
	.nowrap {
		white-space: nowrap;
	}
	.pager {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: 12px;
		margin-top: 16px;
	}
</style>
