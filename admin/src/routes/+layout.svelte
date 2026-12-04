<script lang="ts">
	// 공통 틀: 로그인 확인, 위쪽 메뉴, 알림
	import './app.css';
	import { onMount } from 'svelte';
	import { page } from '$app/state';
	import { FileText, LayoutList, Settings, ExternalLink, LogOut, CircleUserRound, TriangleAlert, HardDrive, History, Download } from '@lucide/svelte';
	import { size } from '#lib/fmt.ts';
	import { api } from '#lib/api.svelte.ts';
	import { embed, startEmbed, view, onView } from '#lib/embed.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { href } from '#lib/nav.ts';

	let { children } = $props();
	// 틀 안: 바깥이 알려 주는 보이는 영역에 맞춰 알림을 띄운다 (iframe 안에는 스크롤이 없다)
	let toastTop = $state(0);
	onMount(() => {
		startEmbed();
		const off = onView(() => (toastTop = view.bottom - 72));
		api.boot();
		return off;
	});

	const path = $derived(page.url.hash.replace(/^#/, '') || '/');
	const on = (p: string) => (p === '/' ? path === '/' || path.startsWith('/b/') || path.startsWith('/p/') : path.startsWith(p));
</script>

<svelte:head>
	<title>{api.info?.site_name ? `게시판 관리 · ${api.info.site_name}` : '게시판 관리'}</title>
</svelte:head>

{#if !api.ready}
	<div class="boot muted">불러오는 중…</div>
{:else if api.fatal}
	<div class="boot">
		<p class="notice bad"><TriangleAlert />{api.fatal}</p>
		{#if api.info?.board_url}<a href={api.info.board_url} target={embed ? '_top' : undefined}>게시판으로 돌아가기</a>{/if}
	</div>
{:else if api.me}
	{#if !embed}
	<header class="top">
		<div class="inner">
			<a class="brand" href={href('/')}>
				<span class="name">{api.info?.site_name || '게시판'}</span>
				<span class="sub">게시판 관리</span>
			</a>
			<nav aria-label="관리 메뉴">
				<a href={href('/')} aria-current={on('/') ? 'page' : undefined}><FileText />글</a>
				{#if api.isAdmin}
					<a href={href('/boards')} aria-current={on('/boards') ? 'page' : undefined}><LayoutList />게시판</a>
					<a href={href('/storage')} aria-current={on('/storage') ? 'page' : undefined}><HardDrive />저장공간</a>
					<a href={href('/settings')} aria-current={on('/settings') ? 'page' : undefined}><Settings />설정</a>
					<a href={href('/log')} aria-current={on('/log') ? 'page' : undefined}><History />기록</a>
				{/if}
			</nav>
			<div class="me">
				<a href={api.info?.site_url} target="_blank" rel="noopener"><ExternalLink />사이트 보기</a>
				<span class="who"><CircleUserRound />{api.me.name}</span>
				<button class="ghost sm" onclick={() => api.logout()}><LogOut />로그아웃</button>
			</div>
		</div>
	</header>
	{/if}
	{#if !embed && api.isAdmin && api.info?.storage && api.info.storage.level !== 'ok' && !on('/storage')}
		<p class="space {api.info.storage.level}">
			<TriangleAlert />저장 공간을 {Math.round((api.info.storage.used / api.info.storage.quota) * 100)}% 썼습니다 ({size(api.info.storage.used)} / {size(api.info.storage.quota)}).
			<a href={href('/storage')}>정리하기</a>
		</p>
	{/if}
	{#if !embed && api.isAdmin && api.info?.update}
		<p class="space update">
			<Download />새 버전 {api.info.update.version}이 나왔습니다 (지금 {api.info.version}).
			<a href={api.info.update.url} target="_blank" rel="noopener">바뀐 점과 내려받기</a>
		</p>
	{/if}
	{#if api.me.is_demo}
		<p class="demo">체험 계정입니다. 보기만 할 수 있습니다.</p>
	{/if}
	<main class="inner">
		{@render children()}
	</main>
{/if}

{#if toast.text}
	<div class="toast" class:bad={toast.bad} class:in-frame={embed} style:top={embed ? toastTop + 'px' : undefined} role="status">{toast.text}</div>
{/if}

<style>
	.boot {
		max-width: 480px;
		margin: 15vh auto;
		padding: 0 16px;
		text-align: center;
	}
	.inner {
		max-width: 1120px;
		margin: 0 auto;
		padding: 0 24px;
	}
	main.inner {
		padding-top: 32px;
		padding-bottom: 80px;
	}
	.top {
		background: var(--panel);
		border-bottom: 1px solid var(--line);
		position: sticky;
		top: 0;
		z-index: 20;
	}
	.top .inner {
		display: flex;
		align-items: center;
		gap: 8px 32px;
		min-height: 64px;
		flex-wrap: wrap;
	}
	.brand {
		display: flex;
		flex-direction: column;
		line-height: 1.3;
		color: var(--ink);
	}
	.brand:hover {
		text-decoration: none;
	}
	.brand .name {
		font-weight: 600;
		font-size: 16px;
	}
	.brand .sub {
		font-size: 12px;
		color: var(--muted);
	}
	nav {
		display: flex;
		gap: 4px;
	}
	nav a {
		display: inline-flex;
		align-items: center;
		gap: 8px;
		min-height: 40px;
		padding: 0 12px;
		border-radius: var(--r-s);
		color: var(--ink-2);
		font-size: 14px;
		font-weight: 500;
		transition:
			background-color 0.15s var(--ease),
			color 0.15s var(--ease);
	}
	nav a :global(svg.lucide) {
		color: var(--muted);
	}
	nav a:hover {
		text-decoration: none;
		background: var(--hover);
		color: var(--ink);
	}
	nav a[aria-current='page'] {
		color: var(--accent-text);
		background: var(--accent-tint);
	}
	nav a[aria-current='page'] :global(svg.lucide) {
		color: currentColor;
	}
	.me {
		margin-left: auto;
		display: flex;
		align-items: center;
		gap: 16px;
		font-size: 14px;
	}
	.me a,
	.who {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		color: var(--ink-2);
	}
	.me :global(svg.lucide) {
		width: 16px;
		height: 16px;
		color: var(--muted);
	}
	.me a:hover {
		color: var(--ink);
		text-decoration: none;
	}
	.demo {
		margin: 0;
		text-align: center;
		background: var(--warn-bg);
		color: var(--warn-ink);
		padding: 8px;
		font-size: 14px;
	}
	.space {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: 8px;
		margin: 0;
		padding: 8px 16px;
		font-size: 14px;
		background: var(--warn-bg);
		color: var(--warn-ink);
	}
	.space.update {
		background: var(--info-bg);
		color: var(--info-ink);
	}
	.space.full {
		background: var(--err-bg);
		color: var(--err-ink);
	}
	.space a {
		color: inherit;
		text-decoration: underline;
		font-weight: 500;
	}
	.space :global(svg.lucide) {
		width: 16px;
		height: 16px;
	}
	.toast {
		position: fixed;
		left: 50%;
		bottom: 24px;
		transform: translateX(-50%);
		background: var(--ink);
		color: #fff;
		padding: 10px 16px;
		border-radius: var(--r-s);
		font-size: 14px;
		z-index: 50;
		max-width: calc(100vw - 32px);
		box-shadow: 0 8px 24px rgb(23 32 51 / 0.18);
		animation: rise 0.2s var(--ease);
	}
	.toast.in-frame {
		position: absolute;
		bottom: auto;
	}
	.toast.bad {
		background: var(--err-ink);
	}
	@keyframes rise {
		from {
			opacity: 0;
			transform: translate(-50%, 6px);
		}
	}
	@media (max-width: 760px) {
		.inner {
			padding: 0 16px;
		}
		main.inner {
			padding-top: 24px;
		}
		.top .inner {
			gap: 4px 16px;
			padding-top: 8px;
			padding-bottom: 8px;
		}
		nav {
			order: 3;
			flex: 0 0 calc(100% + 12px);
			margin-left: -12px;
			overflow-x: auto;
			scrollbar-width: none;
		}
		.me {
			gap: 12px;
		}
		.me a {
			display: none;
		}
	}
</style>
