<script lang="ts">
	// 새 글: 빈 임시 저장 글을 먼저 만들고 편집기로 넘어간다 (사진·첨부를 바로 붙일 수 있도록)
	import { onMount } from 'svelte';
	import { page } from '$app/state';
	import { api, errMsg } from '#lib/api.svelte.ts';
	import { go, href } from '#lib/nav.ts';
	import type { Post } from '#lib/types.ts';

	let error = $state('');
	onMount(async () => {
		try {
			const p = await api.post<Post>('/posts', { board_id: Number(page.params.board) });
			go(`/p/${p.id}`, true);
		} catch (e) {
			error = errMsg(e);
		}
	});
</script>

{#if error}
	<p class="notice bad">{error}</p>
	<a href={href('/')}>글 목록으로</a>
{:else}
	<p class="muted">새 글을 준비하는 중…</p>
{/if}
