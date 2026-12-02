<script lang="ts">
	import { page } from '$app/state';
	import PostList from '#lib/PostList.svelte';
</script>

<PostList boardId={Number(page.params.board) || 0} />
